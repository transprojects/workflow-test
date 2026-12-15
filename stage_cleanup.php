<?php include "includes/includes.php";
date_default_timezone_set('Asia/Kolkata');

/* Articles > "Stage Folder Cleanup": Customer > Journal > REV / PMC / FIN / ISSCOR articles > Dry run > Delete.
 * The folder work is done by python-scripts/stage_cleanup/stage_cleanup.py (keeps the current stage and the one before it).
 * Every dry run and delete is written to inw_stage_cleanup_log. Table + menu: sql/2026-12-12_stage_cleanup.sql.
 * A run carries on if the user leaves the page: progress is kept in a file in the temp folder (one per user) and the page polls it.
 * Python 3: C:\Windows\py.exe as the other pages do, else searched on the PATH and in the usual install folders; set the environment variable WF_PYTHON if it is elsewhere. */

const SC_MAX = 100;   // articles per run
const SC_CHUNK = 5;   // articles handed to Python at a time; progress is saved after each chunk

$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
$q = function ($v) use ($db) { return $db->real_escape_string((string)$v); };

/* ---------- who is this: taken from the database, not from the role cookie ---------- */
$me = null;
if (!empty($isLoggedIn) && !empty($_COOKIE['staff_login'])) {
	$r = $db->query("SELECT u.id, u.user_name, r.smenu_id FROM users u JOIN user_role_master r ON r.user_role_id = u.user_level
		WHERE u.user_name = '" . $q($_COOKIE['staff_login']) . "' LIMIT 1");
	$me = $r ? $r->fetch_assoc() : null;
}
$r = $db->query("SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'stage_cleanup.php' LIMIT 1");
$menu = $r ? $r->fetch_assoc() : null;
if (!$me || !$menu || !in_array((string)$menu['smenu_id'], explode(',', (string)$me['smenu_id']), true)) {
	http_response_code(403);
	exit('You do not have access to Stage Folder Cleanup.');
}
if (empty($_SESSION['sc_token'])) { $_SESSION['sc_token'] = bin2hex(random_bytes(16)); }

/* article folder as the workflow writes it: work_dir + volume_folder [+ issue/group folder] / pub_id */
function sc_bases($a) {
	require_once __DIR__ . '/includes/path_map.php';
	$dir = rtrim(str_replace('\\', '/', (string)$a['work_dir']), '/') . '/';
	$vol = trim(str_replace('\\', '/', (string)$a['volume_folder']), '/');
	$grp = trim(str_replace('\\', '/', (string)$a['issueorgroup_folder']), '/');
	if (strpos($dir . $vol . $grp, '..') !== false) { return array(); }
	$base = $dir . ($vol !== '' ? $vol . '/' : '');
	$paths = array($base . ($grp !== '' ? $grp . '/' : '') . $a['pub_id']);
	/* creating an issue moves the article to <issue volume>/pub_id, but the old group folder stays on the record */
	if ($grp !== '' && strpos((string)$a['stage'], 'ISS') === 0) { array_unshift($paths, $base . $a['pub_id']); }
	$out = array();
	$w = isset($GLOBALS['sc_where']) ? $GLOBALS['sc_where'] : 'p';          // p = production, d = downloads, both
	$locs = array();
	if ($w !== 'd') { $locs[] = false; }
	if ($w !== 'p') { $locs[] = true; }
	foreach ($locs as $downloads) {
		foreach ($paths as $p) {
			if ($downloads) { $p = str_replace('/production/', '/downloads/', $p); }
			$real = wf_existing_dir($p);
			if (is_dir($real)) { $out[] = $real; break; }        // first location that exists
		}
	}
	return array_values(array_unique($out));
}

/* run a program (array: program, arguments), give it $input; returns array(stdout, stderr) */
function sc_run($args, $input = '') {
	if (!function_exists('proc_open')) { return array('', 'proc_open is disabled in php.ini.'); }
	$err = tempnam(sys_get_temp_dir(), 'sc');
	/* "call" first: cmd.exe then keeps the quotes, so a path like C:/Program Files/... is not cut at the space (any PHP version) */
	$cmd = 'call "' . implode('" "', $args) . '"';
	$p = @proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('file', $err, 'w')), $io);
	if (!is_resource($p)) { @unlink($err); return array('', 'The command could not be started.'); }
	fwrite($io[0], $input); fclose($io[0]);
	$out = stream_get_contents($io[1]); fclose($io[1]);
	proc_close($p);
	$msg = trim((string)@file_get_contents($err));
	@unlink($err);
	return array((string)$out, $msg);
}

/* the web server often runs without Python on its PATH, so the usual install folders are tried too */
function sc_find_python(&$tried) {
	/* py.exe is what the other workflow pages use (save_tme_data.php, ce_editor_start_work.php) */
	$list = array_filter(array(getenv('WF_PYTHON'), 'C:/Windows/py.exe', 'python'));
	foreach (array('C:/Python3*', 'C:/Program Files/Python3*', 'D:/Python3*', 'C:/Users/*/AppData/Local/Programs/Python/Python3*') as $dir) {
		foreach (array_reverse((array)glob($dir . '/python.exe')) as $f) { if ($f) { $list[] = $f; } }
	}
	$list[] = 'python3';
	$tried = '';
	foreach ($list as $py) {
		list($out, $msg) = sc_run(array($py, '-V'));
		if (strpos($out . $msg, 'Python 3') === 0) { return $py; }
		if ($tried === '') { $tried = $msg; }
	}
	return null;
}

function sc_python($payload) {
	static $py = null;                           // looked for once per request
	$tried = '';
	if ($py === null) { $py = sc_find_python($tried); }
	if ($py === null) {
		error_log('stage_cleanup: Python 3 not found. ' . $tried);
		return array('ok' => false, 'error' => 'Python 3 was not found on this server. Install it for all users, or set WF_PYTHON to the full path of python.exe. ' . mb_substr($tried, 0, 200));
	}
	list($out, $msg) = sc_run(array($py, __DIR__ . '/python-scripts/stage_cleanup/stage_cleanup.py'), json_encode($payload));
	$res = json_decode($out, true);
	if (!$res) {
		error_log('stage_cleanup.py (' . $py . '): ' . $msg);
		$res = array('ok' => false, 'error' => 'The Python script failed (' . $py . '): ' . ($msg !== '' ? mb_substr($msg, -300) : 'no output.'));
	}
	return $res;
}

