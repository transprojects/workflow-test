<?php include "includes/includes.php";
date_default_timezone_set('Asia/Kolkata');

/* Reports > "Folder Cleanup Log": what Stage Folder Cleanup deleted (or listed in a dry run), with filters and an Excel (CSV) download.
 * Read only; the rows come from inw_stage_cleanup_log. Menu: sql/2026-12-12_stage_cleanup.sql. */

const SCL_SHOW = 500;   // rows on screen; the download has every row

$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
$q = function ($v) use ($db) { return $db->real_escape_string((string)$v); };

/* access comes from the role stored in the database, not from the role cookie */
$ok = false;
if (!empty($isLoggedIn) && !empty($_COOKIE['staff_login'])) {
	$r = $db->query("SELECT 1 FROM users u JOIN user_role_master r ON r.user_role_id = u.user_level
		JOIN wf_smenu s ON s.smenu_link = 'stage_cleanup_log.php' AND FIND_IN_SET(s.smenu_id, r.smenu_id)
		WHERE u.user_name = '" . $q($_COOKIE['staff_login']) . "' LIMIT 1");
	$ok = $r && $r->num_rows > 0;
}
if (!$ok) { http_response_code(403); exit('You do not have access to the Folder Cleanup Log.'); }

/* ---------- filters ---------- */
$get = function ($k, $d = '') { return isset($_GET[$k]) && !is_array($_GET[$k]) ? trim($_GET[$k]) : $d; };
$date = function ($v, $d) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $d; };
$from = $date($get('from'), date('Y-m-d', strtotime('-30 days')));
$to = $date($get('to'), date('Y-m-d'));
$cust = (int)$get('cust');
$jour = (int)$get('jour');
$pub = $get('pub');
$mode = in_array($get('mode', 'DELETE'), array('DELETE', 'DRYRUN', 'ALL'), true) ? $get('mode', 'DELETE') : 'DELETE';
$result = in_array($get('result'), array('deleted', 'failed', 'kept', 'skipped', 'would delete'), true) ? $get('result') : '';

$batch = preg_match('/^[a-f0-9]{16}$/', $get('batch')) ? $get('batch') : '';     // one run, opened from Stage Folder Cleanup > Recent activity
if ($batch !== '') { $mode = 'ALL'; }
$w = $batch !== '' ? array("l.batch_id = '$batch'") : array("l.done_on >= '$from 00:00:00'", "l.done_on <= '$to 23:59:59'");
if ($mode !== 'ALL') { $w[] = "l.mode = '$mode'"; }
if ($result !== '') { $w[] = "l.result = '" . $q($result) . "'"; }
if ($cust) { $w[] = "l.cust_id = $cust"; }
if ($jour) { $w[] = "l.j_id = $jour"; }
if ($pub !== '') { $w[] = "l.pub_id LIKE '%" . $q($pub) . "%'"; }
$where = ' WHERE ' . implode(' AND ', $w);
$sql = "SELECT l.*, c.cust_name, j.j_code FROM inw_stage_cleanup_log l
	LEFT JOIN adm_customer_master c ON c.id = l.cust_id LEFT JOIN adm_journals j ON j.j_id = l.j_id" . $where . " ORDER BY l.id DESC";

/* ---------- Excel (CSV) download ---------- */
if ($get('export') === '1') {
	while (ob_get_level() > 0) { ob_end_clean(); }
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="folder-cleanup-log_' . $from . '_to_' . $to . '.csv"');
	$f = fopen('php://output', 'w');
	fwrite($f, "\xEF\xBB\xBF");
	fputcsv($f, array('Date', 'Time', 'User', 'Mode', 'Customer', 'Journal', 'Article ID', 'Article stage', 'Folder', 'Result', 'Files', 'Size (MB)', 'Path', 'Message', 'Batch'));
	$r = $db->query($sql, MYSQLI_USE_RESULT);
	while ($r && ($x = $r->fetch_assoc())) {
		$line = array(date('d-M-Y', strtotime($x['done_on'])), date('H:i:s', strtotime($x['done_on'])), $x['done_by'], $x['mode'] === 'DELETE' ? 'Delete' : 'Dry run',
			html_entity_decode((string)$x['cust_name']), $x['j_code'], $x['pub_id'], $x['current_stage'], $x['stage_folder'], $x['result'], $x['file_count'],
			round($x['size_bytes'] / 1048576, 2), $x['folder_path'], $x['message'], $x['batch_id']);
		/* stop a value being run as a formula when the file is opened in Excel */
		fputcsv($f, array_map(function ($v) { $v = (string)$v; return $v !== '' && strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v; }, $line));
	}
	exit;
}

