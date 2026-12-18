<?php include "includes/includes.php";
/* All departments' file movements of one customer + journal + input type on one screen (/centralmovefiles),
   and "copy this setup to other journals of the customer". A new source department can be added here too (action addsrc), so a journal can be set up completely on this screen. */
include_once __DIR__.'/includes/change_log_mail.php';
require_once __DIR__.'/includes/mf_cut.php'; mf_cut_ensure($db);
require_once __DIR__.'/includes/mf_input_type.php'; mf_input_ensure($db);
require_once __DIR__.'/includes/mf_optional.php'; mf_optional_ensure($db);
require_once __DIR__.'/includes/move_naming.php';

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
			/* naming rules per extension (mandatory and optional ones); an unusable pattern stops this row from being saved */
			$posted_rules = isset($c['rules']) ? json_decode((string)$c['rules'], true) : mfn_parse_rules($old['move_name_rules']);
			if (!is_array($posted_rules)) { $posted_rules = array(); }
			$bad = array();
			foreach ($posted_rules as $re => $pt) { $m = is_string($pt) ? mfn_validate_pattern($pt) : 'is not valid text'; if ($m !== '') { $bad[] = '.'.$re.' '.$m; } }
			if ($bad) { $err = 'Some naming rules were not saved (stage '.$old['stage'].', dept '.$old['dept_id'].'): '.implode('; ', $bad); continue; }
			$rj = mfn_rules_from_post($new['move_files'], $posted_rules, $new['optional_files']);
			$new['move_name_rules'] = $rj === null ? '' : $rj;
			$set = array();
			foreach ($new as $k => $v) {
				if ((string)$old[$k] === (string)$v) { continue; }
				$set[] = ($k === 'move_name_rules' && $v === '') ? "`move_name_rules` = NULL" : "`".$k."` = '".$db->real_escape_string($v)."'";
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

/* New source department: creates its record with an empty row for every stage and destination department (same shape as Add File Movement),
   then returns to this screen with that department opened. Nothing is moved until files / folders are entered and saved. */
if ($action === 'addsrc' && $cust_id && $j_id) {
	$src = (int)(isset($_POST['src_dept']) ? $_POST['src_dept'] : 0);
	$chk = $db->query("SELECT dept_code FROM adm_dept_master WHERE dept_code = ".$src);
	$dup = $db->query("SELECT mf_id FROM inw_move_files WHERE cust_id = ".$cust_id." AND j_id = ".$j_id." AND input_type = '".$it_sql."' AND dept_id = ".$src." LIMIT 1");
	if (!$src || !$chk || !$chk->num_rows) { $err = 'Choose the department to add.'; }
	elseif ($dup && $dup->num_rows) { $err = 'This department already has a file movement for this customer, journal and input type.'; }
	else {
		$uid = (int)(isset($_COOKIE['user_id']) ? $_COOKIE['user_id'] : 0);
		$dests = array();
		$r = $db->query("SELECT dept_code FROM adm_dept_master WHERE parent_id = 0 ORDER BY dept_name");
		while ($r && ($x = $r->fetch_assoc())) { $dests[] = (int)$x['dept_code']; }
		$db->begin_transaction();
		$ok = $db->query("INSERT INTO inw_move_files (cust_id, j_id, b_id, dept_id, input_type, created_by, created_on) VALUES (".$cust_id.", ".$j_id.", '', ".$src.", '".$it_sql."', ".$uid.", NOW())");
		$mf = (int)$db->insert_id;
		foreach (array_keys($project_status_types) as $st) {
			foreach ($dests as $d) {
				$ok = $ok && $db->query("INSERT INTO inw_move_files_dept_wise (mf_id, stage, dept_id, move_files, optional_files, move_folders, cut_move, cut_optional, created_by) VALUES (".$mf.", '".$db->real_escape_string($st)."', ".$d.", '', '', '', 0, 0, ".$uid.")");
			}
		}
		if ($ok && $mf) {
			$db->commit();
			try { send_change_log_mail('Move Files', $mf, "[Move Files added from the centralized screen]\r\n  Customer: ".$cust_id."\r\n  Journal: ".$j_id."\r\n  Department: ".$src."\r\n  Input type: ".$input_type, 1); }
			catch (Exception $e) { error_log('move-files-central change-log mail failed: '.$e->getMessage()); }
			header('Location: '.$_COOKIE['set_url'].'/centralmovefiles?'.http_build_query(array('cust_id' => $cust_id, 'j_id' => $j_id, 'input_type' => $input_type, 'new_src' => $src)));
			exit;
		}
		$db->rollback(); $err = 'The department could not be added: '.$db->error;
	}
}
if (isset($_GET['new_src']) && $msg === '') { $msg = 'Department added. Choose where its files go, enter the file types and save.'; }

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
		if ($v['rules'] !== '') { $p[] = 'naming rules '.mfn_describe($v['rules']); }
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
      .mfc .addsrc{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:10px 16px}.mfc .addsrc div{flex:1 1 280px;font-size:13px;color:#14304a}.mfc .addsrc small{display:block;font-size:12px;color:#6b7785}.mfc .addsrc select{width:260px}
      .mfc .mf-chips{display:flex;flex-wrap:wrap;align-items:center;gap:4px;margin-top:4px;font-size:11px;line-height:1.2}
      .mfc .mf-chips:empty{display:none}
      .mfc .mf-chip{display:inline-flex;gap:4px;align-items:center;max-width:100%;padding:2px 8px;border-radius:10px;background:#eaf0f9;color:#2c5f9e;cursor:pointer;border:0}
      .mfc .mf-chip b{font-weight:700}.mfc .mf-chip span{color:#14304a;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:130px}
      .mfc .mf-chip.none{background:#f3f4f6;color:#8a97ab}.mfc .mf-chip.none span{color:#8a97ab}
      .mfc .mf-edit{border:0;background:none;color:#2c5f9e;font-weight:600;padding:0 2px;cursor:pointer;text-decoration:underline}
      .mfr-ov{position:fixed;inset:0;background:rgba(20,35,60,.5);z-index:3000;display:flex;align-items:center;justify-content:center;padding:12px}
      .mfr-box{background:#fff;border-radius:16px;width:560px;max-width:100%;max-height:92vh;overflow:auto;box-shadow:0 20px 60px rgba(20,35,60,.35);font-size:13px;color:#223}
      .mfr-h{background:linear-gradient(90deg,#e8863a,#de7a2a);color:#fff;padding:14px 20px;border-radius:16px 16px 0 0;font-weight:700;font-size:15px}
      .mfr-h small{display:block;font-weight:400;opacity:.9;font-size:12px}
      .mfr-b{padding:16px 20px;text-align:left}
      .mfr-try{display:flex;gap:10px;flex-wrap:wrap;background:#f3f6fb;border-radius:10px;padding:10px 12px;margin-bottom:12px}
      .mfr-try label{flex:1 1 200px;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#5b6b7b;margin:0}
      .mfr-try input,.mfr-row input{width:100%;height:32px;font-size:13px;border:1px solid #cfd8e6;border-radius:8px;padding:2px 10px;margin-top:3px;background:#fff;color:#14304a;box-sizing:border-box}
      .mfr-row{display:grid;grid-template-columns:62px 1fr 26px;gap:8px;align-items:center;margin-bottom:8px}
      .mfr-row .mfr-ext{font-weight:700;color:#2c5f9e;background:#eaf0f9;border-radius:8px;padding:5px 0;text-align:center}
      .mfr-row input{margin:0}.mfr-row input.mfr-bad{border-color:#c0392b;background:#fdf1ef}
      .mfr-res{font-size:16px;text-align:center}.mfr-ok{color:#2e8b57}.mfr-no{color:#c0392b}.mfr-na{color:#b4bfcc}
      .mfr-help{margin:6px 0 0;color:#667;font-size:12px;line-height:1.6}.mfr-help code{background:#f3f6fb;padding:0 4px;border-radius:4px}
      .mfr-multi{margin:10px 0 0;padding:9px 12px;border-radius:10px;background:#fff7e8;border:1px solid #f2dcae;color:#4a3a14;font-size:12px;line-height:1.6}.mfr-multi code{background:#fff;padding:0 4px;border-radius:4px}
      .mfr-f{padding:12px 20px;border-top:1px solid #eef1f6;display:flex;justify-content:flex-end;gap:8px}
      .mfr-f button{border-radius:10px;padding:8px 22px;font-weight:700;border:1px solid #cfd8e6;background:#fff;color:#1d3557}.mfr-f button.mfr-apply{background:#1d3557;border-color:#1d3557;color:#fff}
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

      <?php if ($cust_id && $j_id) {
        $have = array();
        $r = $db->query("SELECT dept_id FROM inw_move_files WHERE cust_id = ".$cust_id." AND j_id = ".$j_id." AND input_type = '".$it_sql."'");
        while ($r && ($x = $r->fetch_assoc())) { $have[(int)$x['dept_id']] = 1; }
        $free = array(); foreach ($dept as $code => $nm) { if (!isset($have[(int)$code])) { $free[$code] = $nm; } }
        asort($free); ?>
        <form method="post" class="box addsrc">
          <input type="hidden" name="action" value="addsrc">
          <div><b>Set up a new source department</b><small>Files move <em>from</em> this department to the others. It is added to this journal and input type; you then fill in the destinations below.</small></div>
          <select name="src_dept" class="form-select form-select-sm" required<?php echo $free ? '' : ' disabled'; ?>>
            <option value=""><?php echo $free ? 'Select department' : 'All departments are already set up'; ?></option>
            <?php foreach ($free as $code => $nm) { ?><option value="<?php echo (int)$code; ?>"><?php echo mfc_h($nm); ?></option><?php } ?>
          </select>
          <button type="submit" class="btn btn-primary btn-sm"<?php echo $free ? '' : ' disabled'; ?>>+ Add department</button>
        </form>
      <?php } ?>
      <?php if (!$cust_id || !$j_id) { ?>
        <div class="box quiet">Choose a customer and a journal to see its file movements.</div>
      <?php } elseif (!$rows) { ?>
        <div class="box quiet">No file movement is configured for this journal and input type yet. Use <b>Add department</b> above to start.</div>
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
                  <div><input type="text" class="form-control" data-k="files" maxlength="125" placeholder="e.g. docx|pdf" value="<?php echo mfc_h($x['move_files']); ?>"><div class="mf-chips" data-c="files"></div></div>
                  <div><input type="text" class="form-control" data-k="optional" maxlength="125" placeholder="e.g. zip" value="<?php echo mfc_h($x['optional_files']); ?>"><div class="mf-chips" data-c="optional"></div><input type="hidden" data-k="rules" value="<?php echo mfc_h($x['move_name_rules']); ?>"></div>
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
  /* ---- file naming rules per extension (mandatory and optional), kept in the hidden data-k="rules" input of each row ---- */
  function exts(v) { var seen = {}, out = []; $.each(String(v || '').split('|'), function (i, e) { e = $.trim(e).replace(/^\.+/, '').toLowerCase(); if (e && /^[a-z0-9_\-]+$/.test(e) && !seen[e]) { seen[e] = 1; out.push(e); } }); return out; }
  function rxEsc(s) { return String(s).replace(/[.*+?^${}()|[\]\\\/\-]/g, '\\$&'); }
  function toRegex1(pat, pid) {
    try {
      if (pat.length > 2 && pat.charAt(0) === '~' && pat.slice(-1) === '~') { return new RegExp(pat.slice(1, -1).split('{pubid}').join(rxEsc(pid)), 'i'); }
      var re = '';
      $.each(pat.split(/(\{pubid\}|\[[^\]]*\]|\*|\?)/), function (i, p) {
        if (p === '') { return; }
        if (p === '{pubid}') { re += rxEsc(pid); } else if (p === '*') { re += '.*'; } else if (p === '?') { re += '.'; }
        else if (p.charAt(0) === '[' && p.slice(-1) === ']' && p.length > 2) { re += '[' + rxEsc(p.slice(1, -1)) + ']'; } else { re += rxEsc(p); }
      });
      return new RegExp('^' + re + '$', 'i');
    } catch (e) { return null; }
  }
  function toRegex(pat, pid) {
    pat = $.trim(pat); if (!pat) { return null; }
    var alts = (pat.length > 2 && pat.charAt(0) === '~' && pat.slice(-1) === '~') ? [pat] : $.grep($.map(pat.split(','), $.trim), function (a) { return a !== ''; });
    var res = [], ok = alts.length > 0;
    $.each(alts, function (i, a) { var r = toRegex1(a, pid); if (!r) { ok = false; } else { res.push(r); } });
    return ok ? { test: function (s) { for (var i = 0; i < res.length; i++) { if (res[i].test(s)) { return true; } } return false; } } : null;
  }
  function rulesOf($mv) { var o = {}; try { o = JSON.parse($mv.find('[data-k="rules"]').val() || '{}') || {}; } catch (e) {} return o; }
  function reqOpt($mv) { var f = exts($mv.find('[data-k="files"]').val()), o = $.grep(exts($mv.find('[data-k="optional"]').val()), function (e) { return $.inArray(e, f) === -1; }); return { f: f, o: o }; }
  function chipBtn(e, r) {
    var has = $.trim(r[e] || '') !== '', $b = $('<button type="button" class="mf-chip"><b></b><span></span></button>').toggleClass('none', !has).attr('title', has ? 'File name rule for .' + e : 'No file name rule: every .' + e + ' file moves');
    $b.find('b').text('.' + e); $b.find('span').text(has ? r[e] : 'any file'); return $b;
  }
  function chips($mv) {
    var r = rulesOf($mv), x = reqOpt($mv);
    $.each({ files: x.f, optional: x.o }, function (k, list) {
      var $c = $mv.find('.mf-chips[data-c="' + k + '"]').empty();
      $.each(list, function (i, e) { $c.append(chipBtn(e, r)); });
      if (list.length) { $c.append('<button type="button" class="mf-edit">Naming rules</button>'); }
    });
  }
  function storeRules($mv, r) {
    var cur = rulesOf($mv), same = JSON.stringify(cur) === JSON.stringify(r);
    if (!same) { $mv.find('[data-k="rules"]').val($.isEmptyObject(r) ? '' : JSON.stringify(r)).trigger('change'); }
    chips($mv);
  }
  function syncRules($mv) {   /* an extension that is no longer in either box loses its rule */
    var cur = rulesOf($mv), x = reqOpt($mv), keep = {};
    $.each(x.f.concat(x.o), function (i, e) { if (cur[e]) { keep[e] = cur[e]; } });
    storeRules($mv, keep);
  }
  function openRules($mv) {
    var x = reqOpt($mv), list = x.f.concat(x.o); if (!list.length) { return; }
    var rules = rulesOf($mv), stage = $.trim($('.mfc .tabs button.on').clone().children().remove().end().text());
    var $ov = $('<div class="mfr-ov"><div class="mfr-box"><div class="mfr-h">File naming rules<small></small></div><div class="mfr-b"></div><div class="mfr-f"><button type="button" class="mfr-cancel">Cancel</button><button type="button" class="mfr-apply">Apply</button></div></div></div>');
    $ov.find('small').text($mv.closest('.card-x').find('.from').text().replace(/\s+/g, ' ') + ' ' + $.trim($mv.find('.to').text()) + ' · ' + stage + ' · only matching files move to this department');
    var $b = $ov.find('.mfr-b');
    $b.append('<div class="mfr-try"><label>Sample pub id<input type="text" class="mfr-pid" value="ABC-123_x" autocomplete="off"></label><label>Try a file name<input type="text" class="mfr-file" placeholder="e.g. ABC-123_x_final.docx" autocomplete="off"></label></div>');
    $.each(list, function (i, e) {
      var opt = $.inArray(e, x.o) !== -1, $r = $('<div class="mfr-row"><span class="mfr-ext"></span><input type="text" maxlength="200" class="mfr-pat" autocomplete="off"><span class="mfr-res"></span></div>');
      $r.find('.mfr-ext').text('.' + e).attr('title', opt ? 'Optional file type' : '');
      $r.find('.mfr-pat').data('ext', e).val(rules[e] || '').attr('placeholder', (opt ? 'optional file - ' : '') + 'empty = every file of this type moves'); $b.append($r);
    });
    $b.append('<div class="mfr-multi"><b>Need more than one file name for the same type?</b> Write them in the same box, separated by a comma. A file moves if its name matches <u>any one</u> of them.<br>e.g. <code>{pubid}_2, {pubid}_note</code><br>Use a comma only here. Use <code>|</code> only in the file boxes, to separate file types.</div>');
    $b.append('<div class="mfr-help"><b>Fixed names</b> work as they are: <code>cover</code> or <code>main.tex</code> moves only that file.<br><code>{pubid}</code> the article pub id &nbsp; <code>*</code> anything &nbsp; <code>?</code> one character &nbsp; <code>[-_]</code> one of these<br>Full regex between tildes: <code>~^{pubid}(_rev\\d+)?$~</code></div>');
    function check() {
      var pid = $.trim($ov.find('.mfr-pid').val()), file = $.trim($ov.find('.mfr-file').val()), m = /^(.*)\.([^.]+)$/.exec(file);
      $ov.find('.mfr-row').each(function () {
        var $in = $(this).find('.mfr-pat'), e = $in.data('ext'), pat = $.trim($in.val()), $res = $(this).find('.mfr-res'), re = pat ? toRegex(pat, pid) : null;
        $in.toggleClass('mfr-bad', !!pat && !re);
        if (!file || !m || m[2].toLowerCase() !== e) { $res.attr('class', 'mfr-res mfr-na').text('·').attr('title', ''); return; }
        var ok = !pat || (re && (re.test(m[1]) || re.test(file)));
        $res.attr('class', 'mfr-res ' + (ok ? 'mfr-ok' : 'mfr-no')).text(ok ? '✓' : '✗').attr('title', ok ? 'this file would move' : 'does not match: this file would NOT move');
      });
    }
    $ov.on('input', 'input', check);
    function close() { $(document).off('keydown.mfr'); $ov.remove(); }
    $ov.on('click', '.mfr-cancel', close).on('click', function (ev) { if (ev.target === this) { close(); } });
    $(document).on('keydown.mfr', function (ev) { if (ev.key === 'Escape') { close(); } });
    $ov.on('click', '.mfr-apply', function () {
      var out = {}, bad = false;
      $ov.find('.mfr-pat').each(function () { var p = $.trim(this.value); if (!p) { return; } if (!toRegex(p, 'X-1')) { bad = true; $(this).addClass('mfr-bad'); return; } out[$(this).data('ext')] = p; });
      if (bad) { return; }
      storeRules($mv, out); close();
    });
    $('body').append($ov); check(); $ov.find('.mfr-pat').first().focus();
  }
  $(document).on('input change', '.mfc .mv [data-k="files"], .mfc .mv [data-k="optional"]', function () { syncRules($(this).closest('.mv')); });
  $(document).on('click', '.mfc .mf-chip, .mfc .mf-edit', function () { openRules($(this).closest('.mv')); });
  $('.mfc .mv').each(function () { chips($(this)); });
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
    $('.mfc .mv').each(function () { chips($(this)); });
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
  var ns = <?php echo (int)(isset($_GET['new_src']) ? $_GET['new_src'] : 0); ?>;   /* just added from this screen: open its card */
  if (ns) { $('.mfc .pane:not([hidden]) .open-src[data-src="' + ns + '"]').first().click(); }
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
