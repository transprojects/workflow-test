<?php
/* OneDrive through Microsoft Graph, for onedrive_settings.php, onedrive_archive.php and onedrive_worker.php.
 * Sign-in is the "device code" flow: a person signs in on microsoft.com themselves; no password or client secret is kept.
 * The refresh token is stored encrypted; the key is a file outside the web folder (this repository is public). */

const OD_CHUNK = 10485760;                 // upload piece; must be a multiple of 320 KiB

function od_env($name, $default) { $v = getenv($name); return $v !== false && $v !== '' ? $v : $default; }
function od_login_url() { return rtrim(od_env('WF_LOGIN_URL', 'https://login.microsoftonline.com'), '/'); }
function od_graph_url() { return rtrim(od_env('WF_GRAPH_URL', 'https://graph.microsoft.com/v1.0'), '/'); }

/* ---------- access, settings, log ---------- */
function od_user($db, $page) {
	if (empty($_COOKIE['staff_login'])) { return null; }
	$r = $db->query("SELECT u.id, u.user_name, r.smenu_id FROM users u JOIN user_role_master r ON r.user_role_id = u.user_level
		WHERE u.user_name = '" . $db->real_escape_string($_COOKIE['staff_login']) . "' LIMIT 1");
	$me = $r ? $r->fetch_assoc() : null;
	$r = $db->query("SELECT smenu_id FROM wf_smenu WHERE smenu_link = '" . $db->real_escape_string($page) . "' LIMIT 1");
	$menu = $r ? $r->fetch_assoc() : null;
	return $me && $menu && in_array((string)$menu['smenu_id'], explode(',', (string)$me['smenu_id']), true) ? $me : null;
}
function od_settings($db) {
	$s = array('tenant_id' => '', 'client_id' => '', 'account_email' => '', 'root_folder' => 'Workflow Archive',
		'remove_local' => '0', 'worker_last_run' => '');
	$r = $db->query("SELECT name, value FROM inw_onedrive_setting");
	while ($r && ($x = $r->fetch_assoc())) { $s[$x['name']] = $x['value']; }
	return $s;
}
function od_set($db, $name, $value) {
	$n = $db->real_escape_string($name); $v = $db->real_escape_string((string)$value);
	$db->query("INSERT INTO inw_onedrive_setting (name, value) VALUES ('$n', '$v') ON DUPLICATE KEY UPDATE value = '$v'");
}
function od_log($db, $archiveId, $upn, $event, $message, $user) {
	$q = function ($v) use ($db) { return $db->real_escape_string(mb_substr((string)$v, 0, 800)); };
	$db->query("INSERT INTO inw_onedrive_log (archive_id, account_upn, event, message, done_by, done_on) VALUES (" . (int)$archiveId . ", '"
		. $q($upn) . "', '" . $q($event) . "', '" . $q($message) . "', '" . $q($user) . "', NOW())");
}
function od_account($db, $id = 0) {
	$r = $db->query("SELECT * FROM inw_onedrive_account WHERE " . ($id ? "id = " . (int)$id : "is_active = 1") . " LIMIT 1");
	return $r ? $r->fetch_assoc() : null;
}

/* ---------- retention: per customer (Customer Master), counted per article from its final delivery ---------- */
function od_retention_years($db, $custId) {
	$r = $db->query("SELECT retention_years FROM adm_customer_master WHERE id = " . (int)$custId);
	$x = $r ? $r->fetch_assoc() : null;
	return max(2, $x ? (int)$x['retention_years'] : 2);
}
/* null = the article has no final delivery on record yet, so the period has not started */
function od_retain_until($db, $aId, $custId) {
	$r = $db->query("SELECT MAX(sent_date) AS d FROM inw_dispatch_history WHERE a_id = " . (int)$aId . " AND stage REGEXP '^(FIN|ISSCOR|ISSFIN)'");
	$x = $r ? $r->fetch_assoc() : null;
	if (!$x || !$x['d'] || substr($x['d'], 0, 4) === '0000') { return null; }
	return date('Y-m-d', strtotime($x['d'] . ' +' . od_retention_years($db, $custId) . ' years'));
}
/* applied to every stored backup, so a new delivery or a changed period shows up */
function od_refresh_retention($db) {
	$r = $db->query("SELECT DISTINCT a_id, cust_id FROM inw_onedrive_archive WHERE stored_on IS NOT NULL");
	while ($r && ($x = $r->fetch_assoc())) {
		$d = od_retain_until($db, $x['a_id'], $x['cust_id']);
		$db->query("UPDATE inw_onedrive_archive SET retain_until = " . ($d ? "'$d'" : "NULL") . " WHERE a_id = " . (int)$x['a_id'] . " AND stored_on IS NOT NULL");
	}
}

/* ---------- token storage ---------- */
function od_secret_dir() { return rtrim(str_replace('\\', '/', od_env('WF_SECRET_DIR', 'C:/ProgramData/TransformaWF')), '/'); }
function od_key() {
	$dir = od_secret_dir(); $file = $dir . '/onedrive.key';
	if (!is_file($file)) {
		if (!is_dir($dir) && !@mkdir($dir, 0700, true)) { throw new Exception('Cannot create the key folder ' . $dir . '.'); }
		$h = @fopen($file, 'x');                       // never replaces an existing key
		if ($h) { fwrite($h, base64_encode(random_bytes(32))); fclose($h); }
	}
	$key = base64_decode(trim((string)@file_get_contents($file)));
	if (strlen($key) !== 32) { throw new Exception('The key file ' . $file . ' cannot be read.'); }
	return $key;
}
function od_encrypt($text) {
	$iv = random_bytes(12); $tag = '';
	$c = openssl_encrypt($text, 'aes-256-gcm', od_key(), OPENSSL_RAW_DATA, $iv, $tag);
	return base64_encode($iv . $tag . $c);
}
function od_decrypt($data) {
	$raw = base64_decode((string)$data);
	$t = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', od_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
	if ($t === false) { throw new Exception('The saved sign-in cannot be read with the key on this server. Connect the account again.'); }
	return $t;
}

/* ---------- HTTP ---------- */
function od_http($method, $url, $headers = array(), $body = null, $toFile = null) {
	$h = curl_init($url);
	$opt = array(CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 30,
		CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 180);
	if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = $body; }
	$ca = od_env('WF_CA_BUNDLE', '');
	if ($ca !== '') { $opt[CURLOPT_CAINFO] = $ca; }
	$fh = null;
	if ($toFile !== null) {
		$fh = fopen($toFile, 'wb');
		if (!$fh) { throw new Exception('Cannot write ' . $toFile); }
		$opt[CURLOPT_FILE] = $fh; $opt[CURLOPT_FOLLOWLOCATION] = true;
	} else { $opt[CURLOPT_RETURNTRANSFER] = true; }
	curl_setopt_array($h, $opt);
	$res = curl_exec($h);
	$code = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
	$err = curl_error($h);
	curl_close($h);
	if ($fh) { fclose($fh); }
	if ($res === false) { throw new Exception('Network error: ' . $err); }
	return array('code' => $code, 'body' => $toFile === null ? (string)$res : '');
}
function od_error_text($r) {
	$j = json_decode($r['body'], true);
	if (isset($j['error']['message'])) { return $j['error']['message']; }
	if (isset($j['error_description'])) { return strtok($j['error_description'], "\r\n"); }
	return 'HTTP ' . $r['code'];
}

