<?php include "includes/includes.php";
date_default_timezone_set('Asia/Kolkata');

/* Articles > "OneDrive Archive": where each old stage folder is stored, restore it for production or download the zip,
 * and the history of every step. The uploads and restores themselves are done by onedrive_worker.php. */
require_once __DIR__ . '/includes/onedrive.php';

$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
$q = function ($v) use ($db) { return $db->real_escape_string((string)$v); };
$me = !empty($isLoggedIn) ? od_user($db, 'onedrive_archive.php') : null;
if (!$me) { http_response_code(403); exit('You do not have access to OneDrive Archive.'); }
if (empty($_SESSION['od_token'])) { $_SESSION['od_token'] = bin2hex(random_bytes(16)); }
$token = $_SESSION['od_token'];
$ready = $db->query("SHOW TABLES LIKE 'inw_onedrive_archive'");
if (!$ready || !$ready->num_rows) { exit('Run sql/2026-12-19_onedrive_archive.sql on this database first.'); }

$msg = isset($_SESSION['od_msg']) ? $_SESSION['od_msg'] : ''; $bad = isset($_SESSION['od_bad']) ? $_SESSION['od_bad'] : '';
unset($_SESSION['od_msg'], $_SESSION['od_bad']);

if (isset($_POST['action'])) {
	$back = 'onedrive_archive.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
	try {
		if (!isset($_POST['token']) || !hash_equals($token, (string)$_POST['token'])) { throw new Exception('Page expired. Reload and try again.'); }
		$r = $db->query("SELECT * FROM inw_onedrive_archive WHERE id = " . (int)$_POST['id']);
		$row = $r ? $r->fetch_assoc() : null;
		if (!$row) { throw new Exception('Backup not found.'); }
		if ($_POST['action'] === 'restore') {
			if ($row['status'] !== 'stored') { throw new Exception('Only a stored backup can be restored.'); }
			if (!$row['local_removed']) { throw new Exception('The folder was never removed from the server: ' . $row['local_path']); }
			$db->query("UPDATE inw_onedrive_archive SET status = 'restore_queued', restore_by = '" . $q($me['user_name']) . "', message = '' WHERE id = " . (int)$row['id'] . " AND status = 'stored'");
			od_log($db, $row['id'], $row['account_upn'], 'restore queued', $row['local_path'], $me['user_name']);
			$_SESSION['od_msg'] = $row['pub_id'] . ' ' . $row['stage_folder'] . ' will be restored in the next few minutes.';
		} elseif ($_POST['action'] === 'retry') {
			if ($row['status'] !== 'failed') { throw new Exception('Only a failed move can be retried.'); }
			$db->query("UPDATE inw_onedrive_archive SET status = 'queued', message = '' WHERE id = " . (int)$row['id']);
			od_log($db, $row['id'], $row['account_upn'], 'retry', $row['local_path'], $me['user_name']);
		} elseif ($_POST['action'] === 'download') {
			if (!$row['stored_on']) { throw new Exception('This folder is not in OneDrive yet.'); }
			$acc = od_account($db, (int)$row['account_id']);
			if (!$acc) { throw new Exception('The account that holds this backup is not connected: ' . $row['account_upn']); }
			$url = od_download_url($db, $acc, $row['item_id']);
			od_log($db, $row['id'], $row['account_upn'], 'downloaded', $row['file_name'], $me['user_name']);
			header('Location: ' . $url);
			exit;
		}
	} catch (Exception $x) { $_SESSION['od_bad'] = $x->getMessage(); }
	header('Location: ' . $back);
	exit;
}

$cust = isset($_GET['cust']) ? (int)$_GET['cust'] : 0;
$find = isset($_GET['find']) ? trim((string)$_GET['find']) : '';
$status = isset($_GET['status']) && in_array($_GET['status'], array('queued', 'uploading', 'stored', 'failed', 'restore_queued', 'restoring', 'replaced'), true) ? $_GET['status'] : '';
$where = array('1=1');
if ($cust) { $where[] = 'm.cust_id = ' . $cust; }
if ($find !== '') { $where[] = "m.pub_id LIKE '%" . $q(addcslashes($find, '%_\\')) . "%'"; }
if ($status !== '') { $where[] = "m.status = '" . $status . "'"; }
$where = implode(' AND ', $where);

