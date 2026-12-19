<?php
/* Article stage folders and the Python cleanup script, shared by stage_cleanup.php and onedrive_worker.php. */

/* article folder as the workflow writes it: work_dir + volume_folder [+ issue/group folder] / pub_id */
function sc_bases($a) {
	require_once __DIR__ . '/path_map.php';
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
	list($out, $msg) = sc_run(array($py, dirname(__DIR__) . '/python-scripts/stage_cleanup/stage_cleanup.py'), json_encode($payload));
	$res = json_decode($out, true);
	if (!$res) {
		error_log('stage_cleanup.py (' . $py . '): ' . $msg);
		$res = array('ok' => false, 'error' => 'The Python script failed (' . $py . '): ' . ($msg !== '' ? mb_substr($msg, -300) : 'no output.'));
	}
	return $res;
}
