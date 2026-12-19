<?php
/* Background worker for the OneDrive archive: uploads queued stage folders and restores the requested ones.
 * Run by a Windows scheduled task every few minutes (see Settings > OneDrive Settings). Command line only. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__);
set_time_limit(0);
require __DIR__ . '/includes/conn.php';                      // database settings of this server
while (ob_get_level() > 0) { ob_end_flush(); }
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/includes/onedrive.php';
require_once __DIR__ . '/includes/stage_folders.php';

$db = new mysqli($dbhost, $dbuser, $dbpass, $dbname);
$db->set_charset('utf8mb4');

$lock = fopen(sys_get_temp_dir() . '/wf_onedrive_' . sha1(__DIR__) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "Already running.\n"; exit; }

function w_q($v) { global $db; return "'" . $db->real_escape_string((string)$v) . "'"; }
function w_set($id, $fields) {
	global $db;
	$set = array();
	foreach ($fields as $k => $v) { $set[] = $k . ' = ' . ($v === null ? 'NULL' : w_q($v)); }
	if (!$db->query("UPDATE inw_onedrive_archive SET " . implode(', ', $set) . " WHERE id = " . (int)$id)) { throw new Exception('Database: ' . $db->error); }
}
function w_beat() { global $db; od_set($db, 'worker_last_run', date('Y-m-d H:i:s')); }

/* does the rule still say this folder is an old one? The article may have moved since the dry run. */
function w_still_old($row) {
	global $db;
	$r = $db->query("SELECT id, pub_id, stage, work_dir, volume_folder, issueorgroup_folder FROM inw_inward_dtl WHERE id = " . (int)$row['a_id']);
	$a = $r ? $r->fetch_assoc() : null;
	if (!$a) { throw new Exception('The article is no longer in the workflow.'); }
	$GLOBALS['sc_where'] = $row['copy_loc'];
	$res = sc_python(array('mode' => 'dryrun', 'articles' => array(array('id' => (int)$a['id'], 'pub_id' => $a['pub_id'], 'stage' => $a['stage'], 'bases' => sc_bases($a)))));
	if (empty($res['ok'])) { throw new Exception($res['error']); }
	foreach ($res['articles'][0]['folders'] as $f) {
		if ($res['articles'][0]['status'] === 'ready' && $f['action'] === 'delete' && strcasecmp($f['path'], $row['local_path']) === 0) { return true; }
	}
	return false;
}

