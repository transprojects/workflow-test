<?php include "includes/includes.php";
date_default_timezone_set('Asia/Kolkata');

/* Articles > "Stage Folder Cleanup": Customer > Journal > FIN articles > Dry run > Delete.
 * The folder work is done by python-scripts/stage_cleanup/stage_cleanup.py (keeps the current FIN stage and the one before it).
 * Every dry run and delete is written to inw_stage_cleanup_log. Table + menu: sql/2026-12-12_stage_cleanup.sql.
 * Python 3: C:\Windows\py.exe as the other pages do, else searched on the PATH and in the usual install folders; set the environment variable WF_PYTHON if it is elsewhere. */

const SC_MAX = 100;   // articles per run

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
	$paths = array($dir . ($vol !== '' ? $vol . '/' : '') . ($grp !== '' ? $grp . '/' : '') . $a['pub_id']);
	if (!empty($GLOBALS['sc_downloads'])) { $paths[] = str_replace('/production/', '/downloads/', $paths[0]); }
	$out = array();
	foreach ($paths as $p) {
		$real = wf_existing_dir($p);
		if (is_dir($real)) { $out[] = $real; }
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
	$tried = '';
	$py = sc_find_python($tried);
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

/* ---------- AJAX ---------- */
if (isset($_POST['action'])) {
	while (ob_get_level() > 0) { ob_end_clean(); }
	header('Content-Type: application/json; charset=utf-8');
	$out = function ($a) { echo json_encode($a); exit; };
	if (!isset($_POST['token']) || !hash_equals($_SESSION['sc_token'], (string)$_POST['token'])) { $out(array('ok' => false, 'error' => 'Page expired. Reload and try again.')); }
	$action = $_POST['action'];

	if ($action === 'journals') {
		$rows = array();
		$r = $db->query("SELECT j_id, j_code, j_name FROM adm_journals WHERE j_cust_id = " . (int)$_POST['cust_id'] . " ORDER BY j_code");
		while ($r && ($x = $r->fetch_assoc())) { $rows[] = array('id' => (int)$x['j_id'], 'name' => html_entity_decode($x['j_code'] . ' - ' . $x['j_name'])); }
		$out(array('ok' => true, 'rows' => $rows));
	}

	if ($action === 'articles') {
		$rows = array();
		$r = $db->query("SELECT i.id, i.pub_id, i.article_title, i.stage, i.status, i.recv_dt, i.due_dt,
				(SELECT MAX(l.done_on) FROM inw_stage_cleanup_log l WHERE l.a_id = i.id AND l.mode = 'DELETE' AND l.result = 'deleted') AS cleaned
			FROM inw_inward_dtl i WHERE i.cust_id = '" . (int)$_POST['cust_id'] . "' AND i.j_id = " . (int)$_POST['j_id'] . " AND i.stage REGEXP '^FIN[0-9]+$'
			ORDER BY i.id DESC");
		while ($r && ($x = $r->fetch_assoc())) {
			$rows[] = array('id' => (int)$x['id'], 'pub_id' => $x['pub_id'], 'title' => html_entity_decode(strip_tags((string)$x['article_title'])), 'stage' => $x['stage'],
				'status' => trim(strip_tags((string)$x['status'])), 'recv' => (string)$x['recv_dt'], 'due' => (string)$x['due_dt'], 'cleaned' => (string)$x['cleaned']);
		}
		$out(array('ok' => true, 'rows' => $rows));
	}

	if ($action === 'dryrun' || $action === 'delete') {
		@set_time_limit(600);
		$ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_unique(array_filter(array_map('intval', $_POST['ids']))) : array();
		if (!$ids) { $out(array('ok' => false, 'error' => 'Select at least one article.')); }
		if (count($ids) > SC_MAX) { $out(array('ok' => false, 'error' => 'Select at most ' . SC_MAX . ' articles per run.')); }

		/* delete only what this user's last dry run listed */
		$plan = isset($_SESSION['sc_plan']) ? $_SESSION['sc_plan'] : null;
		if ($action === 'delete') {
			if (!$plan || !isset($_POST['batch']) || $plan['batch'] !== $_POST['batch'] || time() - $plan['at'] > 1800) { $out(array('ok' => false, 'error' => 'Run the dry run again before deleting.')); }
			if (!isset($_POST['confirm']) || trim($_POST['confirm']) !== 'DELETE') { $out(array('ok' => false, 'error' => 'Type DELETE to confirm.')); }
			$ids = array_intersect($ids, array_keys($plan['folders']));
			unset($_SESSION['sc_plan']);
			$GLOBALS['sc_downloads'] = $plan['downloads'];
		} else {
			$GLOBALS['sc_downloads'] = !empty($_POST['downloads']);
		}

		$info = array(); $send = array();
		$r = $ids ? $db->query("SELECT id, pub_id, cust_id, j_id, stage, work_dir, volume_folder, issueorgroup_folder FROM inw_inward_dtl WHERE id IN (" . implode(',', $ids) . ")") : null;
		while ($r && ($a = $r->fetch_assoc())) {
			$info[(int)$a['id']] = $a;
			$send[] = array('id' => (int)$a['id'], 'pub_id' => $a['pub_id'], 'stage' => $a['stage'], 'bases' => sc_bases($a),
				'approved' => $action === 'delete' ? $plan['folders'][(int)$a['id']] : array());
		}
		if (!$send) { $out(array('ok' => false, 'error' => 'No article to process.')); }
		session_write_close();                       // do not block the user's other pages while files are scanned
		$res = sc_python(array('mode' => $action, 'articles' => $send));
		if (empty($res['ok'])) { $out($res); }

		$batch = bin2hex(random_bytes(8));
		$mode = $action === 'delete' ? 'DELETE' : 'DRYRUN';
		$approved = array(); $logError = '';
		foreach ($res['articles'] as &$x) {
			$a = $info[(int)$x['id']];
			$x['pub_id'] = $a['pub_id']; $x['stage'] = $a['stage'];
			$lines = $x['folders'] ? $x['folders'] : array(array('stage' => '', 'path' => '', 'files' => 0, 'size' => 0, 'action' => 'skip'));
			foreach ($lines as $f) {
				if ($f['action'] === 'keep') { $result = 'kept'; }
				elseif (!empty($f['result'])) { $result = $f['result']; }
				elseif ($f['action'] === 'delete' && $x['status'] === 'ready') { $result = 'would delete'; $approved[(int)$x['id']][] = $f['path']; }
				else { $result = 'skipped'; }
				$msg = !empty($f['note']) ? $f['note'] : $x['message'];
				if (!$db->query("INSERT INTO inw_stage_cleanup_log (batch_id, mode, a_id, pub_id, cust_id, j_id, current_stage, stage_folder, folder_path, file_count, size_bytes, result, message, done_by, done_on) VALUES ('"
					. $batch . "', '" . $mode . "', " . (int)$x['id'] . ", '" . $q($a['pub_id']) . "', " . (int)$a['cust_id'] . ", " . (int)$a['j_id'] . ", '" . $q($a['stage']) . "', '" . $q($f['stage']) . "', '"
					. $q($f['path']) . "', " . (int)$f['files'] . ", " . sprintf('%.0f', $f['size']) . ", '" . $q($result) . "', '" . $q(mb_substr((string)$msg, 0, 300)) . "', '" . $q($me['user_name']) . "', NOW())")) {
					$logError = 'The log could not be written: ' . $db->error;
				}
			}
		}
		unset($x);
		if ($action === 'dryrun') {
			@session_start();
			$_SESSION['sc_plan'] = array('batch' => $batch, 'at' => time(), 'folders' => $approved, 'downloads' => $GLOBALS['sc_downloads']);
		}
		$out(array('ok' => true, 'batch' => $batch, 'articles' => $res['articles'], 'log_error' => $logError));
	}
	$out(array('ok' => false, 'error' => 'Unknown request.'));
}

/* ---------- page ---------- */
$customers = $db->query("SELECT id, cust_name FROM adm_customer_master WHERE id IN (SELECT DISTINCT j_cust_id FROM adm_journals) ORDER BY cust_name");
$logs = $db->query("SELECT l.batch_id, l.mode, MAX(l.done_on) AS done_on, MAX(l.done_by) AS done_by, COUNT(DISTINCT l.a_id) AS arts,
		SUM(l.result IN ('deleted','would delete')) AS folders, SUM(IF(l.result IN ('deleted','would delete'), l.size_bytes, 0)) AS bytes,
		SUM(l.result = 'failed') AS failed, SUBSTRING(GROUP_CONCAT(DISTINCT l.pub_id SEPARATOR ', '), 1, 160) AS pubs
	FROM inw_stage_cleanup_log l GROUP BY l.batch_id, l.mode ORDER BY done_on DESC LIMIT 20");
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
      <div class="sc-msg" style="margin-top:8px;">Only FIN-stage articles are listed. The current FIN stage and the stage before it are kept; older FP / REV / FIN folders are deleted.</div>
    </div>
  </div></div>
  <div class="af-page" style="padding-top:0;">
    <div class="sc-msg sc-bad" id="sc-err" style="margin-bottom:8px;"></div>
    <div class="af-card sc-card" id="sc-list" hidden>
      <h2>1. Articles <span id="sc-count"></span></h2>
      <div class="sc-scroll"><table class="sc-tbl">
        <thead><tr><th><input type="checkbox" id="sc-all" title="Selects the next articles not yet cleaned (up to <?php echo SC_MAX; ?>)"></th><th>Article ID</th><th>Title</th><th>Stage</th><th>Status</th><th>Received</th><th>Due</th><th>Last cleanup</th></tr></thead>
        <tbody id="sc-rows"></tbody>
      </table></div>
      <div class="sc-bar">
        <button type="button" class="af-btn primary" id="sc-dry" disabled><i class="fa fa-search"></i> Dry run</button>
        <label style="margin:0;font-size:13px;"><input type="checkbox" id="sc-dl"> Also clean the "downloads" copy of the article</label>
        <span class="sc-msg" id="sc-sel"></span>
      </div>
    </div>
    <div class="af-card sc-card" id="sc-result" hidden>
      <h2 id="sc-rtitle"></h2>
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
    <div class="af-card sc-card">
      <h2>Recent activity <span>last 20 runs</span></h2>
      <div class="sc-scroll"><table class="sc-tbl">
        <thead><tr><th>When</th><th>By</th><th>Mode</th><th>Articles</th><th>Folders</th><th>Size</th><th>Failed</th><th>Article IDs</th></tr></thead>
        <tbody>
<?php if (!$logs || !$logs->num_rows) { ?><tr><td colspan="8" class="sc-msg">Nothing yet.</td></tr><?php } ?>
<?php while ($logs && ($l = $logs->fetch_assoc())) { ?>
          <tr><td><?php echo $e(date('d-M-Y H:i', strtotime($l['done_on']))); ?></td><td><?php echo $e($l['done_by']); ?></td>
            <td><?php echo $l['mode'] === 'DELETE' ? '<span class="sc-bad">Delete</span>' : 'Dry run'; ?></td><td><?php echo (int)$l['arts']; ?></td><td><?php echo (int)$l['folders']; ?></td>
            <td><?php echo $e($size($l['bytes'])); ?></td><td><?php echo (int)$l['failed']; ?></td><td><?php echo $e($l['pubs']); ?></td></tr>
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
  function clearPlan() { batch = ''; planned = []; $id('sc-result').hidden = true; $id('sc-word').value = ''; }
  function refresh() {
    var n = ticked().length;
    var rows = document.querySelectorAll('#sc-rows input'), total = rows.length;
    var none = $id('sc-all').checked && !n && total;
    $id('sc-sel').textContent = n ? n + ' of ' + total + ' selected (at most ' + MAX + ' per run)' : (none ? 'All listed articles are already cleaned - tick the rows to clean again' : '');
    $id('sc-dry').disabled = busy || !n || n > MAX;
    $id('sc-go').disabled = busy || !batch || $id('sc-word').value.trim() !== 'DELETE';
  }
  function filter() {
    var t = $id('sc-find').value.toLowerCase();
    Array.prototype.forEach.call($id('sc-rows').rows, function (r) { r.hidden = t && r.textContent.toLowerCase().indexOf(t) < 0; });
  }

  $id('sc-cust').onchange = function () {
    var j = $id('sc-jour'); j.length = 1; j.disabled = true; $id('sc-list').hidden = true; clearPlan(); err('');
    if (!this.value) { return; }
    post({ action: 'journals', cust_id: this.value }).then(function (d) {
      d.rows.forEach(function (x) { var o = el('option', x.name); o.value = x.id; j.appendChild(o); }); j.disabled = false;
    }).catch(function (x) { err(x.message); });
  };
  $id('sc-jour').onchange = function () {
    $id('sc-list').hidden = true; clearPlan(); err('');
    if (!this.value) { return; }
    post({ action: 'articles', cust_id: $id('sc-cust').value, j_id: this.value }).then(function (d) {
      var tb = $id('sc-rows'); tb.textContent = ''; $id('sc-all').checked = false;
      d.rows.forEach(function (a) {
        var tr = el('tr'), td = el('td'), c = el('input'); c.type = 'checkbox'; c.value = a.id; if (a.cleaned) { c.setAttribute('data-cleaned', '1'); } td.appendChild(c); tr.appendChild(td);
        [a.pub_id, a.title, a.stage, a.status, a.recv, a.due, a.cleaned].forEach(function (v) { tr.appendChild(el('td', v || '-')); });
        tb.appendChild(tr);
      });
      if (!d.rows.length) { var tr = el('tr'), td = el('td', 'No FIN-stage article in this journal.', 'sc-msg'); td.colSpan = 8; tr.appendChild(td); tb.appendChild(tr); }
      $id('sc-count').textContent = d.rows.length + ' FIN article(s)'; $id('sc-list').hidden = false; filter(); refresh();
    }).catch(function (x) { err(x.message); });
  };
  $id('sc-find').oninput = filter;
  $id('sc-all').onchange = function () {
    var on = this.checked, n = 0;
    Array.prototype.forEach.call(document.querySelectorAll('#sc-rows input'), function (c) { c.checked = on && !c.closest('tr').hidden && !c.hasAttribute('data-cleaned') && n++ < MAX; });
    clearPlan(); refresh();
  };
  $id('sc-rows').onchange = function () { clearPlan(); refresh(); };
  $id('sc-dl').onchange = function () { clearPlan(); refresh(); };
  $id('sc-word').oninput = refresh;

  function show(d, deleted) {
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
    var t = $id('sc-rtitle'); t.textContent = deleted ? '3. Deleted' : '2. Dry run - nothing has been deleted yet';
    t.appendChild(el('span', folders + ' folder(s), ' + size(bytes)));
    batch = !deleted && planned.length ? d.batch : '';
    $id('sc-confirm').hidden = !batch; $id('sc-word').value = ''; $id('sc-result').hidden = false;
    err(d.log_error);
  }
  function run(btn, data, deleted) {
    var html = btn.innerHTML; busy = true; btn.textContent = 'Working...'; err(''); refresh();
    post(data).then(function (d) { show(d, deleted); }).catch(function (x) { clearPlan(); err(x.message || 'Could not reach the server.'); })
      .then(function () { busy = false; btn.innerHTML = html; refresh(); });
  }
  $id('sc-dry').onclick = function () { clearPlan(); run(this, { action: 'dryrun', ids: ticked(), downloads: $id('sc-dl').checked ? 1 : '' }, false); };
  $id('sc-go').onclick = function () {
    var data = { action: 'delete', ids: planned, batch: batch, confirm: $id('sc-word').value };
    batch = ''; run(this, data, true);
  };
})();
</script>
<?php echo footer(); ?>
</body>
</html>