/* ---------- sign-in ---------- */
function od_oauth($tenant, $what, $fields) {
	if (!preg_match('/^[A-Za-z0-9.\-]+$/', $tenant)) { throw new Exception('The tenant ID is not valid.'); }
	$r = od_http('POST', od_login_url() . '/' . $tenant . '/oauth2/v2.0/' . $what, array('Content-Type: application/x-www-form-urlencoded'), http_build_query($fields));
	$j = json_decode($r['body'], true);
	if (!is_array($j)) { throw new Exception('Microsoft sign-in did not answer (' . od_error_text($r) . ').'); }
	return $j;
}
function od_device_start($tenant, $client) {
	$j = od_oauth($tenant, 'devicecode', array('client_id' => $client, 'scope' => 'offline_access Files.ReadWrite User.Read'));
	if (empty($j['device_code'])) { throw new Exception(isset($j['error_description']) ? strtok($j['error_description'], "\r\n") : 'Sign-in could not be started.'); }
	return $j;
}
/* returns null while the person has not finished signing in */
function od_device_finish($db, $tenant, $client, $deviceCode, $byUser) {
	$j = od_oauth($tenant, 'token', array('grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'client_id' => $client, 'device_code' => $deviceCode));
	if (isset($j['error']) && in_array($j['error'], array('authorization_pending', 'slow_down'), true)) { return null; }
	if (empty($j['access_token']) || empty($j['refresh_token'])) { throw new Exception(isset($j['error_description']) ? strtok($j['error_description'], "\r\n") : 'Sign-in failed.'); }
	$auth = array('Authorization: Bearer ' . $j['access_token']);
	$me = json_decode(od_http('GET', od_graph_url() . '/me', $auth)['body'], true);
	$upn = isset($me['userPrincipalName']) ? $me['userPrincipalName'] : '';
	if ($upn === '') { throw new Exception('Signed in, but the account name could not be read.'); }
	$s = od_settings($db);
	$want = trim($s['account_email']);
	if ($want !== '' && strcasecmp($want, $upn) !== 0 && strcasecmp($want, isset($me['mail']) ? $me['mail'] : '') !== 0) {
		throw new Exception('Signed in as ' . $upn . ', but the settings expect ' . $want . '.');
	}
	$r = od_http('GET', od_graph_url() . '/me/drive', $auth);
	$drive = json_decode($r['body'], true);
	if (empty($drive['id'])) { throw new Exception('This account has no OneDrive: ' . od_error_text($r)); }
	$q = function ($v) use ($db) { return $db->real_escape_string((string)$v); };
	$set = "display_name = '" . $q(isset($me['displayName']) ? $me['displayName'] : '') . "', tenant_id = '" . $q($tenant) . "', client_id = '" . $q($client)
		. "', drive_id = '" . $q($drive['id']) . "', token_enc = '" . $q(od_encrypt($j['refresh_token'])) . "', token_on = NOW(), is_active = 1, connected_by = '" . $q($byUser) . "', connected_on = NOW()";
	if (!$db->query("INSERT INTO inw_onedrive_account SET upn = '" . $q($upn) . "', $set ON DUPLICATE KEY UPDATE $set")) { throw new Exception('Could not save the account: ' . $db->error); }
	$db->query("UPDATE inw_onedrive_account SET is_active = 0 WHERE upn <> '" . $q($upn) . "'");
	od_log($db, 0, $upn, 'connected', 'Account connected and made active.', $byUser);
	return $upn;
}
function od_token($db, &$acc) {
	static $cache = array();
	$id = (int)$acc['id'];
	if (isset($cache[$id]) && $cache[$id]['until'] > time()) { return $cache[$id]['token']; }
	/* read again: another process may have saved a newer refresh token */
	$acc = od_account($db, $id);
	if (!$acc || $acc['token_enc'] === '') { throw new Exception('This OneDrive account is not connected.'); }
	$j = od_oauth($acc['tenant_id'], 'token', array('grant_type' => 'refresh_token', 'client_id' => $acc['client_id'], 'refresh_token' => od_decrypt($acc['token_enc']), 'scope' => 'offline_access Files.ReadWrite User.Read'));
	if (empty($j['access_token'])) { throw new Exception('Sign-in for ' . $acc['upn'] . ' has expired; connect it again in OneDrive Settings. ' . (isset($j['error_description']) ? strtok($j['error_description'], "\r\n") : '')); }
	if (!empty($j['refresh_token'])) {
		$db->query("UPDATE inw_onedrive_account SET token_enc = '" . $db->real_escape_string(od_encrypt($j['refresh_token'])) . "', token_on = NOW() WHERE id = " . $id);
	}
	$cache[$id] = array('token' => $j['access_token'], 'until' => time() + max(60, (int)(isset($j['expires_in']) ? $j['expires_in'] : 3600) - 300));
	return $j['access_token'];
}
function od_api($db, $acc, $method, $path, $body = null) {
	$headers = array('Authorization: Bearer ' . od_token($db, $acc));
	if ($body !== null) { $headers[] = 'Content-Type: application/json'; $body = json_encode($body); }
	$r = od_http($method, od_graph_url() . $path, $headers, $body);
	if ($r['code'] < 200 || $r['code'] > 299) { throw new Exception('OneDrive: ' . od_error_text($r)); }
	$j = json_decode($r['body'], true);
	return is_array($j) ? $j : array();
}

/* ---------- files ---------- */
function od_clean_name($s) {
	$s = preg_replace('~["*:<>?/\\\\|#%\x00-\x1f]+~', '-', html_entity_decode((string)$s));
	$s = trim(mb_substr($s, 0, 100), " .-");
	return $s === '' ? 'unknown' : $s;
}
function od_url_path($path) { return implode('/', array_map('rawurlencode', explode('/', trim($path, '/')))); }

/* Upload $file into $folder of the account's OneDrive; an existing file is never replaced. Returns the drive item. */
function od_upload($db, $acc, $file, $folder, $name) {
	$total = filesize($file);
	$s = od_api($db, $acc, 'POST', '/me/drive/root:/' . od_url_path($folder . '/' . $name) . ':/createUploadSession', array('item' => array('@microsoft.graph.conflictBehavior' => 'rename')));
	if (empty($s['uploadUrl'])) { throw new Exception('OneDrive did not open an upload.'); }
	$h = fopen($file, 'rb');
	$at = 0; $tries = 0; $item = null;
	while ($item === null) {
		fseek($h, $at);
		$data = fread($h, OD_CHUNK);
		$len = strlen($data);
		try {
			$r = od_http('PUT', $s['uploadUrl'], array('Content-Length: ' . $len, 'Content-Range: bytes ' . $at . '-' . ($at + $len - 1) . '/' . $total, 'Expect:'), $data);
			if ($r['code'] === 200 || $r['code'] === 201) { $item = json_decode($r['body'], true); break; }
			if ($r['code'] === 202) { $at += $len; $tries = 0; continue; }
			$fail = od_error_text($r);
		} catch (Exception $x) { $fail = $x->getMessage(); }
		if (++$tries > 5) { fclose($h); throw new Exception('Upload failed: ' . $fail); }
		sleep((int)od_env('WF_RETRY_WAIT', 5 * $tries));
		try {                                               // ask where to carry on from
			$st = json_decode(od_http('GET', $s['uploadUrl'])['body'], true);
			if (isset($st['nextExpectedRanges'][0])) { $at = (int)$st['nextExpectedRanges'][0]; }
		} catch (Exception $x) { /* the next attempt reports it */ }
	}
	fclose($h);
	if (empty($item['id'])) { throw new Exception('OneDrive did not confirm the upload.'); }
	return $item;
}
/* short-lived address of the file, valid without a sign-in */
function od_download_url($db, $acc, $itemId) {
	$j = od_api($db, $acc, 'GET', '/me/drive/items/' . rawurlencode($itemId));
	if (empty($j['@microsoft.graph.downloadUrl'])) { throw new Exception('OneDrive gave no download address for this file.'); }
	return $j['@microsoft.graph.downloadUrl'];
}

/* OneDrive's own checksum (quickXorHash), so an upload or download can be compared with the file on disk */
function od_quickxor($file) {
	$h = fopen($file, 'rb');
	if (!$h) { throw new Exception('Cannot read ' . $file); }
	$block = 160 * 4096;                                    // the bit pattern repeats every 160 bytes
	$acc = str_repeat("\0", $block); $len = 0;
	while (!feof($h)) {
		$data = '';
		while (strlen($data) < $block && !feof($h)) { $data .= (string)fread($h, $block - strlen($data)); }
		if ($data === '') { break; }
		$len += strlen($data);
		$acc ^= str_pad($data, $block, "\0");
	}
	fclose($h);
	$fold = str_repeat("\0", 160);
	foreach (str_split($acc, 160) as $part) { $fold ^= $part; }
	$out = array_fill(0, 20, 0);
	for ($j = 0; $j < 160; $j++) {
		$bit = ($j * 11) % 160; $i = $bit >> 3; $off = $bit & 7; $b = ord($fold[$j]);
		$out[$i] ^= ($b << $off) & 0xFF;
		if ($off) { $out[($i + 1) % 20] ^= $b >> (8 - $off); }
	}
	$l = pack('P', $len);
	for ($k = 0; $k < 8; $k++) { $out[12 + $k] ^= ord($l[$k]); }
	return base64_encode(implode('', array_map('chr', $out)));
}

/* files and folders under $dir: relative path => "size:mtime" for a file, "dir" for a folder. Links stop the archive. */
function od_scan($dir) {
	$out = array(); $todo = array('');
	while ($todo) {
		$rel = array_pop($todo);
		$list = @scandir($dir . ($rel === '' ? '' : '/' . $rel));
		if ($list === false) { throw new Exception('Cannot read the folder ' . $dir . '/' . $rel); }
		foreach ($list as $n) {
			if ($n === '.' || $n === '..') { continue; }
			$r = $rel === '' ? $n : $rel . '/' . $n; $full = $dir . '/' . $r;
			if (is_link($full)) { throw new Exception('The folder holds a link (' . $r . '); it is left alone.'); }
			clearstatcache(true, $full);
			if (is_dir($full)) { $out[$r] = 'dir'; $todo[] = $r; }
			else { $out[$r] = filesize($full) . ':' . filemtime($full); }
		}
	}
	ksort($out);
	return $out;
}
function od_remove_dir($dir) {
	foreach (scandir($dir) as $n) {
		if ($n === '.' || $n === '..') { continue; }
		$p = $dir . '/' . $n;
		if (is_dir($p) && !is_link($p)) { od_remove_dir($p); }
		else { @chmod($p, 0666); if (!@unlink($p)) { throw new Exception('Could not remove ' . $p . ' (is it open?).'); } }
	}
	if (!@rmdir($dir)) { throw new Exception('Could not remove the folder ' . $dir); }
}
/* only stage folders inside the article trees may be removed or restored (same roots as stage_cleanup.py) */
function od_allowed_path($path) {
	$p = str_replace('\\', '/', (string)$path);
	if (strpos($p, '/../') !== false || substr($p, -3) === '/..') { return false; }
	if (!preg_match('~/(FP|REV\d+|PMC\d+|FIN\d+|ISSCOR\d+)$~i', $p)) { return false; }
	$roots = explode(';', od_env('WF_ARCHIVE_ROOTS', 'E:/New_Workflow_Files/JOURNAL/production;E:/New_Workflow_Files/JOURNAL/downloads;J:/JOURNAL/production;J:/JOURNAL/downloads'));
	foreach ($roots as $root) {
		if (stripos($p, rtrim($root, '/') . '/') === 0) { return true; }
	}
	return false;
}

/* put the folders of a dry run in the queue: $approved = array(article id => folder paths) */
function od_queue($db, $approved, $user) {
	$acc = od_account($db);
	if (!$acc) { throw new Exception('No OneDrive account is connected. See Settings > OneDrive Settings.'); }
	$removing = od_settings($db)['remove_local'] === '1';
	$q = function ($v) use ($db) { return $db->real_escape_string((string)$v); };
	$queued = 0; $skipped = 0;
	foreach ($approved as $aId => $paths) {
		$r = $db->query("SELECT id, pub_id, cust_id, j_id, stage FROM inw_inward_dtl WHERE id = " . (int)$aId);
		$a = $r ? $r->fetch_assoc() : null;
		if (!$a) { continue; }
		foreach ($paths as $path) {
			if (!od_allowed_path($path)) { $skipped++; continue; }
			/* waiting already, or a stored copy that is still on the server and is not to be removed */
			$r = $db->query("SELECT id FROM inw_onedrive_archive WHERE local_path = '" . $q($path) . "' AND (status IN ('queued','uploading','restore_queued','restoring')"
				. ($removing ? '' : " OR (status = 'stored' AND local_removed = 0)") . ") LIMIT 1");
			if ($r && $r->num_rows) { $skipped++; continue; }
			if (!$db->query("INSERT INTO inw_onedrive_archive (a_id, pub_id, cust_id, j_id, current_stage, stage_folder, copy_loc, local_path, status, queued_by, queued_on) VALUES ("
				. (int)$a['id'] . ", '" . $q($a['pub_id']) . "', " . (int)$a['cust_id'] . ", " . (int)$a['j_id'] . ", '" . $q($a['stage']) . "', '" . $q(strtoupper(basename($path))) . "', '"
				. (stripos($path, '/downloads/') !== false ? 'd' : 'p') . "', '" . $q($path) . "', 'queued', '" . $q($user) . "', NOW())")) {
				throw new Exception('Could not add to the queue: ' . $db->error);
			}
			$new = (int)$db->insert_id;
			$db->query("UPDATE inw_onedrive_archive SET status = 'replaced' WHERE status = 'failed' AND local_path = '" . $q($path) . "' AND id <> " . $new);
			od_log($db, $new, $acc['upn'], 'queued', $path, $user);
			$queued++;
		}
	}
	return array('queued' => $queued, 'skipped' => $skipped);
}
