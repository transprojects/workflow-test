<?php include "includes/includes.php";
/* All departments' file movements of one customer + journal + input type on one screen (/centralmovefiles),
   and "copy this setup to other journals of the customer". Adding a new source department stays on Add File Movement. */
include_once __DIR__.'/includes/change_log_mail.php';
require_once __DIR__.'/includes/mf_cut.php'; mf_cut_ensure($db);
require_once __DIR__.'/includes/mf_input_type.php'; mf_input_ensure($db);
require_once __DIR__.'/includes/mf_optional.php'; mf_optional_ensure($db);

function mfc_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$cust_id = (int)(isset($_REQUEST['cust_id']) ? $_REQUEST['cust_id'] : 0);
$j_id = (int)(isset($_REQUEST['j_id']) ? $_REQUEST['j_id'] : 0);
$input_type = trim((string)(isset($_REQUEST['input_type']) ? $_REQUEST['input_type'] : 'Word'));
$it_sql = $db->real_escape_string($input_type);
$where = "m.cust_id = ".$cust_id." AND m.j_id = ".$j_id." AND m.input_type = '".$it_sql."'";
$msg = ''; $err = '';
$action = isset($_POST['action']) ? $_POST['action'] : '';

if ($action === 'save' && $cust_id && $j_id) {
	$changes = json_decode(isset($_POST['payload']) ? $_POST['payload'] : '', true);
	if (!is_array($changes)) { $err = 'Nothing was saved: the changes could not be read.'; }
	else {
		$logs = array(); $saved = 0;
		foreach ($changes as $f_id => $c) {
			$r = $db->query("SELECT d.* FROM inw_move_files_dept_wise d JOIN inw_move_files m ON m.mf_id = d.mf_id WHERE d.f_id = ".(int)$f_id." AND ".$where);
			$old = $r ? $r->fetch_assoc() : null;
			if (!$old) { continue; }
			$new = array(
				'move_files' => substr(mf_clean_list($c['files']), 0, 125),
				'move_folders' => substr(mf_clean_list($c['folders']), 0, 125),
				'cut_move' => empty($c['cut']) ? 0 : 1,
				'cut_optional' => empty($c['cutopt']) ? 0 : 1,
			);
			$new['optional_files'] = substr(mf_clean_optional($new['move_files'], (string)$c['optional']), 0, 125);
			$set = array();
			foreach ($new as $k => $v) {
				if ((string)$old[$k] === (string)$v) { continue; }
				$set[] = "`".$k."` = '".$db->real_escape_string($v)."'";
				$logs[$old['mf_id']][] = "Stage: ".$old['stage']." | Dept: ".$old['dept_id']." | ".$k." : '".$old[$k]."' -> '".$v."'";
			}
			if (!$set) { continue; }
			if ($db->query("UPDATE inw_move_files_dept_wise SET ".implode(', ', $set)." WHERE f_id = ".(int)$f_id)) { $saved++; }
			else { $err = 'Some rows could not be saved: '.$db->error; }
		}
		foreach ($logs as $mf_id => $lines) {
			try { send_change_log_mail('Move Files', $mf_id, implode("\r\n", $lines), count($lines)); }
			catch (Exception $e) { error_log('move-files-central change-log mail failed: '.$e->getMessage()); }
		}
		$msg = $saved.' row(s) updated.';
	}
}

/* What a copy would touch: per chosen journal and source department, EVERY record that journal already has for it
   (old duplicates included, so none keeps outdated settings); an empty list means a new record is created.
   The source record of a department is its oldest one, the one Start Work reads first. */
function mfc_copy_plan($db, $cust_id, $j_id, $it_sql, $targets)
{
	$sources = array();
	$r = $db->query("SELECT mf_id, dept_id FROM inw_move_files WHERE cust_id = ".$cust_id." AND j_id = ".$j_id." AND input_type = '".$it_sql."' ORDER BY mf_id");
	while ($r && ($x = $r->fetch_assoc())) { if (!isset($sources[$x['dept_id']])) { $sources[$x['dept_id']] = (int)$x['mf_id']; } }
	$plan = array();
	foreach (array_unique($targets) as $t) {
		$r = $db->query("SELECT j_code, j_name FROM adm_journals WHERE j_id = ".$t." AND j_cust_id = ".$cust_id);
		if ($t === $j_id || !$r || !($jn = $r->fetch_assoc())) { continue; }
		$depts = array();
		foreach ($sources as $d => $src) {
			$ids = array();
			$r = $db->query("SELECT mf_id FROM inw_move_files WHERE cust_id = ".$cust_id." AND j_id = ".$t." AND dept_id = ".(int)$d." AND input_type = '".$it_sql."' ORDER BY mf_id");
			while ($r && ($x = $r->fetch_assoc())) { $ids[] = (int)$x['mf_id']; }
			$depts[$d] = array('source' => $src, 'targets' => $ids);
		}
		$plan[$t] = array('code' => $jn['j_code'], 'name' => trim(html_entity_decode((string)$jn['j_name'], ENT_QUOTES, 'UTF-8')), 'depts' => $depts);
	}
	return $plan;
}