$customers = $db->query("SELECT DISTINCT c.id, c.cust_name FROM inw_onedrive_archive m JOIN adm_customer_master c ON c.id = m.cust_id ORDER BY c.cust_name");
$rows = $db->query("SELECT m.*, c.cust_name, j.j_code FROM inw_onedrive_archive m LEFT JOIN adm_customer_master c ON c.id = m.cust_id LEFT JOIN adm_journals j ON j.j_id = m.j_id
	WHERE $where ORDER BY m.id DESC LIMIT 300");
$sum = $db->query("SELECT COUNT(*) AS n, SUM(stored_on IS NOT NULL) AS stored_n, SUM(IF(stored_on IS NOT NULL, zip_bytes, 0)) AS bytes, SUM(status IN ('queued','uploading','restore_queued','restoring')) AS waiting,
	SUM(status = 'failed') AS failed FROM inw_onedrive_archive m WHERE $where")->fetch_assoc();
$only = isset($_GET['history']) ? (int)$_GET['history'] : 0;
$logs = $db->query("SELECT l.*, m.pub_id, m.stage_folder FROM inw_onedrive_log l LEFT JOIN inw_onedrive_archive m ON m.id = l.archive_id "
	. ($only ? "WHERE l.archive_id = $only " : '') . "ORDER BY l.id DESC LIMIT 200");
$s = od_settings($db);
$size = function ($b) { $u = array('B', 'KB', 'MB', 'GB', 'TB'); $i = 0; $b = (float)$b; while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; } return round($b, 1) . ' ' . $u[$i]; };
$names = array('queued' => 'Waiting', 'uploading' => 'Uploading', 'stored' => 'In OneDrive', 'failed' => 'Failed', 'restore_queued' => 'Restore waiting', 'restoring' => 'Restoring', 'replaced' => 'Replaced by a later run');
$button = function ($action, $id, $label, $icon) use ($token, $e) {
	return '<form method="post" style="display:inline;margin:0 4px 0 0;"><input type="hidden" name="token" value="' . $token . '"><input type="hidden" name="action" value="' . $action
		. '"><input type="hidden" name="id" value="' . (int)$id . '"><button class="af-btn"><i class="fa fa-' . $icon . '"></i> ' . $e($label) . '</button></form>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <?php include('includes/title.php'); ?>
  <?php echo styles(); ?>
  <?php include_once 'includes/modern-ui.php'; include_once 'includes/article-filter-ui.php'; mu_head(); af_head(); ?>
  <style>
    .od-card{margin-bottom:16px;padding:14px 16px;} .od-card h2{font-size:14px;font-weight:700;color:#14304a;margin:0 0 10px;}
    .od-msg{font-size:12.5px;color:#6b7785;} .od-ok{color:#1e9e61;font-weight:700;} .od-bad{color:#d64545;font-weight:700;}
    .od-scroll{max-height:520px;overflow:auto;border:1px solid #e4e9ef;border-radius:10px;}
    .od-tbl{width:100%;border-collapse:collapse;font-size:13px;} .od-tbl th{position:sticky;top:0;background:#eef3f8;color:#14304a;font-size:11px;text-transform:uppercase;padding:9px 10px;text-align:left;white-space:nowrap;}
    .od-tbl td{padding:8px 10px;border-bottom:1px solid #eef1f5;vertical-align:top;background:#fff;}
    #od-backups td:nth-child(7){min-width:190px;} #od-backups td:nth-child(5){white-space:nowrap;}
  </style>
</head>
<body>
<div class="wholeouter">
  <?php include("includes/top-header.php"); ?>
  <div class="af-page">
    <div class="af-hero"><div><small>Articles</small><h1>OneDrive Archive</h1></div></div>
<?php if ($msg !== '') { ?><div class="af-card od-card od-ok"><?php echo $e($msg); ?></div><?php } ?>
<?php if ($bad !== '') { ?><div class="af-card od-card od-bad"><?php echo $e($bad); ?></div><?php } ?>
<?php if ((int)$sum['waiting'] && ($s['worker_last_run'] === '' || time() - strtotime($s['worker_last_run']) > 900)) { ?>
    <div class="af-card od-card od-bad">Items are waiting but the background worker has not run lately. Check the scheduled task (Settings &gt; OneDrive Settings).</div>
<?php } ?>
    <div class="af-card od-card">
      <form method="get" class="af-bar">
        <div class="af-field" style="min-width:220px;"><label>Customer</label><select class="form-control" name="cust"><option value="0">All customers</option>
<?php while ($customers && ($c = $customers->fetch_assoc())) { ?><option value="<?php echo (int)$c['id']; ?>" <?php echo $cust === (int)$c['id'] ? 'selected' : ''; ?>><?php echo $e(html_entity_decode($c['cust_name'])); ?></option><?php } ?>
        </select></div>
        <div class="af-field" style="min-width:180px;"><label>Status</label><select class="form-control" name="status"><option value="">All</option>
<?php foreach ($names as $k => $v) { ?><option value="<?php echo $k; ?>" <?php echo $status === $k ? 'selected' : ''; ?>><?php echo $v; ?></option><?php } ?>
        </select></div>
        <div class="af-field search"><label>Article ID</label><input class="form-control" type="text" name="find" value="<?php echo $e($find); ?>"></div>
        <button class="af-btn primary" style="align-self:flex-end;"><i class="fa fa-search"></i> Show</button>
      </form>
      <div class="od-msg" style="margin-top:8px;">Stored folders <b><?php echo (int)$sum['stored_n']; ?></b> (<?php echo $e($size($sum['bytes'])); ?> as zip) &middot; waiting <b><?php echo (int)$sum['waiting']; ?></b> &middot; failed <b class="<?php echo (int)$sum['failed'] ? 'od-bad' : ''; ?>"><?php echo (int)$sum['failed']; ?></b></div>
    </div>

    <div class="af-card od-card">
      <h2>Backups <span class="od-msg">newest 300</span></h2>
      <div class="od-scroll"><table class="od-tbl" id="od-backups">
        <thead><tr><th>Article</th><th>Stage folder</th><th>Stored in (account / folder)</th><th>Size</th><th>Moved</th><th>Keep until</th><th>Status</th><th>Restored by</th><th></th></tr></thead>
        <tbody>
<?php if (!$rows || !$rows->num_rows) { ?><tr><td colspan="9" class="od-msg">Nothing yet. Use Stage Folder Cleanup: dry run, then Move to OneDrive.</td></tr><?php } ?>
<?php while ($rows && ($x = $rows->fetch_assoc())) { $past = $x['retain_until'] && $x['retain_until'] < date('Y-m-d'); ?>
        <tr>
          <td><b><?php echo $e($x['pub_id']); ?></b><div class="od-msg"><?php echo $e(html_entity_decode((string)$x['cust_name']) . ' / ' . $x['j_code']); ?></div></td>
          <td><?php echo $e($x['stage_folder']); ?><div class="od-msg"><?php echo $x['copy_loc'] === 'd' ? 'Downloads' : 'Production'; ?></div></td>
          <td><?php if ($x['stored_on']) { echo $e($x['account_upn']); ?><div class="od-msg"><?php echo $e($x['drive_folder'] . '/' . $x['file_name']); ?></div><?php } else { echo '-'; } ?></td>
          <td><?php echo $x['stored_on'] ? $e($size($x['size_bytes'])) . '<div class="od-msg">' . (int)$x['file_count'] . ' files</div>' : '-'; ?></td>
          <td><?php echo $e($x['stored_on'] ? $x['stored_on'] : $x['queued_on']); ?><div class="od-msg"><?php echo $e($x['queued_by']); ?></div></td>
          <td><?php echo !$x['stored_on'] ? '-' : ($x['retain_until'] ? $e($x['retain_until']) . ($past ? '<div class="od-msg">period over</div>' : '') : '<span class="od-msg">starts at final delivery</span>'); ?></td>
          <td><span class="<?php echo $x['status'] === 'failed' ? 'od-bad' : ($x['status'] === 'stored' ? 'od-ok' : ''); ?>"><?php echo $e($names[$x['status']] ?? $x['status']); ?></span>
            <div class="od-msg"><?php echo $e($x['status'] === 'stored' ? ($x['local_removed'] ? 'Removed from server' : 'Also on the server') : ''); ?></div>
            <div class="od-msg"><?php echo $e($x['message']); ?></div></td>
          <td><?php /* restore_by is set when Restore is pressed; restored_on only when the files are back */
			echo $x['restored_on'] ? $e($x['restore_by']) . '<div class="od-msg">' . $e($x['restored_on']) . '</div>' : '-'; ?></td>
          <td style="white-space:nowrap;"><?php
			if ($x['status'] === 'stored' && $x['local_removed']) { echo $button('restore', $x['id'], 'Restore to server', 'undo'); }
			if ($x['stored_on']) { echo $button('download', $x['id'], 'Download', 'download'); }
			if ($x['status'] === 'failed') { echo $button('retry', $x['id'], 'Retry', 'refresh'); }
          ?><div><a href="onedrive_archive.php?history=<?php echo (int)$x['id']; ?>#history">History</a></div></td>
        </tr>
<?php } ?>
        </tbody>
      </table></div>
    </div>

    <div class="af-card od-card" id="history">
      <h2>History <span class="od-msg"><?php echo $only ? 'one backup - <a href="onedrive_archive.php#history">show all</a>' : 'last 200'; ?></span></h2>
      <div class="od-scroll"><table class="od-tbl">
        <thead><tr><th>When</th><th>By</th><th>What</th><th>Article</th><th>Account</th><th>Details</th></tr></thead>
        <tbody>
<?php if (!$logs || !$logs->num_rows) { ?><tr><td colspan="6" class="od-msg">Nothing yet.</td></tr><?php } ?>
<?php while ($logs && ($l = $logs->fetch_assoc())) { ?>
        <tr><td><?php echo $e($l['done_on']); ?></td><td><?php echo $e($l['done_by']); ?></td><td><?php echo $e($l['event']); ?></td>
          <td><?php echo $e(trim($l['pub_id'] . ' ' . $l['stage_folder'])); ?></td><td><?php echo $e($l['account_upn']); ?></td><td class="od-msg"><?php echo $e($l['message']); ?></td></tr>
<?php } ?>
        </tbody>
      </table></div>
    </div>
  </div>
</div>
<?php echo scripts(); ?>
<?php echo footer(); ?>
</body>
</html>