function w_upload($row) {
	global $db;
	$id = (int)$row['id']; $path = $row['local_path']; $user = $row['queued_by'];
	$acc = od_account($db);
	if (!$acc) { throw new Exception('No OneDrive account is connected.'); }
	if (!od_allowed_path($path) || !is_dir($path)) { throw new Exception('The folder is not on the server: ' . $path); }
	if (!w_still_old($row)) { throw new Exception('This folder is now one of the stages that stay on the server, so it was not moved.'); }

	$before = od_scan($path);
	$files = 0; $bytes = 0;
	foreach ($before as $v) { if ($v !== 'dir') { $files++; $bytes += (float)strtok($v, ':'); } }
	if (!$before) { throw new Exception('The folder is empty.'); }
	$tmpDir = sys_get_temp_dir();
	if (disk_free_space($tmpDir) < $bytes * 1.05 + 104857600) { throw new Exception('Not enough free space in ' . $tmpDir . ' to make the zip.'); }

	$s = od_settings($db);
	$r = $db->query("SELECT c.cust_name, j.j_code FROM adm_customer_master c LEFT JOIN adm_journals j ON j.j_id = " . (int)$row['j_id'] . " WHERE c.id = " . (int)$row['cust_id']);
	$n = $r ? $r->fetch_assoc() : null;
	$folder = $s['root_folder'] . '/' . od_clean_name($n ? $n['cust_name'] : $row['cust_id']) . '/' . od_clean_name($n && $n['j_code'] ? $n['j_code'] : $row['j_id']) . '/' . od_clean_name($row['pub_id']);
	$name = od_clean_name($row['pub_id']) . '_' . $row['stage_folder'] . '_' . ($row['copy_loc'] === 'd' ? 'downloads' : 'production') . '_' . $id . '.zip';

	$zipFile = $tmpDir . '/wf_od_' . $id . '.zip';
	@unlink($zipFile);
	try {
		$zip = new ZipArchive();
		if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { throw new Exception('Could not create the zip.'); }
		foreach ($before as $rel => $v) {
			if ($v === 'dir') { $zip->addEmptyDir($rel); }
			elseif (!$zip->addFile($path . '/' . $rel, $rel)) { throw new Exception('Could not add ' . $rel . ' to the zip.'); }
		}
		if (!$zip->close()) { throw new Exception('Could not write the zip (a file may be open or unreadable).'); }
		if ($zip->open($zipFile) !== true || $zip->numFiles !== count($before)) { throw new Exception('The zip does not hold every file.'); }
		$zip->close();
		clearstatcache(true, $zipFile);
		$zipBytes = filesize($zipFile); $hash = od_quickxor($zipFile);

		w_beat();
		$item = od_upload($db, $acc, $zipFile, $folder, $name);
		$check = od_api($db, $acc, 'GET', '/me/drive/items/' . rawurlencode($item['id']));
		for ($i = 0; $i < 3 && empty($check['file']['hashes']['quickXorHash']); $i++) {      // the checksum can take a moment
			sleep((int)od_env('WF_RETRY_WAIT', 10));
			$check = od_api($db, $acc, 'GET', '/me/drive/items/' . rawurlencode($item['id']));
		}
		if (!isset($check['size']) || (float)$check['size'] !== (float)$zipBytes) { throw new Exception('The size in OneDrive does not match; the folder stays on the server.'); }
		$theirs = isset($check['file']['hashes']['quickXorHash']) ? $check['file']['hashes']['quickXorHash'] : '';
		if ($theirs !== '' && $theirs !== $hash) { throw new Exception('The checksum in OneDrive does not match; the folder stays on the server.'); }
	} finally { @unlink($zipFile); }

	$until = od_retain_until($db, $row['a_id'], $row['cust_id']);
	w_set($id, array('status' => 'stored', 'account_id' => $acc['id'], 'account_upn' => $acc['upn'], 'drive_folder' => $folder, 'file_name' => isset($check['name']) ? $check['name'] : $name,
		'item_id' => $item['id'], 'file_count' => $files, 'size_bytes' => sprintf('%.0f', $bytes), 'zip_bytes' => sprintf('%.0f', $zipBytes), 'zip_hash' => $hash,
		'stored_on' => date('Y-m-d H:i:s'), 'retain_until' => $until, 'message' => ''));
	od_log($db, $id, $acc['upn'], 'stored', $folder . '/' . $name . ' (' . $files . ' files, verified' . ($theirs === '' ? ' by size only' : '') . ')', $user);

	if ($s['remove_local'] !== '1') { w_set($id, array('message' => 'Copied; the folder is still on the server.')); return; }
	if ($theirs === '') { w_set($id, array('message' => 'OneDrive gave no checksum, so the folder was left on the server.')); return; }
	if (od_scan($path) !== $before) { w_set($id, array('message' => 'The folder changed during the upload, so it was left on the server.')); return; }
	try {
		od_remove_dir($path);
		w_set($id, array('local_removed' => 1));
		/* an earlier copy-only backup of this folder is now the older one; it can still be downloaded */
		$db->query("UPDATE inw_onedrive_archive SET status = 'replaced', message = '' WHERE status = 'stored' AND local_removed = 0 AND local_path = " . w_q($path) . " AND id <> " . $id);
		od_log($db, $id, $acc['upn'], 'removed', 'Removed from the server: ' . $path, $user);
	} catch (Exception $x) {                                    // the backup is complete; say what is left
		w_set($id, array('message' => mb_substr($x->getMessage(), 0, 500)));
		od_log($db, $id, $acc['upn'], 'remove failed', $x->getMessage(), $user);
	}
}