/* movement rows of one record that actually move something, keyed "stage|destination" */
function mfc_movements($db, $mf)
{
	$out = array();
	$r = $db->query("SELECT stage, dept_id, move_files, optional_files, move_name_rules, move_folders, cut_move, cut_optional FROM inw_move_files_dept_wise WHERE mf_id = ".(int)$mf." ORDER BY f_id");
	while ($r && ($x = $r->fetch_assoc())) {
		$v = array('files' => mf_clean_list($x['move_files']), 'optional' => mf_clean_list($x['optional_files']), 'folders' => mf_clean_list($x['move_folders']), 'rules' => trim((string)$x['move_name_rules']));
		if ($v['files'] === '' && $v['optional'] === '' && $v['folders'] === '') { continue; }
		$v['cut'] = (int)$x['cut_move']; $v['cutopt'] = (int)$x['cut_optional'];
		$k = $x['stage'].'|'.$x['dept_id'];
		if (!isset($out[$k])) { $out[$k] = $v; }
	}
	return $out;
}

$targets = array_values(array_filter(array_map('intval', isset($_POST['targets']) ? (array)$_POST['targets'] : array())));

/* popup before copying: lists every change, writes nothing */
if ($action === 'preview' && $cust_id && $j_id) {
	$dn = array();
	$r = $db->query("SELECT dept_code, dept_name FROM adm_dept_master");
	while ($r && ($x = $r->fetch_assoc())) { $dn[$x['dept_code']] = $x['dept_name']; }
	$name = function ($c) use ($dn) { return isset($dn[$c]) ? $dn[$c] : $c; };
	$text = function ($v) {
		if (!$v) { return ''; }
		$p = array();
		if ($v['files'] !== '') { $p[] = $v['files'].($v['cut'] ? ' (cut)' : ''); }
		if ($v['optional'] !== '') { $p[] = 'optional '.$v['optional'].($v['cutopt'] ? ' (cut)' : ''); }
		if ($v['folders'] !== '') { $p[] = 'folders '.$v['folders']; }
		if ($v['rules'] !== '') { $p[] = 'with naming rules'; }
		return implode(', ', $p);
	};
	$cache = array();
	$read = function ($mf) use ($db, &$cache) { if (!isset($cache[$mf])) { $cache[$mf] = mfc_movements($db, $mf); } return $cache[$mf]; };
	$list = array();
	foreach (mfc_copy_plan($db, $cust_id, $j_id, $it_sql, $targets) as $t => $j) {
		$changes = array(); $new = array(); $updated = 0; $dups = array();
		foreach ($j['depts'] as $d => $p) {
			$src = $read($p['source']);
			if (!$p['targets']) { $new[] = $name($d); }
			if (count($p['targets']) > 1) { $dups[] = $name($d).' ('.count($p['targets']).' records)'; }
			$updated += count($p['targets']);
			foreach ($p['targets'] ? $p['targets'] : array(0) as $n => $mf) {
				$old = $mf ? $read($mf) : array();
				foreach (array_unique(array_merge(array_keys($old), array_keys($src))) as $k) {
					$before = isset($old[$k]) ? $old[$k] : null; $after = isset($src[$k]) ? $src[$k] : null;
					if ($before === $after) { continue; }
					list($st, $to) = explode('|', $k);
					$changes[] = array(
						'stage' => isset($project_status_types[$st]) ? $project_status_types[$st] : $st,
						'move' => $name($d).' → '.$name($to).($n ? ' (duplicate record '.($n + 1).')' : ''),
						'before' => $text($before), 'after' => $text($after),
						'type' => !$before ? 'added' : (!$after ? 'removed' : 'changed'));
				}
			}
		}
		$list[] = array('id' => $t, 'code' => $j['code'], 'name' => $j['name'], 'records' => $updated, 'new' => $new, 'dups' => $dups, 'changes' => $changes);
	}
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode(array('journals' => $list), JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
}

if ($action === 'copy' && $cust_id && $j_id) {
	$uid = (int)(isset($_COOKIE['user_id']) ? $_COOKIE['user_id'] : 0);
	$plan = mfc_copy_plan($db, $cust_id, $j_id, $it_sql, $targets);
	$db->begin_transaction();
	$ok = true;
	foreach ($plan as $t => $j) {
		foreach ($j['depts'] as $p) {
			$ids = $p['targets'];
			if (!$ids) {
				$ok = $ok && $db->query("INSERT INTO inw_move_files (cust_id, j_id, dept_id, input_type, stage, accept_files, created_by, created_on, b_id) SELECT cust_id, ".$t.", dept_id, input_type, stage, accept_files, ".$uid.", NOW(), b_id FROM inw_move_files WHERE mf_id = ".$p['source']);
				$ids = array((int)$db->insert_id);
			}
			foreach ($ids as $mf) {
				$ok = $ok && $mf
					&& $db->query("DELETE FROM inw_move_files_dept_wise WHERE mf_id = ".$mf)
					&& $db->query("INSERT INTO inw_move_files_dept_wise (mf_id, stage, dept_id, move_files, optional_files, move_name_rules, move_folders, cut_move, cut_optional, created_by) SELECT ".$mf.", stage, dept_id, move_files, optional_files, move_name_rules, move_folders, cut_move, cut_optional, ".$uid." FROM inw_move_files_dept_wise WHERE mf_id = ".$p['source']);
			}
			if (!$ok) { break 2; }
		}
	}
	if ($ok) {
		$db->commit();
		$done = count($plan);
		$msg = 'Configuration copied to '.$done.' journal(s).';
		if ($done) {
			try { send_change_log_mail('Move Files', 0, 'Copied '.$input_type.' movements of journal '.$j_id.' (customer '.$cust_id.') to journal id(s): '.implode(', ', array_keys($plan)), $done); }
			catch (Exception $e) { error_log('move-files-central change-log mail failed: '.$e->getMessage()); }
		}
	} else { $err = 'Nothing was copied: '.$db->error; $db->rollback(); }
}

$customers = array(); $journals = array(); $jnames = array();
$r = $db->query("SELECT id, cust_name FROM adm_customer_master ORDER BY cust_name");
while ($r && ($x = $r->fetch_assoc())) { $customers[] = $x; }
if ($cust_id) {
	$r = $db->query("SELECT j_id, j_code, j_name FROM adm_journals WHERE j_cust_id = ".$cust_id." ORDER BY j_code");
	while ($r && ($x = $r->fetch_assoc())) { $journals[$x['j_id']] = $x['j_code']; $jnames[$x['j_id']] = trim(html_entity_decode((string)$x['j_name'], ENT_QUOTES, 'UTF-8')); }
}
$dept = array();
$r = $db->query("SELECT dept_code, dept_name FROM adm_dept_master");
while ($r && ($x = $r->fetch_assoc())) { $dept[$x['dept_code']] = $x['dept_name']; }
$rows = array();   // stage => source dept => destination rows
if ($cust_id && $j_id) {
	$r = $db->query("SELECT d.*, m.dept_id AS src_dept FROM inw_move_files_dept_wise d JOIN inw_move_files m ON m.mf_id = d.mf_id WHERE ".$where." ORDER BY m.dept_id, d.dept_id");
	while ($r && ($x = $r->fetch_assoc())) { $rows[$x['stage']][$x['src_dept']][] = $x; }
}
?>
<?php
/* configured movements per stage, and per source department, for the tab badges and the card headings */
$used = function ($x) { return trim((string)$x['move_files']) !== '' || trim((string)$x['optional_files']) !== '' || trim((string)$x['move_folders']) !== ''; };
$dname = function ($c) use ($dept) { return isset($dept[$c]) ? $dept[$c] : $c; };
?>
<!DOCTYPE html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <?php include('includes/title.php'); ?>
    <?php echo styles(); ?>
    <style>
      .mfc{max-width:1320px;margin:0 auto;padding:18px 20px 110px}
      .mfc .top{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px}
      .mfc h1{font-size:21px;font-weight:700;color:#14304a;margin:0}.mfc .sub{font-size:13px;color:#6b7785}
      .mfc .box{background:#fff;border:1px solid #e3e8ef;border-radius:12px;box-shadow:0 2px 10px rgba(20,48,74,.05);margin-bottom:14px}
      .mfc .filters{display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;padding:14px 16px}
      .mfc .filters label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#6b7785;margin-bottom:4px}
      .mfc .tabs{display:flex;flex-wrap:wrap;gap:6px;padding:6px;background:#f1f4f9;border-radius:14px;margin-bottom:14px}
      .mfc .tabs button{display:inline-flex;align-items:center;gap:7px;border:0;background:transparent;border-radius:10px;padding:8px 13px;font-size:13px;font-weight:600;color:#55657a}
      .mfc .tabs button:hover{background:#fff}.mfc .tabs button.on{background:linear-gradient(120deg,#e8742a,#f09a4f);color:#fff;box-shadow:0 5px 12px rgba(232,116,42,.3)}
      .mfc .badge-n{min-width:20px;padding:0 6px;border-radius:10px;background:#d9f2e3;color:#157a4a;font-size:11px;line-height:20px}
      .mfc .badge-n.zero{background:#e3e8ef;color:#8a97a6}.mfc .tabs .on .badge-n{background:rgba(255,255,255,.3);color:#fff}
      .mfc .card-h{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:10px 16px;border-bottom:1px solid #eef1f5}
      .mfc .from{font-size:14px;font-weight:700;color:#14304a}.mfc .from span{display:inline-block;margin-left:6px;padding:2px 10px;border-radius:8px;background:#fdeee2;color:#c9591a}
      .mfc .add{width:auto;min-width:220px;font-size:13px}
      .mfc .grid{display:grid;grid-template-columns:150px minmax(0,1.2fr) minmax(0,1fr) minmax(0,1fr) 90px 80px;gap:10px;align-items:center;padding:6px 16px}
      .mfc .gh{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#8a97a6;padding-top:9px}
      .mfc .mv{border-top:1px solid #f3f5f8}.mfc .mv:hover{background:#f7f9fc}.mfc .mv.empty:not(.shown){display:none}
      .mfc .mv.changed{background:#fff8e8;box-shadow:inset 3px 0 0 #e8a32a}
      .mfc .to{font-size:13px;font-weight:600;color:#1f2d3d}
      .mfc .mv input[type=text]{font-size:13px;height:34px}
      .mfc .cut{text-align:center}.mfc .cut input{width:17px;height:17px;cursor:pointer}
      .mfc .quiet{padding:10px 16px;font-size:13px;color:#6b7785}.mfc .quiet button{border:1px dashed #c5cfdb;background:#fff;border-radius:8px;padding:3px 10px;margin:3px 4px;font-size:12px;font-weight:600;color:#55657a}
      .mfc .pane .card-x.idle:not(.shown){display:none}
      .mfc .savebar{position:fixed;left:0;right:0;bottom:0;z-index:50;display:flex;justify-content:center;align-items:center;gap:16px;padding:12px;background:rgba(255,255,255,.97);border-top:1px solid #e3e8ef;box-shadow:0 -4px 16px rgba(20,48,74,.08)}
      .mfc .savebar[hidden]{display:none}
      .mfc .savebar b{font-size:13px;color:#55657a}.mfc .savebar .btn{min-width:150px}
      .mfc details summary{display:flex;gap:10px;align-items:flex-start;list-style:none;cursor:pointer;padding:12px 16px;font-weight:700;color:#14304a}
      .mfc summary::-webkit-details-marker{display:none}.mfc summary small{display:block;font-weight:400;font-size:12px;color:#6b7785}
      .mfc .chev{color:#e8742a;transition:transform .15s}.mfc details[open] .chev{transform:rotate(90deg)}
      .mfc .copy-body{border-top:1px solid #eef1f5;padding:12px 16px}
      .mfc .tools{display:flex;gap:14px;align-items:center;flex-wrap:wrap}.mfc .tools input{max-width:260px}
      .mfc .link{border:0;background:none;padding:0;font-size:13px;font-weight:600;color:#1b6ca8}.mfc .link:hover{text-decoration:underline}
      .mfc .targets{display:flex;flex-wrap:wrap;gap:8px;max-height:220px;overflow:auto;margin:12px 0;padding:2px}
      .mfc .chip{position:relative;margin:0;cursor:pointer}.mfc .chip input{position:absolute;opacity:0;width:1px;height:1px}
      .mfc .chip span{display:block;min-width:86px;text-align:center;padding:6px 14px;border:1px solid #d5dde7;border-radius:18px;background:#fff;font-size:13px;font-weight:600;color:#3d4c5e}
      .mfc .chip em{display:block;max-width:190px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-style:normal;font-weight:400;font-size:11px;opacity:.75}
      .mfc .chip:hover span{border-color:#e8742a}.mfc .chip input:checked+span{background:#e8742a;border-color:#e8742a;color:#fff}
      .mfc .chip input:focus-visible+span{outline:2px solid #1b6ca8;outline-offset:2px}
      .mfc .foot{display:flex;justify-content:space-between;align-items:center;gap:12px;border-top:1px solid #eef1f5;padding-top:12px;font-size:13px;color:#6b7785}
      .mfc .btn-primary,.mfc .btn-primary:hover{background:#e8742a;border-color:#e8742a;color:#fff}.mfc .btn-primary:disabled{background:#e3e8ef;border-color:#e3e8ef;color:#8a97a6;opacity:1}
      .mfc-pop{position:fixed;inset:0;z-index:2000;background:rgba(20,30,45,.55);display:flex;align-items:center;justify-content:center;padding:20px}
      .mfc-pop .dlg{background:#fff;border-radius:14px;width:980px;max-width:100%;max-height:90vh;display:flex;flex-direction:column;box-shadow:0 20px 60px rgba(0,0,0,.3)}
      .mfc-pop .hd,.mfc-pop .ft{padding:14px 20px;border-bottom:1px solid #eef1f5}.mfc-pop .hd h2{font-size:18px;font-weight:700;margin:0;color:#14304a}
      .mfc-pop .ft{border-bottom:0;border-top:1px solid #eef1f5;display:flex;justify-content:flex-end;gap:10px}
      .mfc-pop .bd{padding:14px 20px;overflow:auto;font-size:13px}
      .mfc-pop .note{background:#fff8e8;border:1px solid #f0d9a3;border-radius:10px;padding:10px 14px;margin-bottom:12px}.mfc-pop .note ul{margin:6px 0 0;padding-left:18px}
      .mfc-pop details{border:1px solid #e3e8ef;border-radius:10px;margin-bottom:8px}.mfc-pop summary{cursor:pointer;padding:9px 14px;font-weight:700;color:#14304a}
      .mfc-pop summary small{font-weight:400;color:#6b7785;margin-left:8px}.mfc-pop .in{padding:0 14px 10px;overflow-x:auto}
      .mfc-pop table{width:100%;border-collapse:collapse}.mfc-pop th,.mfc-pop td{padding:5px 8px;border-top:1px solid #eef1f5;text-align:left;vertical-align:top}
      .mfc-pop th{font-size:11px;text-transform:uppercase;color:#8a97a6}.mfc-pop tr.added td{background:#eef8f0}.mfc-pop tr.removed td{background:#fdecec}.mfc-pop tr.changed td{background:#fff8e8}
      .mfc-pop .warn{color:#a15c00;margin:6px 0}
      @media (max-width:900px){.mfc .filters{grid-template-columns:1fr}.mfc .gh{display:none}.mfc .grid{grid-template-columns:1fr 1fr}.mfc .to{grid-column:1/-1}}
    </style>
  </head>
  <body>
    <div class="wholeouter">
    <?php include("includes/top-header.php"); ?>
    <div class="mfc">
      <div class="top">
        <div><h1>File Movement &ndash; All Departments</h1><div class="sub">Which files go from one department to the next, for every stage of a journal.</div></div>
        <a class="btn btn-outline-secondary btn-sm" href="<?php echo mfc_h($_COOKIE['set_url']); ?>/managemovefiles">&larr; File Movement Config</a>
      </div>
      <?php if ($msg !== '') { ?><div class="alert alert-success"><?php echo mfc_h($msg); ?></div><?php } ?>
      <?php if ($err !== '') { ?><div class="alert alert-danger"><?php echo mfc_h($err); ?></div><?php } ?>

      <form method="get" class="box filters" id="mfc-filter">
        <div><label>Customer</label><select name="cust_id" class="form-select" onchange="this.form.j_id.value='';this.form.submit()">
          <option value="">Select customer</option>
          <?php foreach ($customers as $c) { ?><option value="<?php echo (int)$c['id']; ?>"<?php echo $c['id'] == $cust_id ? ' selected' : ''; ?>><?php echo mfc_h($c['cust_name']); ?></option><?php } ?>
        </select></div>
        <div><label>Journal</label><select name="j_id" class="form-select" onchange="this.form.submit()"<?php echo $cust_id ? '' : ' disabled'; ?>>
          <option value=""><?php echo $cust_id ? 'Select journal' : 'Choose a customer first'; ?></option>
          <?php foreach ($journals as $id => $code) { ?><option value="<?php echo (int)$id; ?>"<?php echo $id == $j_id ? ' selected' : ''; ?>><?php echo mfc_h($code); ?></option><?php } ?>
        </select></div>
        <div><label>Input type</label><select name="input_type" class="form-select" onchange="this.form.submit()">
          <?php foreach (mf_input_types($db) as $it) { ?><option value="<?php echo mfc_h($it); ?>"<?php echo strcasecmp($it, $input_type) == 0 ? ' selected' : ''; ?>><?php echo mfc_h($it); ?></option><?php } ?>
        </select></div>
      </form>

      <?php if (!$cust_id || !$j_id) { ?>
        <div class="box quiet">Choose a customer and a journal to see its file movements.</div>
      <?php } elseif (!$rows) { ?>
        <div class="box quiet">No file movement is configured for this journal and input type. <a href="<?php echo mfc_h($_COOKIE['set_url']); ?>/addmovefiles">Add File Movement</a></div>
      <?php } else { ?>
        <div class="tabs">
          <?php foreach ($project_status_types as $st => $label) { if (empty($rows[$st])) { continue; }
            $n = 0; foreach ($rows[$st] as $list) { $n += count(array_filter($list, $used)); } ?>
            <button type="button" data-st="<?php echo mfc_h($st); ?>"><?php echo mfc_h($label); ?> <span class="badge-n<?php echo $n ? '' : ' zero'; ?>"><?php echo $n; ?></span></button>
          <?php } ?>
        </div>

        <?php foreach ($project_status_types as $st => $label) { if (empty($rows[$st])) { continue; } ?>
          <div class="pane" data-st="<?php echo mfc_h($st); ?>" hidden>
          <?php $idle = array(); foreach ($rows[$st] as $src => $list) {
            $active = count(array_filter($list, $used)); if (!$active) { $idle[$src] = $dname($src); } ?>
            <div class="box card-x<?php echo $active ? '' : ' idle'; ?>" data-src="<?php echo (int)$src; ?>">
              <div class="card-h">
                <div class="from">From<span><?php echo mfc_h($dname($src)); ?></span></div>
                <select class="form-select form-select-sm add">
                  <option value="">+ Add a destination&hellip;</option>
                  <?php foreach ($list as $x) { if (!$used($x)) { ?><option value="<?php echo (int)$x['f_id']; ?>"><?php echo mfc_h($dname($x['dept_id'])); ?></option><?php } } ?>
                </select>
              </div>
              <div class="grid gh"><div>To department</div><div>Mandatory files</div><div>Optional files</div><div>Folders</div><div class="cut">Cut mandatory</div><div class="cut">Cut optional</div></div>
              <?php foreach ($list as $x) { ?>
                <div class="grid mv<?php echo $used($x) ? '' : ' empty'; ?>" data-id="<?php echo (int)$x['f_id']; ?>">
                  <div class="to">&rarr; <?php echo mfc_h($dname($x['dept_id'])); ?></div>
                  <div><input type="text" class="form-control" data-k="files" maxlength="125" placeholder="e.g. docx|pdf" value="<?php echo mfc_h($x['move_files']); ?>"></div>
                  <div><input type="text" class="form-control" data-k="optional" maxlength="125" placeholder="e.g. zip" value="<?php echo mfc_h($x['optional_files']); ?>"></div>
                  <div><input type="text" class="form-control" data-k="folders" maxlength="125" placeholder="folder name" value="<?php echo mfc_h($x['move_folders']); ?>"></div>
                  <div class="cut"><input type="checkbox" data-k="cut" title="Move the mandatory files and folders instead of copying"<?php echo $x['cut_move'] ? ' checked' : ''; ?>></div>
                  <div class="cut"><input type="checkbox" data-k="cutopt" title="Move the optional files instead of copying"<?php echo $x['cut_optional'] ? ' checked' : ''; ?>></div>
                </div>
              <?php } ?>
            </div>
          <?php } ?>
          <?php if ($idle) { ?>
            <div class="box quiet">Nothing is moved from these departments yet. Click one to set it up:
              <?php foreach ($idle as $src => $name) { ?><button type="button" class="open-src" data-src="<?php echo (int)$src; ?>">+ <?php echo mfc_h($name); ?></button><?php } ?>
            </div>
          <?php } ?>
          </div>
        <?php } ?>

        <?php $codes = array_count_values(array_map('strtoupper', $journals)); ?>
        <form method="post" id="mfc-copy" class="box">
          <input type="hidden" name="action" value="copy">
          <details>
            <summary><span class="chev">&#9656;</span><span>Copy this setup to other journals<small>Replaces their <?php echo mfc_h($input_type); ?> movements for the departments set up here. Save your changes first.</small></span></summary>
            <div class="copy-body">
              <div class="tools">
                <input type="search" id="mfc-find" class="form-control form-control-sm" placeholder="Search journals">
                <button type="button" class="link" id="mfc-every">Select all</button>
                <button type="button" class="link" id="mfc-none">Clear</button>
              </div>
              <div class="targets">
                <?php foreach ($journals as $id => $code) { if ($id == $j_id) { continue; } $name = isset($jnames[$id]) ? $jnames[$id] : ''; ?>
                  <label class="chip" title="<?php echo mfc_h($name); ?>"><input type="checkbox" name="targets[]" value="<?php echo (int)$id; ?>">
                    <span><?php echo mfc_h($code); ?><?php if ($codes[strtoupper($code)] > 1) { ?><em><?php echo mfc_h($name !== '' ? $name : '#'.$id); ?></em><?php } ?></span></label>
                <?php } ?>
              </div>
              <div class="foot"><span id="mfc-picked">No journal selected</span><button type="submit" id="mfc-copy-go" class="btn btn-primary btn-sm" disabled>Copy setup</button></div>
            </div>
          </details>
        </form>

        <form method="post" id="mfc-save" class="savebar" hidden>
          <input type="hidden" name="action" value="save"><input type="hidden" name="payload">
          <b id="mfc-count">No unsaved changes</b>
          <button type="button" id="mfc-undo" class="btn btn-outline-secondary" disabled>Discard</button>
          <button type="submit" id="mfc-go" class="btn btn-primary" disabled>Save changes</button>
        </form>
      <?php } ?>
    </div>
    <?php echo footer(); ?>
    <?php echo scripts(); ?>
<script>
(function ($) {
  var KEY = 'mfcStage', leaving = false;
  function show(st) {
    $('.mfc .tabs button').removeClass('on').filter('[data-st="' + st + '"]').addClass('on');
    $('.mfc .pane').prop('hidden', true).filter('[data-st="' + st + '"]').prop('hidden', false);
    try { sessionStorage.setItem(KEY, st); } catch (e) {}
  }
  $('.mfc .tabs button').on('click', function () { show($(this).data('st')); });
  if ($('.mfc .tabs button').length) {
    var last = null; try { last = sessionStorage.getItem(KEY); } catch (e) {}
    show($('.mfc .tabs button[data-st="' + last + '"]').length ? last : $('.mfc .tabs button').first().data('st'));
  }
  $('.mfc .add').on('change', function () {
    if (!this.value) { return; }
    $(this).closest('.card-x').find('.mv[data-id="' + this.value + '"]').addClass('shown').find('input[type=text]').first().focus();
    $(this).find('option:selected').remove(); this.value = '';
  });
  $('.mfc .open-src').on('click', function () {
    var $card = $(this).closest('.pane').find('.card-x[data-src="' + $(this).data('src') + '"]').addClass('shown');
    $(this).remove(); $card[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
  });
  function dirty(el) { return el.type === 'checkbox' ? el.checked !== el.defaultChecked : el.value !== el.defaultValue; }
  function changed() { return $('.mfc .mv').filter(function () { return $(this).find('[data-k]').toArray().some(dirty); }); }
  function refresh() {
    var $c = changed(), n = $c.length;
    $('.mfc .mv').removeClass('changed'); $c.addClass('changed');
    $('#mfc-count').text(n ? n + ' unsaved change' + (n === 1 ? '' : 's') : 'No unsaved changes');
    $('#mfc-go, #mfc-undo').prop('disabled', !n);
    $('#mfc-save').prop('hidden', !n);   /* the bar only appears while there is something to save */
  }
  $(document).on('input change', '.mfc [data-k]', refresh);
  refresh();   /* the browser may restore typed values when coming back to the page */
  $('#mfc-undo').on('click', function () {
    $('.mfc .mv [data-k]').each(function () { if (this.type === 'checkbox') { this.checked = this.defaultChecked; } else { this.value = this.defaultValue; } });
    refresh();
  });
  /* only the edited rows are posted: a journal has far more inputs than PHP's max_input_vars allows */
  $('#mfc-save').on('submit', function (e) {
    var out = {}, n = 0;
    changed().each(function () {
      var row = {}; $(this).find('[data-k]').each(function () { row[$(this).data('k')] = this.type === 'checkbox' ? (this.checked ? 1 : 0) : this.value; });
      out[$(this).data('id')] = row; n++;
    });
    if (!n) { e.preventDefault(); return; }
    leaving = true; this.payload.value = JSON.stringify(out);
  });
  window.addEventListener('beforeunload', function (e) { if (!leaving && changed().length) { e.preventDefault(); e.returnValue = ''; } });
  function picked() {
    var n = $('#mfc-copy [name="targets[]"]:checked').length;
    $('#mfc-picked').text(n ? n + ' journal' + (n === 1 ? '' : 's') + ' selected' : 'No journal selected');
    $('#mfc-copy-go').prop('disabled', !n);
  }
  $('#mfc-copy').on('change', '[name="targets[]"]', picked);
  $('#mfc-find').on('input', function () {
    var q = $.trim(this.value).toLowerCase();
    $('#mfc-copy .chip').each(function () { $(this).toggle(($(this).text() + ' ' + this.title).toLowerCase().indexOf(q) !== -1); });
  }).on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
  $('#mfc-every').on('click', function () { $('#mfc-copy .chip:visible input').prop('checked', true); picked(); });
  $('#mfc-none').on('click', function () { $('#mfc-copy [name="targets[]"]').prop('checked', false); picked(); });
  picked();
  /* copy: first show everything that will change, copy only on Confirm */
  function el(tag, cls, text) { var $e = $('<' + tag + '>'); if (cls) { $e.addClass(cls); } if (text !== undefined) { $e.text(text); } return $e; }
  function closePop() { $('.mfc-pop').remove(); $(document).off('keydown.mfcpop'); $('#mfc-copy-go').prop('disabled', false).text('Copy setup'); }
  function popup(res, form) {
    var total = 0, records = 0, fresh = 0;
    res.journals.forEach(function (j) { total += j.changes.length; records += j.records; fresh += j['new'].length; });
    var $pop = el('div', 'mfc-pop'), $dlg = el('div', 'dlg').attr({ role: 'dialog', 'aria-modal': 'true' }).appendTo($pop);
    el('div', 'hd').append(el('h2', '', 'Confirm copy to ' + res.journals.length + ' journal(s)')).appendTo($dlg);
    var $bd = el('div', 'bd').appendTo($dlg), $note = el('div', 'note').appendTo($bd), $ul = el('ul');
    $note.append(el('b', '', 'What will be affected')).append($ul);
    [total + ' movement change(s): green is added, yellow is changed, red is removed.',
     records + ' existing record(s) will be overwritten and ' + fresh + ' new record(s) created.',
     'Departments that are not set up in this journal are left as they are in the others.',
     'All stages are copied, for this input type only. This cannot be undone.'
    ].forEach(function (t) { el('li', '', t).appendTo($ul); });
    res.journals.forEach(function (j) {
      var $d = el('details').appendTo($bd), $s = el('summary', '', j.code + ' - ' + j.name + ' (#' + j.id + ')').appendTo($d);
      el('small', '', j.changes.length ? j.changes.length + ' change(s)' : 'no change in movements').appendTo($s);
      if (res.journals.length === 1) { $d.prop('open', true); }
      var $in = el('div', 'in').appendTo($d);
      if (j['new'].length) { el('div', 'warn', 'New records: ' + j['new'].join(', ')).appendTo($in); }
      if (j.dups.length) { el('div', 'warn', 'Duplicate records, all will be updated: ' + j.dups.join(', ')).appendTo($in); }
      if (!j.changes.length) { return; }
      var $t = el('table').appendTo($in), $h = el('tr').appendTo($t);
      ['Stage', 'From → To', 'Now', 'After copy'].forEach(function (h) { el('th', '', h).appendTo($h); });
      j.changes.forEach(function (c) {
        var $r = el('tr', c.type).appendTo($t);
        [c.stage, c.move, c.before || '-', c.after || 'removed'].forEach(function (v) { el('td', '', v).appendTo($r); });
      });
    });
    var $ft = el('div', 'ft').appendTo($dlg);
    el('button', 'btn btn-outline-secondary', 'Cancel').attr('type', 'button').on('click', closePop).appendTo($ft);
    var $ok = el('button', 'btn btn-primary', 'Confirm and copy').attr('type', 'button').appendTo($ft);
    $ok.on('click', function () { $ok.prop('disabled', true).text('Copying...'); leaving = true; form.submit(); });
    $pop.appendTo($('.mfc'));
    $(document).on('keydown.mfcpop', function (e) { if (e.key === 'Escape') { closePop(); } });
    $pop.find('.ft button').first().focus();
  }
  $('#mfc-copy').on('submit', function (e) {
    e.preventDefault();
    var form = this;
    if (!$(form).find('[name="targets[]"]:checked').length) { alert('Select at least one journal.'); return; }
    if (changed().length) { alert('Save or discard your changes first. The copy uses the saved setup.'); return; }
    var data = $(form).serializeArray().filter(function (f) { return f.name !== 'action'; });
    data.push({ name: 'action', value: 'preview' });
    $('#mfc-copy-go').prop('disabled', true).text('Checking...');
    $.ajax({ url: window.location.href, method: 'POST', data: data, dataType: 'json' })
      .done(function (res) { if (res.journals.length) { popup(res, form); } else { closePop(); alert('No valid journal selected.'); } })
      .fail(function () { closePop(); alert('Could not prepare the preview. Nothing was copied; reload the page and try again.'); });
  });
})(jQuery);
</script>
    </div>
  </body>
</html>