/* ---------- the run of this user: <file>.json = progress and result, <file>.lock = held while it is running ---------- */
function sc_job_file($user) { return sys_get_temp_dir() . '/wf_stage_cleanup_' . sha1(__DIR__ . '|' . $user); }
function sc_job_save($file, $job) {
	$job['updated'] = time();
	file_put_contents($file . '.json', json_encode($job, JSON_PARTIAL_OUTPUT_ON_ERROR), LOCK_EX);
}
function sc_job_load($file) {
	$h = @fopen($file . '.json', 'rb');
	if (!$h) { return null; }
	flock($h, LOCK_SH);
	$job = json_decode((string)stream_get_contents($h), true);
	flock($h, LOCK_UN); fclose($h);
	return $job ? $job : null;
}
function sc_job_running($file) {
	$h = @fopen($file . '.lock', 'c');
	if (!$h) { return false; }
	$free = flock($h, LOCK_EX | LOCK_NB);
	if ($free) { flock($h, LOCK_UN); }
	fclose($h);
	return !$free;
}
/* a finished dry run can be deleted from for 30 minutes, once */
function sc_job_can_delete($job) {
	return $job && $job['mode'] === 'dryrun' && $job['state'] === 'done' && $job['approved'] && time() - $job['finished'] <= 1800;
}

/* ---------- space per journal: measured on demand, kept in the temp folder (one file per customer, shared by all users) ---------- */
function sc_space_file($cust) { return sys_get_temp_dir() . '/wf_stage_space_' . sha1(__DIR__ . '|' . (int)$cust) . '.json'; }
function sc_space_load($cust) {
	$t = @file_get_contents(sc_space_file($cust));
	$d = $t ? json_decode($t, true) : null;
	return is_array($d) ? $d : array();
}
function sc_space_save($cust, $j, $row) {
	$h = fopen(sc_space_file($cust), 'c+');
	if (!$h) { return; }
	flock($h, LOCK_EX);
	$d = json_decode((string)stream_get_contents($h), true);
	if (!is_array($d)) { $d = array(); }
	$d[(int)$j] = $row;
	ftruncate($h, 0); rewind($h); fwrite($h, json_encode($d));
	flock($h, LOCK_UN); fclose($h);
}
/* the journal's folders on disk: work_dir of its articles (production or archive), plus the downloads copy */
function sc_journal_dirs($db, $cust, $j) {
	require_once __DIR__ . '/includes/path_map.php';
	$r = $db->query("SELECT DISTINCT work_dir FROM inw_inward_dtl WHERE cust_id = '" . (int)$cust . "' AND j_id = " . (int)$j);
	$dirs = array();
	while ($r && ($x = $r->fetch_assoc())) {
		$dir = rtrim(str_replace('\\', '/', (string)$x['work_dir']), '/');
		if (strpos($dir, '..') !== false || !preg_match('~/JOURNALS/[^/]+/[^/]+$~i', $dir)) { continue; }   // only a journal's own folder
		$list = array($dir);
		if (stripos($dir, '/JOURNAL/production/') !== false) { $list[] = str_ireplace('/JOURNAL/production/', '/JOURNAL/downloads/', $dir); }
		foreach ($list as $p) {
			$real = wf_existing_dir($p);
			if (!is_dir($real)) { continue; }
			$key = stripos($real, '/downloads/') !== false ? 'd' : (stripos($real, 'Archive') !== false ? 'a' : 'p');
			$dirs[strtolower($real)] = array('key' => $key, 'path' => $real);
		}
	}
	return array_values($dirs);
}

