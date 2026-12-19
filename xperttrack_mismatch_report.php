<?php include "includes/includes.php";
date_default_timezone_set('Asia/Kolkata');
include_once "includes/xperttrack_mismatch.php";

/* Reports > "Xperttrack Mismatch": open and resolved mismatches of all client portals, check history and CSV download.
 * The scheduled run (xperttrack-workflow-mismatch-all.php) fills it; "Check now" runs the same check on demand. Menu: sql/2026-12-19_xperttrack_mismatch.sql. */

const XM_SHOW = 500;   // rows on screen; the download has every row

$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
$q = function ($v) use ($db) { return $db->real_escape_string((string)$v); };

/* access comes from the role stored in the database, not from the role cookie */
$ok = false;
$me = '';
if (!empty($isLoggedIn) && !empty($_COOKIE['staff_login'])) {
	$r = $db->query("SELECT u.user_name FROM users u JOIN user_role_master r ON r.user_role_id = u.user_level
		JOIN wf_smenu s ON s.smenu_link = 'xperttrack_mismatch_report.php' AND FIND_IN_SET(s.smenu_id, r.smenu_id)
		WHERE u.user_name = '" . $q($_COOKIE['staff_login']) . "' LIMIT 1");
	if ($r && ($u = $r->fetch_assoc())) { $ok = true; $me = $u['user_name']; }
}
if (!$ok) { http_response_code(403); exit('You do not have access to the Xperttrack Mismatch report.'); }

xm_ensure_tables($db);
if (empty($_SESSION['xm_token'])) { $_SESSION['xm_token'] = bin2hex(random_bytes(16)); }

/* ---------- "Check now" ----------
 * The page calls this in the background (header X-Requested-With: fetch) and gets the result as JSON;
 * without JavaScript the form posts normally and the message shows after the redirect. */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'fetch';
	if (!isset($_POST['token']) || !hash_equals($_SESSION['xm_token'], (string)$_POST['token'])) {
		$done = array('bad', 'The page had expired. Reload it and try again.');
	} else {
		set_time_limit(0);
		$one = isset($_POST['portal']) && in_array($_POST['portal'], array_keys(xm_portals()), true) ? $_POST['portal'] : '';   // '' = all portals
		if ($ajax) { session_write_close(); }   // so other pages of this user are not held up while the portals are read
		$res = xm_run($db, $me, !empty($_POST['send']), xm_report_url(), $one);
		if ($res['busy']) {
			$done = array('bad', 'A check is already running. Try again in a minute.');
		} else {
			$msg = 'Check finished (' . ($one === '' ? 'all portals' : $one) . '): ' . $res['total'] . ' mismatch(es), ' . $res['new'] . ' new, ' . $res['resolved'] . ' resolved'
				. ($res['failed'] ? ', ' . $res['failed'] . ' portal(s) could not be checked' : '') . '. Email: ' . $res['mail'] . '.';
			$done = array($res['failed'] || strpos($res['mail'], 'Failed') === 0 ? 'bad' : 'ok', $msg);
		}
	}
	if ($ajax) {
		while (ob_get_level() > 0) { ob_end_clean(); }
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode(array('type' => $done[0], 'message' => $done[1]), JSON_INVALID_UTF8_SUBSTITUTE);
		exit;
	}
	$_SESSION['xm_flash'] = $done;
	header('Location: xperttrack_mismatch_report.php');
	exit;
}
$flash = isset($_SESSION['xm_flash']) ? $_SESSION['xm_flash'] : null;
unset($_SESSION['xm_flash']);

/* ---------- filters ---------- */
$get = function ($k, $d = '') { return isset($_GET[$k]) && !is_array($_GET[$k]) ? trim($_GET[$k]) : $d; };
$date = function ($v) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : ''; };
$portals = array_keys(xm_portals());
$state = in_array($get('state'), array('open', 'resolved', 'all'), true) ? $get('state') : 'open';
$portal = in_array($get('portal'), $portals, true) ? $get('portal') : '';
$pub = $get('pub');
$from = $date($get('from'));
$to = $date($get('to'));