function w_restore($row) {
	global $db;
	$id = (int)$row['id']; $path = $row['local_path'];
	if (!od_allowed_path($path)) { throw new Exception('The original path is outside the article folders.'); }
	if (file_exists($path)) { throw new Exception('The folder is already on the server; nothing is overwritten.'); }
	$acc = od_account($db, (int)$row['account_id']);
	if (!$acc) { throw new Exception('The account that holds this backup is not connected: ' . $row['account_upn']); }
	if (disk_free_space(sys_get_temp_dir()) < $row['zip_bytes'] + 104857600) { throw new Exception('Not enough free space to download the zip.'); }

	$zipFile = sys_get_temp_dir() . '/wf_od_r' . $id . '.zip';
	$work = $path . '.restoring';
	try {
		$r = od_http('GET', od_download_url($db, $acc, $row['item_id']), array(), null, $zipFile);
		if ($r['code'] !== 200) { throw new Exception('Download failed: HTTP ' . $r['code']); }
		clearstatcache(true, $zipFile);
		if ((float)filesize($zipFile) !== (float)$row['zip_bytes'] || od_quickxor($zipFile) !== $row['zip_hash']) { throw new Exception('The downloaded file does not match what was uploaded; it was not unpacked.'); }

		$zip = new ZipArchive();
		if ($zip->open($zipFile) !== true) { throw new Exception('The zip cannot be opened.'); }
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$n = str_replace('\\', '/', $zip->getNameIndex($i));
			if ($n === '' || $n[0] === '/' || strpos($n, ':') !== false || preg_match('~(^|/)\.\.(/|$)~', $n)) { throw new Exception('The zip holds an unsafe path.'); }
		}
		if (file_exists($work)) { od_remove_dir($work); }              // left by an earlier, stopped restore
		$parent = dirname($path);
		if (!is_dir($parent) && !mkdir($parent, 0777, true)) { throw new Exception('Cannot create ' . $parent); }
		if (!mkdir($work) || !$zip->extractTo($work)) { throw new Exception('Could not unpack into ' . $work); }
		for ($i = 0; $i < $zip->numFiles; $i++) {                      // keep the original file dates
			$st = $zip->statIndex($i);
			if (substr($st['name'], -1) !== '/') { @touch($work . '/' . $st['name'], $st['mtime']); }
		}
		$zip->close();
		if (file_exists($path) || !rename($work, $path)) { throw new Exception('Could not move the files into place; they are in ' . $work); }
	} finally { @unlink($zipFile); }

	w_set($id, array('status' => 'stored', 'local_removed' => 0, 'restored_on' => date('Y-m-d H:i:s'), 'message' => 'Restored to the server.'));
	od_log($db, $id, $row['account_upn'], 'restored', $path, $row['restore_by']);
}

w_beat();
/* rows left half done by a run that stopped: the lock above shows no other run is busy */
$db->query("UPDATE inw_onedrive_archive SET status = 'queued' WHERE status = 'uploading'");
$db->query("UPDATE inw_onedrive_archive SET status = 'restore_queued' WHERE status = 'restoring'");

while (true) {
	/* restores first: someone is waiting for them */
	$r = $db->query("SELECT * FROM inw_onedrive_archive WHERE status IN ('restore_queued','queued') ORDER BY status = 'restore_queued' DESC, id LIMIT 1");
	$row = $r ? $r->fetch_assoc() : null;
	if (!$row) { break; }
	$restore = $row['status'] === 'restore_queued';
	echo date('H:i:s') . ($restore ? ' restore ' : ' upload ') . $row['id'] . ' ' . $row['local_path'] . "\n";
	try {
		w_set($row['id'], array('status' => $restore ? 'restoring' : 'uploading'));
		if ($restore) { w_restore($row); } else { w_upload($row); }
	} catch (Exception $x) {
		echo '  ' . $x->getMessage() . "\n";
		/* a failed restore stays 'stored', so it can be asked for again */
		w_set($row['id'], array('status' => $restore ? 'stored' : 'failed', 'message' => mb_substr(($restore ? 'Restore failed: ' : '') . $x->getMessage(), 0, 500)));
		od_log($db, $row['id'], $row['account_upn'], $restore ? 'restore failed' : 'upload failed', $x->getMessage(), $restore ? $row['restore_by'] : $row['queued_by']);
	}
	w_beat();
}

od_refresh_retention($db);
/* a sign-in that is not used for about 90 days expires, so older accounts are refreshed weekly */
$r = $db->query("SELECT * FROM inw_onedrive_account WHERE token_on < DATE_SUB(NOW(), INTERVAL 7 DAY)");
while ($r && ($acc = $r->fetch_assoc())) {
	try { od_token($db, $acc); }
	catch (Exception $x) { od_log($db, 0, $acc['upn'], 'sign-in expired', $x->getMessage(), 'worker'); }
}
flock($lock, LOCK_UN);