/* ---------- AJAX ---------- */
if (isset($_POST['action'])) {
	while (ob_get_level() > 0) { ob_end_clean(); }
	header('Content-Type: application/json; charset=utf-8');
	$out = function ($a) { echo json_encode($a); exit; };
	if (!isset($_POST['token']) || !hash_equals($_SESSION['sc_token'], (string)$_POST['token'])) { $out(array('ok' => false, 'error' => 'Page expired. Reload and try again.')); }
	$action = $_POST['action'];
	$file = sc_job_file($me['user_name']);

	if ($action === 'status') {
		session_write_close();
		$job = sc_job_load($file);
		if ($job && $job['state'] === 'running' && !sc_job_running($file)) {
			$job = sc_job_load($file);                        // it may have just finished
			if ($job && $job['state'] === 'running') { $job['state'] = 'error'; $job['error'] = 'The run stopped before it finished. Check Recent activity.'; }
		}
		if ($job) {
			$job['can_delete'] = sc_job_can_delete($job);
			$job['planned'] = array_map('intval', array_keys($job['approved']));
			$job['age'] = time() - $job['updated'];
			unset($job['approved']);
		}
		$out(array('ok' => true, 'job' => $job));
	}

	if ($action === 'journals') {
		$rows = array();
		$r = $db->query("SELECT j_id, j_code, j_name FROM adm_journals WHERE j_cust_id = " . (int)$_POST['cust_id'] . " ORDER BY j_code");
		while ($r && ($x = $r->fetch_assoc())) { $rows[] = array('id' => (int)$x['j_id'], 'name' => html_entity_decode($x['j_code'] . ' - ' . $x['j_name'])); }
		$out(array('ok' => true, 'rows' => $rows));
	}

	if ($action === 'space') {
		$cust = (int)$_POST['cust_id'];
		session_write_close();
		$saved = sc_space_load($cust);
		$rows = array();
		$r = $db->query("SELECT j.j_id, j.j_code FROM adm_journals j WHERE j.j_cust_id = " . $cust . "
			AND EXISTS (SELECT 1 FROM inw_inward_dtl i WHERE i.cust_id = '" . $cust . "' AND i.j_id = j.j_id) ORDER BY j.j_code");
		while ($r && ($x = $r->fetch_assoc())) {
			$s = isset($saved[(int)$x['j_id']]) ? $saved[(int)$x['j_id']] : null;
			if ($s) { $s['age'] = time() - $s['at']; }
			$rows[] = array('id' => (int)$x['j_id'], 'name' => html_entity_decode($x['j_code']), 'space' => $s);
		}
		$out(array('ok' => true, 'rows' => $rows));
	}

	if ($action === 'measure') {
		$cust = (int)$_POST['cust_id']; $jour = (int)$_POST['j_id'];
		session_write_close();                       // measuring can take minutes; do not block other pages
		@set_time_limit(900);
		$dirs = sc_journal_dirs($db, $cust, $jour);
		$res = $dirs ? sc_python(array('mode' => 'size', 'dirs' => $dirs)) : array('ok' => true, 'sizes' => array());
		if (empty($res['ok'])) { $out($res); }
		$row = array('p' => 0, 'd' => 0, 'a' => 0, 'at' => time(), 'on' => date('d-M H:i'), 'folders' => count($dirs));
		foreach ($res['sizes'] as $k => $v) { $row[$k] = $v['size']; }
		sc_space_save($cust, $jour, $row);
		$row['age'] = 0;
		$out(array('ok' => true, 'space' => $row));
	}

	if ($action === 'articles') {
		$cust = (int)$_POST['cust_id']; $jour = (int)$_POST['j_id'];
		$where = "i.cust_id = '" . $cust . "' AND i.j_id = " . $jour . " AND i.stage REGEXP '^(REV|PMC|FIN|ISSCOR)[0-9]+$'";
		session_write_close();

		/* what the log knows about each copy (production / downloads) of the article at its current stage */
		$log = array();
		$r = $db->query("SELECT l.a_id, l.batch_id, l.result, l.message, l.done_on, IF(l.folder_path LIKE '%/downloads/%', 'd', 'p') AS loc
			FROM inw_stage_cleanup_log l JOIN inw_inward_dtl i ON i.id = l.a_id AND i.stage = l.current_stage
			WHERE " . $where . " AND l.folder_path <> '' ORDER BY l.id");
		while ($r && ($x = $r->fetch_assoc())) {
			$k = (int)$x['a_id']; $c = $x['loc'];
			if (!isset($log[$k][$c])) { $log[$k][$c] = array('batch' => '', 'open' => false, 'deleted' => ''); }
			if ($log[$k][$c]['batch'] !== $x['batch_id']) { $log[$k][$c]['batch'] = $x['batch_id']; $log[$k][$c]['open'] = false; }   // only the latest run counts
			if (in_array($x['result'], array('would delete', 'failed', 'skipped'), true) || strpos((string)$x['message'], 'nothing will be deleted') !== false) { $log[$k][$c]['open'] = true; }
			if ($x['result'] === 'deleted') { $log[$k][$c]['deleted'] = $x['done_on']; }
		}

		$rows = array();
		$GLOBALS['sc_where'] = 'both';
		$r = $db->query("SELECT i.id, i.pub_id, i.article_title, i.stage, i.status, i.recv_dt, i.due_dt, i.work_dir, i.volume_folder, i.issueorgroup_folder
			FROM inw_inward_dtl i WHERE " . $where . " ORDER BY i.id DESC");
		while ($r && ($x = $r->fetch_assoc())) {
			$has = array();
			foreach (sc_bases($x) as $dir) { $has[stripos($dir, '/downloads/') !== false ? 'd' : 'p'] = true; }
			$copy = array();
			foreach (array('p', 'd') as $c) {
				$l = isset($log[(int)$x['id']][$c]) ? $log[(int)$x['id']][$c] : null;
				if (!isset($has[$c])) { $copy[$c] = array('s' => 'none', 'on' => ''); }
				elseif ($x['stage'] === 'REV1') { $copy[$c] = array('s' => 'nothing', 'on' => ''); }          // nothing older than the previous stage
				elseif (!$l || $l['open']) { $copy[$c] = array('s' => 'pending', 'on' => ''); }
				elseif ($l['deleted'] !== '') { $copy[$c] = array('s' => 'cleaned', 'on' => $l['deleted']); }
				else { $copy[$c] = array('s' => 'nothing', 'on' => ''); }
			}
			$states = array($copy['p']['s'], $copy['d']['s']);
			$done = in_array('cleaned', $states, true) || in_array('nothing', $states, true);
			if (in_array('pending', $states, true)) { $tab = $done ? 'partly' : 'pending'; }
			else { $tab = $done ? 'done' : 'pending'; }                        // no folder at all: keep it in sight
			$rows[] = array('id' => (int)$x['id'], 'pub_id' => $x['pub_id'], 'title' => html_entity_decode(strip_tags((string)$x['article_title'])), 'stage' => $x['stage'],
				'status' => trim(strip_tags((string)$x['status'])), 'recv' => (string)$x['recv_dt'], 'due' => (string)$x['due_dt'], 'p' => $copy['p'], 'd' => $copy['d'], 'tab' => $tab);
		}
		$out(array('ok' => true, 'rows' => $rows));
	}

	if ($action === 'dryrun' || $action === 'delete') {
		$jobId = isset($_POST['job']) ? (string)$_POST['job'] : '';
		if (!preg_match('/^[a-f0-9]{16}$/', $jobId)) { $out(array('ok' => false, 'error' => 'Page expired. Reload and try again.')); }
		$ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_unique(array_filter(array_map('intval', $_POST['ids']))) : array();
		if (!$ids) { $out(array('ok' => false, 'error' => 'Select at least one article.')); }
		if (count($ids) > SC_MAX) { $out(array('ok' => false, 'error' => 'Select at most ' . SC_MAX . ' articles per run.')); }

		$lock = fopen($file . '.lock', 'c');
		if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { $out(array('ok' => false, 'error' => 'A run is already in progress. Wait for it to finish.')); }

		/* delete only what this user's last dry run listed */
		$plan = array();
		if ($action === 'delete') {
			$prev = sc_job_load($file);
			if (!sc_job_can_delete($prev) || !isset($_POST['batch']) || $prev['batch'] !== $_POST['batch']) { $out(array('ok' => false, 'error' => 'Run the dry run again before deleting.')); }
			if (!isset($_POST['confirm']) || trim($_POST['confirm']) !== 'DELETE') { $out(array('ok' => false, 'error' => 'Type DELETE to confirm.')); }
			$plan = $prev['approved'];
			$ids = array_intersect($ids, array_keys($plan));
			$GLOBALS['sc_where'] = isset($prev['where']) ? $prev['where'] : 'p';
		} else {
			$GLOBALS['sc_where'] = isset($_POST['where']) && in_array($_POST['where'], array('p', 'd', 'both'), true) ? $_POST['where'] : 'both';
		}

		$info = array();
		$r = $ids ? $db->query("SELECT id, pub_id, cust_id, j_id, stage, work_dir, volume_folder, issueorgroup_folder FROM inw_inward_dtl WHERE id IN (" . implode(',', $ids) . ")") : null;
		while ($r && ($a = $r->fetch_assoc())) { $info[(int)$a['id']] = $a; }
		if (!$info) { $out(array('ok' => false, 'error' => 'No article to process.')); }

		session_write_close();                       // do not block the user's other pages
		ignore_user_abort(true);                     // carry on when the page is left or reloaded

		$mode = $action === 'delete' ? 'DELETE' : 'DRYRUN';
		$job = array('batch' => $jobId, 'mode' => $action, 'state' => 'running', 'total' => count($info), 'done' => 0, 'articles' => array(),
			'approved' => array(), 'where' => $GLOBALS['sc_where'], 'log_error' => '', 'error' => '', 'finished' => 0);
		sc_job_save($file, $job);                    // this also uses up the dry run a delete was made from
		register_shutdown_function(function () use (&$job, $file) {
			if ($job['state'] === 'running') { $job['state'] = 'error'; $job['error'] = 'The run stopped before it finished. Check Recent activity.'; sc_job_save($file, $job); }
		});

		foreach (array_chunk($info, SC_CHUNK) as $chunk) {
			@set_time_limit(600);
			$send = array();
			foreach ($chunk as $a) {
				$send[] = array('id' => (int)$a['id'], 'pub_id' => $a['pub_id'], 'stage' => $a['stage'], 'bases' => sc_bases($a),
					'approved' => $action === 'delete' ? $plan[(int)$a['id']] : array());
			}
			$res = sc_python(array('mode' => $action, 'articles' => $send));
			if (empty($res['ok'])) { $job['state'] = 'error'; $job['error'] = $res['error']; break; }

			foreach ($res['articles'] as $x) {
				$a = $info[(int)$x['id']];
				$x['pub_id'] = $a['pub_id']; $x['stage'] = $a['stage'];
				$lines = $x['folders'] ? $x['folders'] : array(array('stage' => '', 'path' => '', 'files' => 0, 'size' => 0, 'action' => 'skip'));
				foreach ($lines as $f) {
					if ($f['action'] === 'keep') { $result = 'kept'; }
					elseif (!empty($f['result'])) { $result = $f['result']; }
					elseif ($f['action'] === 'delete' && $x['status'] === 'ready') { $result = 'would delete'; $job['approved'][(int)$x['id']][] = $f['path']; }
					else { $result = 'skipped'; }
					$msg = !empty($f['note']) ? $f['note'] : $x['message'];
					if (!$db->query("INSERT INTO inw_stage_cleanup_log (batch_id, mode, a_id, pub_id, cust_id, j_id, current_stage, stage_folder, folder_path, file_count, size_bytes, result, message, done_by, done_on) VALUES ('"
						. $jobId . "', '" . $mode . "', " . (int)$x['id'] . ", '" . $q($a['pub_id']) . "', " . (int)$a['cust_id'] . ", " . (int)$a['j_id'] . ", '" . $q($a['stage']) . "', '" . $q($f['stage']) . "', '"
						. $q($f['path']) . "', " . (int)$f['files'] . ", " . sprintf('%.0f', $f['size']) . ", '" . $q($result) . "', '" . $q(mb_substr((string)$msg, 0, 300)) . "', '" . $q($me['user_name']) . "', NOW())")) {
						$job['log_error'] = 'The log could not be written: ' . $db->error;
					}
				}
				$job['articles'][] = $x;
			}
			$job['done'] += count($chunk);
			sc_job_save($file, $job);
		}
		if ($job['state'] === 'running') { $job['state'] = 'done'; }
		$job['finished'] = time();
		sc_job_save($file, $job);
		flock($lock, LOCK_UN); fclose($lock);
		$out($job['state'] === 'done' ? array('ok' => true, 'batch' => $jobId) : array('ok' => false, 'error' => $job['error']));
	}
	$out(array('ok' => false, 'error' => 'Unknown request.'));
}

/* ---------- page ---------- */
$customers = $db->query("SELECT id, cust_name FROM adm_customer_master WHERE id IN (SELECT DISTINCT j_cust_id FROM adm_journals) ORDER BY cust_name");
$logs = $db->query("SELECT l.batch_id, l.mode, MAX(l.done_on) AS done_on, MAX(l.done_by) AS done_by, COUNT(DISTINCT l.a_id) AS arts,
		SUM(l.result IN ('deleted','would delete')) AS folders, SUM(IF(l.result IN ('deleted','would delete'), l.size_bytes, 0)) AS bytes,
		SUM(l.result = 'failed') AS failed, SUBSTRING(GROUP_CONCAT(DISTINCT l.pub_id SEPARATOR ', '), 1, 160) AS pubs
	FROM inw_stage_cleanup_log l GROUP BY l.batch_id, l.mode ORDER BY done_on DESC LIMIT 20");
/* space on the drive(s) holding the article folders (same roots as ALLOWED_ROOTS in the Python script); instant, nothing is scanned */
$disks = array();
foreach (array('E:/New_Workflow_Files', 'J:/JOURNAL') as $root) {
	if (!@is_dir($root)) { continue; }
	$total = @disk_total_space($root); $free = @disk_free_space($root);
	if ($total > 0 && $free !== false) { $disks[] = array('root' => $root, 'total' => $total, 'free' => $free, 'used' => $total - $free); }
}
/* everything deleted since the page was introduced, not only the runs listed under Recent activity */
$r = $db->query("SELECT COUNT(DISTINCT IF(result = 'deleted', a_id, NULL)) AS arts, SUM(result = 'deleted') AS folders, SUM(IF(result = 'deleted', file_count, 0)) AS files,
		SUM(IF(result = 'deleted', size_bytes, 0)) AS bytes, SUM(result = 'failed') AS failed
	FROM inw_stage_cleanup_log WHERE mode = 'DELETE'");
$total = $r ? $r->fetch_assoc() : array('arts' => 0, 'folders' => 0, 'files' => 0, 'bytes' => 0, 'failed' => 0);
$size = function ($b) { $u = array('B', 'KB', 'MB', 'GB', 'TB'); $i = 0; $b = (float)$b; while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; } return round($b, 1) . ' ' . $u[$i]; };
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
    .sc-card{margin-bottom:16px;padding:12px 14px;}
    .sc-disk{display:flex;gap:22px;align-items:center;flex-wrap:wrap;font-size:13px;}
    .sc-meter{flex:1;min-width:160px;height:10px;border-radius:10px;background:#eef1f5;overflow:hidden;}
    .sc-meter i{display:block;height:100%;background:#1e9e61;} .sc-meter i.full{background:#d64545;}
    .sc-card h2{font-size:14px;font-weight:700;color:#14304a;margin:0 0 10px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;}
    .sc-card h2 span{font-size:12px;color:#6b7785;font-weight:600;}
    .sc-scroll{max-height:420px;overflow:auto;border:1px solid #e4e9ef;border-radius:10px;}
    .sc-tbl{width:100%;border-collapse:collapse;font-size:13px;}
    .sc-tbl th{position:sticky;top:0;background:#eef3f8;color:#14304a;font-size:11px;text-transform:uppercase;padding:9px 10px;text-align:left;white-space:nowrap;}
    .sc-tbl td{padding:8px 10px;border-bottom:1px solid #eef1f5;vertical-align:top;background:#fff;}
    .sc-f{display:inline-block;padding:3px 10px;margin:0 4px 4px 0;border-radius:20px;font-size:12px;font-weight:700;}
    .sc-f.delete{background:#fdeeee;color:#d64545;} .sc-f.keep{background:#e3f6ec;color:#1e9e61;} .sc-f small{font-weight:600;opacity:.8;margin-left:5px;}
    .sc-msg{font-size:12.5px;color:#6b7785;} .sc-bad{color:#d64545;font-weight:700;} .sc-ok{color:#1e9e61;font-weight:700;}
    .sc-bar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:10px;}
    .sc-bar input[type=text]{height:38px;border:1px solid #d5dde6;border-radius:9px;padding:0 10px;}
    .sc-del{background:#d64545 !important;border-color:#d64545 !important;color:#fff !important;} .sc-del:disabled,.af-btn:disabled{opacity:.45;cursor:default;transform:none;}
    [hidden]{display:none !important;}
  </style>
</head>
<body>
<div class="wholeouter">
  <?php include("includes/top-header.php"); ?>
  <div class="af-page" style="padding-bottom:0;">
    <div class="af-hero"><div><small>Articles</small><h1>Stage Folder Cleanup</h1></div></div>
<?php foreach ($disks as $d) { $pct = (int)round($d['used'] * 100 / $d['total']); ?>
    <div class="af-card sc-card sc-disk">
      <b><?php echo $e($d['root']); ?></b>
      <span>Used on drive <b><?php echo $e($size($d['used'])); ?></b></span>
      <span>Free <b class="<?php echo $pct >= 90 ? 'sc-bad' : 'sc-ok'; ?>"><?php echo $e($size($d['free'])); ?></b></span>
      <span>Total <b><?php echo $e($size($d['total'])); ?></b></span>
      <span class="sc-meter" title="<?php echo $pct; ?>% used"><i class="<?php echo $pct >= 90 ? 'full' : ''; ?>" style="width:<?php echo $pct; ?>%"></i></span>
      <span><?php echo $pct; ?>% used</span>
    </div>
<?php } ?>
  </div>
  <div class="af-page"><div class="af-wrap">
    <div class="formouter">
      <div class="af-bar">
        <div class="af-field" style="min-width:230px;"><label>Customer</label>
          <select class="form-control" id="sc-cust"><option value="">Select customer</option>
<?php while ($customers && ($c = $customers->fetch_assoc())) { ?>
            <option value="<?php echo (int)$c['id']; ?>"><?php echo $e(html_entity_decode($c['cust_name'])); ?></option>
<?php } ?>
          </select>
        </div>
        <div class="af-field" style="min-width:280px;"><label>Journal</label><select class="form-control" id="sc-jour" disabled><option value="">Select journal</option></select></div>
        <div class="af-field search"><label>Search article</label><input class="form-control" type="text" id="sc-find" placeholder="Article ID or title"></div>
      </div>
      <div class="sc-msg" style="margin-top:8px;">REV, PMC, FIN and ISSCOR stage articles are listed. The current stage and the stage before it are kept; older FP / REV / PMC / FIN / ISSCOR folders are deleted.</div>
      <div id="sc-jsize" style="margin-top:8px;font-size:13.5px;" hidden></div>
    </div>
  </div></div>
  <div class="af-page" style="padding-top:0;">
    <div class="sc-msg sc-bad" id="sc-err" style="margin-bottom:8px;"></div>
    <div class="af-card sc-card" id="sc-list" hidden>
      <h2>1. Articles <span id="sc-count"></span> <span id="sc-selhead" class="sc-ok"></span></h2>
      <div class="af-tabs" id="sc-tabs" style="margin-bottom:10px;">
        <button type="button" class="af-tab active" data-tab="pending">Pending <b>0</b></button>
        <button type="button" class="af-tab" data-tab="partly">Partly cleaned <b>0</b></button>
        <button type="button" class="af-tab" data-tab="done">Done <b>0</b></button>
        <button type="button" class="af-tab" data-tab="all">All <b>0</b></button>
      </div>
      <div class="sc-scroll"><table class="sc-tbl">
        <thead><tr><th><input type="checkbox" id="sc-all" title="Selects the next pending articles (up to <?php echo SC_MAX; ?>)"></th><th>S.No</th><th>Article ID</th><th>Title</th><th>Stage</th><th>Status</th><th>Received</th><th>Due</th><th>Production</th><th>Downloads</th></tr></thead>
        <tbody id="sc-rows"></tbody>
      </table></div>
      <div class="sc-bar">
        <button type="button" class="af-btn primary" id="sc-dry" disabled><i class="fa fa-search"></i> Dry run</button>
        <label style="margin:0;font-size:13px;display:flex;align-items:center;gap:8px;">Clean
          <select id="sc-where" class="form-control" style="height:38px;width:auto;">
            <option value="both">Production and Downloads</option><option value="p">Production only</option><option value="d">Downloads only</option>
          </select></label>
        <span class="sc-msg" id="sc-sel"></span>
      </div>
    </div>
    <div class="af-card sc-card" id="sc-result" hidden>
      <h2 id="sc-rtitle"></h2>
      <div id="sc-prog" hidden style="margin-bottom:10px;">
        <progress id="sc-bar" max="100" value="0" style="width:100%;height:14px;"></progress>
        <div class="sc-msg">The run continues on the server. You can leave this page and come back to see the status.</div>
      </div>
      <div class="sc-scroll"><table class="sc-tbl">
        <thead><tr><th>Article ID</th><th>Stage</th><th>Folders (red = delete, green = keep)</th><th>Result</th></tr></thead>
        <tbody id="sc-plan"></tbody>
      </table></div>
      <div class="sc-bar" id="sc-confirm" hidden>
        <input type="text" id="sc-word" placeholder="Type DELETE" autocomplete="off">
        <button type="button" class="af-btn sc-del" id="sc-go" disabled><i class="fa fa-trash"></i> Delete folders</button>
        <span class="sc-msg">Deleted folders cannot be recovered.</span>
      </div>
    </div>
    <div class="af-card sc-card" id="sc-space" hidden>
      <h2>Space used by journal <span id="sc-space-info"></span></h2>
      <div class="sc-scroll"><table class="sc-tbl">
        <thead><tr><th>S.No</th><th>Journal</th><th>Production</th><th>Downloads</th><th>Archive</th><th>Total</th><th>Measured</th></tr></thead>
        <tbody id="sc-space-rows"></tbody>
        <tfoot id="sc-space-foot"></tfoot>
      </table></div>
      <div class="sc-bar">
        <button type="button" class="af-btn" id="sc-space-again"><i class="fa fa-refresh"></i> Measure all journals</button>
        <button type="button" class="af-btn" id="sc-space-stop" hidden><i class="fa fa-stop"></i> Stop</button>
        <span class="sc-msg">Only the journal you select is measured. A large journal can take a few minutes; results are kept for a day.</span>
      </div>
    </div>
    <div class="af-card sc-card">
      <h2>Recent activity <span>last 20 runs</span></h2>
      <div class="sc-bar" style="margin:0 0 10px;font-size:13px;gap:22px;">
        <b>Total deleted (all runs):</b>
        <span>Articles <b class="sc-ok"><?php echo number_format((int)$total['arts']); ?></b></span>
        <span>Folders <b class="sc-ok"><?php echo number_format((int)$total['folders']); ?></b></span>
        <span>Files <b class="sc-ok"><?php echo number_format((int)$total['files']); ?></b></span>
        <span>Space freed <b class="sc-ok"><?php echo $e($size($total['bytes'])); ?></b></span>
        <span>Failed <b class="<?php echo (int)$total['failed'] ? 'sc-bad' : 'sc-ok'; ?>"><?php echo (int)$total['failed']; ?></b></span>
      </div>
      <div class="sc-scroll"><table class="sc-tbl">
        <thead><tr><th>When</th><th>By</th><th>Mode</th><th>Articles</th><th>Folders</th><th>Size</th><th>Failed</th><th>Article IDs</th></tr></thead>
        <tbody>
<?php if (!$logs || !$logs->num_rows) { ?><tr><td colspan="8" class="sc-msg">Nothing yet.</td></tr><?php } ?>
<?php while ($logs && ($l = $logs->fetch_assoc())) { ?>
          <tr><td><a href="stage_cleanup_log.php?batch=<?php echo $e($l['batch_id']); ?>" target="_blank" rel="noopener" title="Show the folders of this run"><?php echo $e(date('d-M-Y H:i', strtotime($l['done_on']))); ?></a></td><td><?php echo $e($l['done_by']); ?></td>
            <td><?php echo $l['mode'] === 'DELETE' ? '<span class="sc-bad">Delete</span>' : 'Dry run'; ?></td><td><?php echo (int)$l['arts']; ?></td><td><?php echo (int)$l['folders']; ?></td>
            <td><?php echo $e($size($l['bytes'])); ?></td><td><?php echo (int)$l['failed']; ?></td><td><?php echo $e($l['pubs']); ?><div><a href="stage_cleanup_log.php?batch=<?php echo $e($l['batch_id']); ?>" target="_blank" rel="noopener"><i class="fa fa-folder-open"></i> View folders</a></div></td></tr>
<?php } ?>
        </tbody>
      </table></div>
    </div>
  </div>
</div>
<?php echo scripts(); ?>
<script>
(function () {
  var TOKEN = <?php echo json_encode($_SESSION['sc_token']); ?>, MAX = <?php echo SC_MAX; ?>;
  var $id = function (i) { return document.getElementById(i); };
  var batch = '', planned = [], busy = false;
  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function size(b) { var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0; while (b >= 1024 && i < 4) { b /= 1024; i++; } return (Math.round(b * 10) / 10) + ' ' + u[i]; }
  function err(t) { $id('sc-err').textContent = t || ''; }
  function post(data) {
    var fd = new FormData(); fd.append('token', TOKEN);
    for (var k in data) { if (Array.isArray(data[k])) { data[k].forEach(function (v) { fd.append(k + '[]', v); }); } else { fd.append(k, data[k]); } }
    return fetch('stage_cleanup.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
      .then(function (j) { if (!j.ok) { throw new Error(j.error || 'Request failed.'); } return j; });
  }
  function ticked() { return Array.prototype.map.call(document.querySelectorAll('#sc-rows input:checked'), function (c) { return c.value; }); }
  function clearPlan() { if (busy) { return; } batch = ''; planned = []; $id('sc-result').hidden = true; $id('sc-word').value = ''; }
  function refresh() {
    var n = ticked().length;
    var rows = document.querySelectorAll('#sc-rows input'), total = rows.length;
    var none = $id('sc-all').checked && !n && total;
    $id('sc-sel').textContent = n ? n + ' of ' + total + ' selected (at most ' + MAX + ' per run)' : (none ? 'Nothing pending in this list - tick the rows to check again' : '');
    $id('sc-selhead').textContent = n + ' selected';
    $id('sc-dry').disabled = busy || !n || n > MAX;
    $id('sc-go').disabled = busy || !batch || $id('sc-word').value.trim() !== 'DELETE';
  }
  var tab = 'pending';
  function filter() {
    var t = $id('sc-find').value.toLowerCase(), no = 0;
    Array.prototype.forEach.call($id('sc-rows').rows, function (r) {
      var key = r.getAttribute('data-tab');
      if (!key) { return; }
      var text = Array.prototype.slice.call(r.cells, 2).map(function (c) { return c.textContent; }).join(' ').toLowerCase();   // not the serial number
      r.hidden = (tab !== 'all' && key !== tab) || (!!t && text.indexOf(t) < 0);
      if (!r.hidden) { r.cells[1].textContent = ++no; }                          // numbered as shown: per tab and search
    });
  }
  function copyCell(c) {
    if (c.s === 'cleaned') { return el('td', 'Cleaned ' + c.on.slice(0, 16), 'sc-ok'); }
    if (c.s === 'pending') { return el('td', 'Pending', 'sc-bad'); }
    return el('td', c.s === 'nothing' ? 'Nothing to clean' : 'No folder', 'sc-msg');
  }
  function loadList() {
    var jour = $id('sc-jour').value;
    return post({ action: 'articles', cust_id: $id('sc-cust').value, j_id: jour }).then(function (d) {
      if (jour !== $id('sc-jour').value) { return; }
      var tb = $id('sc-rows'), n = { pending: 0, partly: 0, done: 0, all: d.rows.length }; tb.textContent = ''; $id('sc-all').checked = false;
      d.rows.forEach(function (a) {
        var tr = el('tr'), td = el('td'), c = el('input'); c.type = 'checkbox'; c.value = a.id; td.appendChild(c); tr.appendChild(td); tr.appendChild(el('td'));
        [a.pub_id, a.title, a.stage, a.status, a.recv, a.due].forEach(function (v) { tr.appendChild(el('td', v || '-')); });
        tr.appendChild(copyCell(a.p)); tr.appendChild(copyCell(a.d));
        tr.setAttribute('data-tab', a.tab); n[a.tab]++;
        if (a.p.s === 'pending') { c.setAttribute('data-p', '1'); }
        if (a.d.s === 'pending') { c.setAttribute('data-d', '1'); }
        tb.appendChild(tr);
      });
      if (!d.rows.length) { var tr = el('tr'), td = el('td', 'No REV, PMC, FIN or ISSCOR stage article in this journal.', 'sc-msg'); td.colSpan = 10; tr.appendChild(td); tb.appendChild(tr); }
      Array.prototype.forEach.call($id('sc-tabs').children, function (b) { b.querySelector('b').textContent = n[b.getAttribute('data-tab')]; });
      $id('sc-count').textContent = d.rows.length + ' REV / PMC / FIN / ISSCOR article(s)'; $id('sc-list').hidden = false; filter(); refresh();
    }).catch(function (x) { err(x.message); });
  }
  Array.prototype.forEach.call($id('sc-tabs').children, function (b) {
    b.onclick = function () {
      if (busy) { tab = b.getAttribute('data-tab'); } else {
        // ticks do not carry over to another tab, so a hidden row is never deleted by mistake
        tab = b.getAttribute('data-tab'); $id('sc-all').checked = false;
        Array.prototype.forEach.call(document.querySelectorAll('#sc-rows input'), function (c) { c.checked = false; });
        clearPlan();
      }
      Array.prototype.forEach.call($id('sc-tabs').children, function (x) { x.classList.toggle('active', x === b); });
      filter(); refresh();
    };
  });

  /* space per journal: one journal is measured at a time, saved ones show at once */
  var space = [], queue = [], spaceRun = 0, measuring;          // measuring: journal id being measured now
  /* the chosen journal's size, under the filters */
  function drawJSize(working) {
    var box = $id('sc-jsize'), id = +$id('sc-jour').value, j = space.filter(function (x) { return x.id === id; })[0];
    box.textContent = ''; box.hidden = !j;
    if (!j) { return; }
    var s = j.space;
    box.appendChild(el('b', j.name + (s ? (s.folders ? ' uses ' : ': no folder found') : (working === id || queue.indexOf(id) >= 0 ? ': measuring the space...' : ': space not measured yet'))));
    if (s && s.folders) {
      box.appendChild(el('b', size(s.p + s.d + s.a), 'sc-ok'));
      box.appendChild(el('span', '  (Production ' + size(s.p) + ', Downloads ' + size(s.d) + ', Archive ' + size(s.a) + ') - measured ' + s.on + (working === id ? ', measuring again...' : ''), 'sc-msg'));
    }
  }
  function drawSpace(working) {
    drawJSize(working);
    var tb = $id('sc-space-rows'), sum = { p: 0, d: 0, a: 0, t: 0 }, done = 0, no = 0; tb.textContent = '';
    var total = function (s) { return s ? s.p + s.d + s.a : -1; };
    space.slice().sort(function (x, y) { return total(y.space) - total(x.space); }).forEach(function (j) {
      var tr = el('tr'), s = j.space; tr.appendChild(el('td', ++no)); tr.appendChild(el('td', j.name));
      ['p', 'd', 'a'].forEach(function (k) { tr.appendChild(el('td', s ? size(s[k]) : '-')); if (s) { sum[k] += s[k]; } });
      tr.appendChild(el('td', s ? size(total(s)) : '-', 'sc-ok'));
      tr.appendChild(el('td', j.id === working ? 'Measuring...' : (s ? (s.folders ? s.on : 'No folder found') : (queue.indexOf(j.id) >= 0 ? 'Waiting' : 'Not measured')), 'sc-msg'));
      if (s) { done++; sum.t += total(s); }
      tb.appendChild(tr);
    });
    var f = $id('sc-space-foot'); f.textContent = '';
    var tr = el('tr'); ['', 'Customer total', size(sum.p), size(sum.d), size(sum.a), size(sum.t), done + ' of ' + space.length + ' journals'].forEach(function (v) { tr.appendChild(el('td', v, 'sc-ok')); }); f.appendChild(tr);
    $id('sc-space-info').textContent = size(sum.t) + (done < space.length || working ? ' (' + done + ' journals measured)' : '');
  }
  function measureNext(run) {
    if (run !== spaceRun || measuring !== undefined) { return; }
    var id = queue.shift();
    $id('sc-space-again').disabled = id !== undefined;
    $id('sc-space-stop').hidden = id === undefined;
    if (id === undefined) { drawSpace(); return; }
    measuring = id; drawSpace(id);
    post({ action: 'measure', cust_id: $id('sc-cust').value, j_id: id }).then(function (d) {
      if (run !== spaceRun) { return; }
      space.forEach(function (j) { if (j.id === id) { j.space = d.space; } });
      measuring = undefined; measureNext(run);
    }).catch(function (x) { if (run === spaceRun) { err('Space could not be measured: ' + x.message); queue = []; measuring = undefined; measureNext(run); } });
  }
  /* measure the chosen journal only, unless a result from the last day is saved */
  function wantJournal(force) {
    var id = +$id('sc-jour').value, j = space.filter(function (x) { return x.id === id; })[0];
    if (j && id !== measuring && (force || !j.space || j.space.age > 86400)) {
      queue = [id].concat(queue.filter(function (x) { return x !== id; }));
      measureNext(spaceRun);
    }
    drawSpace(measuring);
  }
  function loadSpace() {
    var run = ++spaceRun, cust = $id('sc-cust').value; queue = []; space = []; measuring = undefined;
    $id('sc-space').hidden = true; $id('sc-jsize').hidden = true; $id('sc-space-stop').hidden = true; $id('sc-space-again').disabled = false;
    if (!cust) { return; }
    post({ action: 'space', cust_id: cust }).then(function (d) {
      if (run !== spaceRun) { return; }
      space = d.rows; $id('sc-space').hidden = !space.length;
      wantJournal();                                                     // saved sizes show at once; nothing else is measured
    }).catch(function (x) { err(x.message); });
  }
  $id('sc-space-again').onclick = function () { queue = space.map(function (j) { return j.id; }).filter(function (x) { return x !== measuring; }); measureNext(spaceRun); };
  $id('sc-space-stop').onclick = function () { queue = []; this.hidden = true; drawSpace(measuring); };     // the one in hand still finishes

  $id('sc-cust').onchange = function () {
    loadSpace();
    var j = $id('sc-jour'); j.length = 1; j.disabled = true; $id('sc-list').hidden = true; clearPlan(); err('');
    if (!this.value) { return; }
    post({ action: 'journals', cust_id: this.value }).then(function (d) {
      d.rows.forEach(function (x) { var o = el('option', x.name); o.value = x.id; j.appendChild(o); }); j.disabled = false;
    }).catch(function (x) { err(x.message); });
  };
  $id('sc-jour').onchange = function () {
    $id('sc-list').hidden = true; clearPlan(); err('');
    wantJournal();
    if (this.value) { loadList(); }
  };
  $id('sc-find').oninput = filter;
  $id('sc-all').onchange = function () {
    var on = this.checked, n = 0, w = $id('sc-where').value;
    Array.prototype.forEach.call(document.querySelectorAll('#sc-rows input'), function (c) { c.checked = on && !c.closest('tr').hidden && ((w !== 'd' && c.hasAttribute('data-p')) || (w !== 'p' && c.hasAttribute('data-d'))) && n++ < MAX; });
    clearPlan(); refresh();
  };
  $id('sc-rows').onchange = function () { clearPlan(); refresh(); };
  $id('sc-where').onchange = function () { clearPlan(); refresh(); };
  $id('sc-word').oninput = refresh;

  function show(d) {
    var deleted = d.mode === 'delete', running = d.state === 'running';
    var tb = $id('sc-plan'), folders = 0, bytes = 0; tb.textContent = ''; planned = [];
    d.articles.forEach(function (a) {
      var tr = el('tr'), cell = el('td');
      tr.appendChild(el('td', a.pub_id)); tr.appendChild(el('td', a.stage));
      a.folders.forEach(function (f) {
        var gone = f.action === 'delete' && (a.status === 'ready' || f.result === 'deleted');
        var s = el('span', f.stage, 'sc-f ' + (gone ? 'delete' : 'keep')); s.title = f.path + (f.note ? ' - ' + f.note : '');
        s.appendChild(el('small', f.files + ' files, ' + size(f.size) + (f.result === 'failed' ? ' - FAILED' : ''))); cell.appendChild(s);
        if (gone) { folders++; bytes += f.size; }
      });
      if (a.folders.length) { cell.appendChild(el('div', a.folders.map(function (f) { return f.path; }).join('\n'), 'sc-msg')).style.whiteSpace = 'pre-line'; }
      tr.appendChild(cell);
      var label = { ready: 'Ready to delete', nothing: 'Nothing to delete', skipped: 'Skipped', changed: 'Not deleted', done: 'Deleted', partial: 'Partly deleted' }[a.status] || a.status;
      var res = el('td'); res.appendChild(el('div', label, a.status === 'done' || a.status === 'ready' ? 'sc-ok' : (a.status === 'nothing' ? 'sc-msg' : 'sc-bad')));
      res.appendChild(el('div', a.message, 'sc-msg')); tr.appendChild(res); tb.appendChild(tr);
      if (a.status === 'ready') { planned.push(a.id); }
    });
    var count = d.done + ' of ' + d.total + ' articles';
    var t = $id('sc-rtitle');
    t.textContent = running ? (deleted ? 'Deleting: ' : 'Dry run: ') + count + ' done'
      : d.state === 'error' ? (deleted ? 'Delete' : 'Dry run') + ' stopped after ' + count
      : deleted ? '3. Deleted' : '2. Dry run - nothing has been deleted yet';
    t.appendChild(el('span', folders + ' folder(s), ' + size(bytes)));
    $id('sc-prog').hidden = !running; $id('sc-bar').max = d.total || 1; $id('sc-bar').value = d.done;
    planned = d.can_delete ? d.planned : [];
    batch = d.can_delete ? d.batch : '';
    $id('sc-confirm').hidden = !batch; $id('sc-word').value = ''; $id('sc-result').hidden = false;
    err(d.state === 'error' ? d.error : d.log_error);
  }
  /* the run lives on the server: the request starts it, the page only reads its saved progress */
  var waiting = '', seen = false, timer = null, label = $id('sc-dry').innerHTML;
  function setBusy(on) { busy = on; if (on) { $id('sc-dry').textContent = 'Working...'; } else { $id('sc-dry').innerHTML = label; } refresh(); }
  function poll(ms) { clearTimeout(timer); timer = setTimeout(watch, ms); }
  function watch() {
    post({ action: 'status' }).then(function (d) {
      var j = d.job;
      if (waiting && (!j || j.batch !== waiting)) { poll(1500); return; }       // not started yet
      if (!j || (!waiting && j.state !== 'running' && j.age > 86400)) { return; }
      seen = true;
      show(j);
      if (j.state === 'running') { waiting = j.batch; setBusy(true); poll(3000); return; }
      var ran = waiting !== ''; waiting = ''; setBusy(false);
      if (ran && !$id('sc-list').hidden) { loadList(); }
      if (ran && j.mode === 'delete') { wantJournal(true); }                  // folders were deleted: measure this journal again
    }).catch(function () { poll(5000); });
  }
  function start(data) {
    var id = Array.prototype.map.call(crypto.getRandomValues(new Uint8Array(8)), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    data.job = id; clearPlan(); err(''); waiting = id; seen = false; setBusy(true);
    post(data).then(function () { poll(0); }).catch(function (x) {
      if (waiting !== id || seen) { return; }                                   // once started, the saved progress is what counts
      waiting = ''; clearTimeout(timer); setBusy(false); err(x.message || 'Could not reach the server.');
    });
    poll(1000);
  }
  $id('sc-dry').onclick = function () { start({ action: 'dryrun', ids: ticked(), where: $id('sc-where').value }); };
  $id('sc-go').onclick = function () { start({ action: 'delete', ids: planned, batch: batch, confirm: $id('sc-word').value }); };
  watch();
})();
</script>
<?php echo footer(); ?>
</body>
</html>