$w = array('1=1');
if ($state === 'open') { $w[] = 'resolved_on IS NULL'; }
if ($state === 'resolved') { $w[] = 'resolved_on IS NOT NULL'; }
if ($portal !== '') { $w[] = "portal = '" . $q($portal) . "'"; }
if ($pub !== '') { $w[] = "pub_id LIKE '%" . $q($pub) . "%'"; }
if ($from !== '') { $w[] = "first_seen >= '$from 00:00:00'"; }
if ($to !== '') { $w[] = "first_seen <= '$to 23:59:59'"; }
$where = ' WHERE ' . implode(' AND ', $w);
$sql = "SELECT *, DATEDIFF(COALESCE(resolved_on, NOW()), first_seen) AS days FROM inw_xperttrack_mismatch" . $where . " ORDER BY resolved_on IS NOT NULL, first_seen DESC, portal, pub_id";

$when = function ($v) { return $v ? date('d-M-Y H:i', strtotime($v)) : '-'; };

/* next scheduled run; it only happens while the server task keeps calling in (every 5 minutes) */
$sch = xm_schedule($db);
$next = xm_next_run($sch, time());
$nextText = $next ? 'Next scheduled run ' . date('D, d-M-Y H:i', $next) : 'Scheduled run is off';
if ($next && (!$sch['last_tick'] || time() - strtotime($sch['last_tick']) > 15 * 60)) { $nextText .= ' - server task is not running'; }

/* ---------- Excel (CSV) download ---------- */
if ($get('export') === '1') {
	while (ob_get_level() > 0) { ob_end_clean(); }
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="xperttrack-mismatch_' . $state . '_' . date('Y-m-d') . '.csv"');
	$f = fopen('php://output', 'w');
	fwrite($f, "\xEF\xBB\xBF");
	fputcsv($f, array('Portal', 'Article ID', 'Customer', 'Journal', 'Workflow stage', 'Workflow status', 'Portal stage', 'Dispatched on', 'First detected', 'Last seen', 'Resolved on', 'Days', 'Times detected'));
	$r = $db->query($sql);
	while ($r && ($x = $r->fetch_assoc())) {
		$line = array($x['portal'], $x['pub_id'], $x['cust_name'], $x['j_code'], $x['wf_stage'], $x['wf_status'], $x['portal_stage'],
			$when($x['dispatched_on']), $when($x['first_seen']), $when($x['last_seen']), $when($x['resolved_on']), $x['days'], $x['seen_count']);
		/* stop a value being run as a formula when the file is opened in Excel */
		fputcsv($f, array_map(function ($v) { $v = (string)$v; return $v !== '' && $v !== '-' && strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v; }, $line));
	}
	exit;
}

/* ---------- page data ---------- */
$open = array_fill_keys($portals, 0);
$r = $db->query("SELECT portal, COUNT(*) AS n FROM inw_xperttrack_mismatch WHERE resolved_on IS NULL GROUP BY portal");
while ($r && ($x = $r->fetch_assoc())) { $open[$x['portal']] = (int)$x['n']; }

$runs = array();
$r = $db->query("SELECT * FROM inw_xperttrack_mismatch_run ORDER BY id DESC LIMIT 100");
while ($r && ($x = $r->fetch_assoc())) { $runs[] = $x; }
/* each card shows the newest check that included that portal (a manual check can be for one portal only) */
$last = array();
foreach ($runs as $x) { $last += (array)json_decode($x['portal_result'], true); }