/* ---------- page ---------- */
$r = $db->query("SELECT COUNT(*) AS n, COUNT(DISTINCT l.a_id) AS arts, COALESCE(SUM(l.result = 'deleted'), 0) AS deleted, COALESCE(SUM(l.result = 'failed'), 0) AS failed,
		COALESCE(SUM(IF(l.result = 'deleted', l.file_count, 0)), 0) AS files, COALESCE(SUM(IF(l.result = 'deleted', l.size_bytes, 0)), 0) AS bytes
	FROM inw_stage_cleanup_log l" . $where);
$tot = $r ? $r->fetch_assoc() : null;
$rows = $tot ? $db->query($sql . ' LIMIT ' . SCL_SHOW) : null;
$customers = $db->query("SELECT id, cust_name FROM adm_customer_master WHERE id IN (SELECT DISTINCT cust_id FROM inw_stage_cleanup_log) ORDER BY cust_name");
$journals = $db->query("SELECT j_id, j_code, j_cust_id FROM adm_journals WHERE j_id IN (SELECT DISTINCT j_id FROM inw_stage_cleanup_log) ORDER BY j_code");
$size = function ($b) { $u = array('B', 'KB', 'MB', 'GB', 'TB'); $i = 0; $b = (float)$b; while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; } return round($b, 1) . ' ' . $u[$i]; };
$export = 'stage_cleanup_log.php?' . http_build_query(array('from' => $from, 'to' => $to, 'cust' => $cust, 'jour' => $jour, 'pub' => $pub, 'mode' => $mode, 'result' => $result, 'batch' => $batch, 'export' => 1));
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
    .sc-sum{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px;}
    .sc-sum div{background:#fff;border:1px solid #e4e9ef;border-radius:12px;padding:8px 18px;min-width:130px;font-size:11px;text-transform:uppercase;color:#6b7785;font-weight:700;}
    .sc-sum b{display:block;font-size:20px;color:#14304a;}
    .sc-scroll{max-height:560px;overflow:auto;border:1px solid #e4e9ef;border-radius:10px;}
    .sc-tbl{width:100%;border-collapse:collapse;font-size:13px;}
    .sc-tbl th{position:sticky;top:0;background:#eef3f8;color:#14304a;font-size:11px;text-transform:uppercase;padding:9px 10px;text-align:left;white-space:nowrap;}
    .sc-tbl td{padding:8px 10px;border-bottom:1px solid #eef1f5;vertical-align:top;background:#fff;}
    .sc-path{font-size:11.5px;color:#6b7785;word-break:break-all;min-width:240px;}
    .sc-msg{font-size:12.5px;color:#6b7785;} .sc-bad{color:#d64545;font-weight:700;} .sc-ok{color:#1e9e61;font-weight:700;}
  </style>
</head>
<body>
<div class="wholeouter">
  <?php include("includes/top-header.php"); ?>
  <div class="af-page" style="padding-bottom:0;">
    <div class="af-hero"><div><small>Reports</small><h1>Folder Cleanup Log</h1></div></div>
  </div>
  <div class="af-page"><div class="af-wrap">
    <form class="formouter" method="get" action="stage_cleanup_log.php">
      <div class="af-bar">
        <div class="af-field date"><label>From</label><input class="form-control" type="date" name="from" value="<?php echo $e($from); ?>"></div>
        <div class="af-field date"><label>To</label><input class="form-control" type="date" name="to" value="<?php echo $e($to); ?>"></div>
        <div class="af-field"><label>Customer</label>
          <select class="form-control" name="cust" id="scl-cust"><option value="">All</option>
<?php while ($customers && ($c = $customers->fetch_assoc())) { ?>
            <option value="<?php echo (int)$c['id']; ?>"<?php echo $cust === (int)$c['id'] ? ' selected' : ''; ?>><?php echo $e(html_entity_decode($c['cust_name'])); ?></option>
<?php } ?>
          </select>
        </div>
        <div class="af-field"><label>Journal</label>
          <select class="form-control" name="jour" id="scl-jour"><option value="">All</option>
<?php while ($journals && ($j = $journals->fetch_assoc())) { ?>
            <option data-c="<?php echo (int)$j['j_cust_id']; ?>" value="<?php echo (int)$j['j_id']; ?>"<?php echo $jour === (int)$j['j_id'] ? ' selected' : ''; ?>><?php echo $e($j['j_code']); ?></option>
<?php } ?>
          </select>
        </div>
        <div class="af-field"><label>Article ID</label><input class="form-control" type="text" name="pub" value="<?php echo $e($pub); ?>"></div>
        <div class="af-field"><label>Mode</label>
          <select class="form-control" name="mode">
<?php foreach (array('DELETE' => 'Delete', 'DRYRUN' => 'Dry run', 'ALL' => 'Both') as $k => $t) { ?>
            <option value="<?php echo $k; ?>"<?php echo $mode === $k ? ' selected' : ''; ?>><?php echo $t; ?></option>
<?php } ?>
          </select>
        </div>
        <div class="af-field"><label>Result</label>
          <select class="form-control" name="result"><option value="">All</option>
<?php foreach (array('deleted', 'failed', 'kept', 'skipped', 'would delete') as $k) { ?>
            <option value="<?php echo $k; ?>"<?php echo $result === $k ? ' selected' : ''; ?>><?php echo ucfirst($k); ?></option>
<?php } ?>
          </select>
        </div>
        <div class="af-actions">
          <button type="submit" class="af-btn primary"><i class="fa fa-search"></i> Show</button>
          <a class="af-btn dark" href="<?php echo $e($export); ?>"><i class="fa fa-file-excel-o"></i> Excel</a>
          <a class="af-btn" href="stage_cleanup_log.php" title="Clear"><i class="fa fa-refresh"></i></a>
        </div>
      </div>
    </form>
  </div></div>
  <div class="af-page" style="padding-top:0;">
<?php if (!$tot) { ?>
    <div class="af-card sc-card sc-bad">The log table is missing. Run sql/2026-12-12_stage_cleanup.sql on this database.</div>
<?php } else { ?>
<?php if ($batch !== '') { ?>
    <div class="af-card sc-card">Showing <b>one run only</b> (the dates above are not applied). <a href="stage_cleanup_log.php">Show the full log</a></div>
<?php } ?>
    <div class="sc-sum">
      <div>Articles<b><?php echo (int)$tot['arts']; ?></b></div>
      <div>Folders deleted<b><?php echo (int)$tot['deleted']; ?></b></div>
      <div>Files deleted<b><?php echo (int)$tot['files']; ?></b></div>
      <div>Space freed<b><?php echo $e($size($tot['bytes'])); ?></b></div>
      <div>Failed<b<?php echo (int)$tot['failed'] ? ' class="sc-bad"' : ''; ?>><?php echo (int)$tot['failed']; ?></b></div>
    </div>
    <div class="af-card sc-card">
      <div class="sc-msg" style="margin-bottom:8px;"><?php echo (int)$tot['n']; ?> row(s)<?php echo (int)$tot['n'] > SCL_SHOW ? ', newest ' . SCL_SHOW . ' shown. The Excel file has all of them.' : ''; ?></div>
      <div class="sc-scroll"><table class="sc-tbl">
        <thead><tr><th>When</th><th>User</th><th>Mode</th><th>Customer / Journal</th><th>Article ID</th><th>Stage</th><th>Folder</th><th>Result</th><th>Files</th><th>Size</th><th>Path / message</th></tr></thead>
        <tbody>
<?php if (!$rows || !$rows->num_rows) { ?><tr><td colspan="11" class="sc-msg">Nothing found for these filters.</td></tr><?php } ?>
<?php while ($rows && ($x = $rows->fetch_assoc())) { ?>
          <tr><td style="white-space:nowrap"><?php echo $e(date('d-M-Y H:i', strtotime($x['done_on']))); ?></td><td><?php echo $e($x['done_by']); ?></td>
            <td><?php echo $x['mode'] === 'DELETE' ? 'Delete' : 'Dry run'; ?></td>
            <td><?php echo $e(html_entity_decode((string)$x['cust_name'])); ?><div class="sc-msg"><?php echo $e($x['j_code']); ?></div></td>
            <td><?php echo $e($x['pub_id']); ?></td><td><?php echo $e($x['current_stage']); ?></td><td><?php echo $e($x['stage_folder']); ?></td>
            <td class="<?php echo $x['result'] === 'deleted' ? 'sc-ok' : ($x['result'] === 'failed' ? 'sc-bad' : 'sc-msg'); ?>"><?php echo $e(ucfirst($x['result'])); ?></td>
            <td><?php echo (int)$x['file_count']; ?></td><td style="white-space:nowrap"><?php echo $e($size($x['size_bytes'])); ?></td>
            <td class="sc-path"><?php echo $e($x['folder_path']); ?><?php if ((string)$x['message'] !== '') { ?><div><?php echo $e($x['message']); ?></div><?php } ?></td></tr>
<?php } ?>
        </tbody>
      </table></div>
    </div>
<?php } ?>
  </div>
</div>
<?php echo scripts(); ?>
<script>
/* journal list follows the chosen customer */
(function () {
  var c = document.getElementById('scl-cust'), j = document.getElementById('scl-jour'), all = Array.prototype.slice.call(j.options, 1);
  function fill() {
    var keep = j.value; j.length = 1;
    all.forEach(function (o) { if (!c.value || o.getAttribute('data-c') === c.value) { j.appendChild(o); } });
    j.value = keep; if (j.selectedIndex < 0) { j.value = ''; }
  }
  c.onchange = fill; fill();
})();
</script>
<?php echo footer(); ?>
</body>
</html>