$r = $db->query("SELECT COUNT(*) AS n FROM inw_xperttrack_mismatch" . $where);
$count = $r ? (int)$r->fetch_assoc()['n'] : 0;
$rows = $db->query($sql . ' LIMIT ' . XM_SHOW);
$link = function ($more) use ($state, $portal, $pub, $from, $to) {
	return 'xperttrack_mismatch_report.php?' . http_build_query(array_merge(array('state' => $state, 'portal' => $portal, 'pub' => $pub, 'from' => $from, 'to' => $to), $more));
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
    .xm-card{margin-bottom:16px;padding:12px 14px;}
    .xm-sum{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px;}
    .xm-sum a{flex:1;background:#fff;border:1px solid #e4e9ef;border-top:4px solid #1e9e61;border-radius:12px;padding:8px 18px;min-width:140px;text-decoration:none;color:#14304a;font-weight:700;}
    .xm-sum a.has{border-top-color:#d64545;} .xm-sum a.fail{border-top-color:#d98a06;}
    .xm-sum a.on{background:#eef3f8;border-color:#1b6ca8;}
    .xm-sum b{display:block;font-size:26px;line-height:1.2;}
    .xm-sum small{display:block;font-size:11px;color:#6b7785;font-weight:600;}
    .xm-sum a.fail small{color:#b06f00;}
    .xm-scroll{max-height:560px;overflow:auto;border:1px solid #e4e9ef;border-radius:10px;}
    .xm-tbl{width:100%;border-collapse:collapse;font-size:13px;}
    .xm-tbl th{position:sticky;top:0;background:#eef3f8;color:#14304a;font-size:11px;text-transform:uppercase;padding:9px 10px;text-align:left;white-space:nowrap;}
    .xm-tbl td{padding:8px 10px;border-bottom:1px solid #eef1f5;vertical-align:top;background:#fff;}
    .xm-msg{font-size:12.5px;color:#6b7785;} .xm-bad{color:#d64545;font-weight:700;} .xm-ok{color:#1e9e61;font-weight:700;}
    .xm-flash{padding:10px 16px;border-radius:10px;margin-bottom:12px;font-weight:600;}
    .xm-flash.ok{background:#eaf7f0;color:#1e8a55;} .xm-flash.bad{background:#fdecec;color:#c63b3b;}
    .xm-run{display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin:0;}
    .xm-run label{margin:0;font-weight:600;}
    .xm-run select{width:auto;min-width:140px;height:38px;}
  </style>
</head>
<body>
<div class="wholeouter">
  <?php include("includes/top-header.php"); ?>
  <div class="af-page" style="padding-bottom:0;">
    <div class="af-hero">
      <div><small>Reports</small><h1>Xperttrack Mismatch</h1>
        <small id="xm-last"><?php echo $runs ?'Last check ' . $e($when($runs[0]['run_on'])) . ' by ' . $e($runs[0]['run_by']) : 'Not checked yet'; ?><br><i class="fa fa-clock-o"></i> <?php echo $e($nextText); ?></small></div>
      <form class="xm-run" method="post" action="xperttrack_mismatch_report.php">
        <input type="hidden" name="token" value="<?php echo $e($_SESSION['xm_token']); ?>">
        <select class="form-control" name="portal" title="Portal to check"><option value="">All portals</option>
<?php foreach ($portals as $name) { ?>
          <option value="<?php echo $e($name); ?>"><?php echo $e($name); ?></option>
<?php } ?>
        </select>
        <label><input type="checkbox" name="send" value="1"> Send email also</label>
        <button type="submit" class="af-btn"><i class="fa fa-refresh"></i> Check now</button>
<?php if (xm_user($db, 'xperttrack_mismatch_schedule.php', true) !== '') { ?>
        <a class="af-btn" href="xperttrack_mismatch_schedule.php"><i class="fa fa-clock-o"></i> Email schedule</a>
<?php } ?>
      </form>
    </div>
  </div>
  <div class="af-page" style="padding-bottom:0;">
    <div id="xm-flash" aria-live="polite"><?php if ($flash) { ?><div class="xm-flash <?php echo $e($flash[0]); ?>"><?php echo $e($flash[1]); ?></div><?php } ?></div>
    <div class="xm-sum" id="xm-cards">
<?php foreach ($portals as $name) {
	$failed = isset($last[$name]) && empty($last[$name]['ok']);
	$cls = $failed ? 'fail' : ($open[$name] ? 'has' : '');
	if ($portal === $name) { $cls .= ' on'; }
	$note = !isset($last[$name]) ? 'Not checked yet' : ($failed ? 'Last check failed' : ($open[$name] ? 'Open mismatch' : 'All matched'));
?>
      <a class="<?php echo trim($cls); ?>" href="<?php echo $e($link(array('portal' => $portal === $name ? '' : $name, 'state' => 'open'))); ?>"<?php echo $failed ? ' title="' . $e($last[$name]['error']) . '"' : ''; ?>>
        <?php echo $e($name); ?><b><?php echo (int)$open[$name]; ?></b><small><?php echo $e($note); ?></small></a>
<?php } ?>
    </div>
  </div>
  <div class="af-page" style="padding-bottom:0;"><div class="af-wrap">
    <form class="formouter" method="get" action="xperttrack_mismatch_report.php">
      <div class="af-bar">
        <div class="af-field"><label>Status</label>
          <select class="form-control" name="state">
<?php foreach (array('open' => 'Open', 'resolved' => 'Resolved', 'all' => 'All') as $k => $t) { ?>
            <option value="<?php echo $k; ?>"<?php echo $state === $k ? ' selected' : ''; ?>><?php echo $t; ?></option>
<?php } ?>
          </select>
        </div>
        <div class="af-field"><label>Portal</label>
          <select class="form-control" name="portal"><option value="">All</option>
<?php foreach ($portals as $name) { ?>
            <option value="<?php echo $e($name); ?>"<?php echo $portal === $name ? ' selected' : ''; ?>><?php echo $e($name); ?></option>
<?php } ?>
          </select>
        </div>
        <div class="af-field"><label>Article ID</label><input class="form-control" type="text" name="pub" value="<?php echo $e($pub); ?>"></div>
        <div class="af-field date"><label>Detected from</label><input class="form-control" type="date" name="from" value="<?php echo $e($from); ?>"></div>
        <div class="af-field date"><label>Detected to</label><input class="form-control" type="date" name="to" value="<?php echo $e($to); ?>"></div>
        <div class="af-actions">
          <button type="submit" class="af-btn primary"><i class="fa fa-search"></i> Show</button>
          <a class="af-btn dark" href="<?php echo $e($link(array('export' => 1))); ?>"><i class="fa fa-file-excel-o"></i> Excel</a>
          <a class="af-btn" href="xperttrack_mismatch_report.php" title="Clear"><i class="fa fa-refresh"></i></a>
        </div>
      </div>
    </form>
  </div></div>
  <div class="af-page" style="padding-top:0;">
    <div class="af-card xm-card" id="xm-list">
      <div class="xm-msg" style="margin-bottom:8px;"><?php echo $count; ?> article(s)<?php echo $count > XM_SHOW ? ', first ' . XM_SHOW . ' shown. The Excel file has all of them.' : ''; ?></div>
      <div class="xm-scroll"><table class="xm-tbl">
        <thead><tr><th>Portal</th><th>Article ID</th><th>Customer / Journal</th><th>Workflow stage</th><th>Portal stage</th><th>Dispatched on</th><th>First detected</th><th>Last seen</th><th>Status</th><th>Days</th></tr></thead>
        <tbody>
<?php if (!$rows || !$rows->num_rows) { ?><tr><td colspan="10" class="xm-msg">Nothing found for these filters.</td></tr><?php } ?>
<?php while ($rows && ($x = $rows->fetch_assoc())) { ?>
          <tr>
            <td><?php echo $e($x['portal']); ?></td>
            <td style="white-space:nowrap"><b><?php echo $e($x['pub_id']); ?></b></td>
            <td><?php echo $e($x['cust_name']); ?><div class="xm-msg"><?php echo $e($x['j_code']); ?></div></td>
            <td><?php echo $e($x['wf_stage']); ?><div class="xm-msg"><?php echo $e($x['wf_status']); ?></div></td>
            <td><?php echo $e($x['portal_stage']); ?></td>
            <td style="white-space:nowrap"><?php echo $e($when($x['dispatched_on'])); ?></td>
            <td style="white-space:nowrap"><?php echo $e($when($x['first_seen'])); ?></td>
            <td style="white-space:nowrap"><?php echo $e($when($x['last_seen'])); ?></td>
            <td><?php if ($x['resolved_on']) { ?><span class="xm-ok">Resolved</span><div class="xm-msg"><?php echo $e($when($x['resolved_on'])); ?></div><?php } else { ?><span class="xm-bad">Open</span><?php } ?></td>
            <td><?php echo (int)$x['days']; ?></td>
          </tr>
<?php } ?>
        </tbody>
      </table></div>
    </div>
    <div class="af-card xm-card" id="xm-runs">
      <div style="font-weight:700;margin-bottom:8px;">Recent checks</div>
      <div class="xm-scroll" style="max-height:320px;"><table class="xm-tbl">
        <thead><tr><th>When</th><th>By</th><th>Checked</th><th>Mismatches</th><th>New</th><th>Resolved</th><th>Portals not checked</th><th>Email</th></tr></thead>
        <tbody>
<?php if (!$runs) { ?><tr><td colspan="8" class="xm-msg">No check has run yet.</td></tr><?php } ?>
<?php foreach (array_slice($runs, 0, 15) as $x) {
	$bad = array();
	$done = (array)json_decode($x['portal_result'], true);
	foreach ($done as $name => $p) { if (empty($p['ok'])) { $bad[] = '<span title="' . $e($p['error']) . '">' . $e($name) . '</span>'; } }
?>
          <tr><td style="white-space:nowrap"><?php echo $e($when($x['run_on'])); ?></td><td><?php echo $e($x['run_by']); ?></td><td><?php echo count($done) === count($portals) ? 'All' : $e(implode(', ', array_keys($done))); ?></td>
            <td><?php echo (int)$x['total']; ?></td><td><?php echo (int)$x['new_count']; ?></td><td><?php echo (int)$x['resolved_count']; ?></td>
            <td class="<?php echo $bad ? 'xm-bad' : 'xm-msg'; ?>"><?php echo $bad ? implode(', ', $bad) : '-'; ?></td>
            <td class="xm-msg"><?php echo $e($x['mail_status']); ?></td></tr>
<?php } ?>
        </tbody>
      </table></div>
    </div>
  </div>
</div>
<?php echo scripts(); ?>
<script>
/* "Check now" without reloading: run the check, show its message, then refresh only the parts that changed */
(function () {
  var form = document.querySelector('form.xm-run'), note = document.getElementById('xm-flash');
  if (!form || !window.fetch || !window.DOMParser || !window.FormData) { return; }
  var button = form.querySelector('button[type=submit]'), label = button.innerHTML;
  function say(type, text) {
    var box = document.createElement('div');
    box.className = 'xm-flash ' + type;
    box.textContent = text;
    note.innerHTML = '';
    note.appendChild(box);
  }
  function refresh() {
    return fetch(location.href, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
      var fresh = new DOMParser().parseFromString(html, 'text/html');
      ['xm-last', 'xm-cards', 'xm-list', 'xm-runs'].forEach(function (id) {
        var now = document.getElementById(id), next = fresh.getElementById(id);
        if (now && next) { now.innerHTML = next.innerHTML; }
      });
    });
  }
  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var data = new FormData(form);
    button.disabled = true;
    button.textContent = 'Checking...';
    note.innerHTML = '';
    fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json(); })
      .then(function (res) { say(res.type, res.message); return refresh(); })
      .catch(function () { say('bad', 'No reply from the server. Reload the page to see whether the check ran.'); })
      .then(function () { button.disabled = false; button.innerHTML = label; });
  });
})();
</script>
<?php echo footer(); ?>
</body>
</html>
