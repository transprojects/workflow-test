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
				'move_files' => substr(trim((string)$c['files']), 0, 125),
				'move_folders' => substr(trim((string)$c['folders']), 0, 125),
				'cut_move' => empty($c['cut']) ? 0 : 1,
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

if ($action === 'copy' && $cust_id && $j_id) {
	$targets = array_filter(array_map('intval', isset($_POST['targets']) ? (array)$_POST['targets'] : array()));
	$sources = array();
	$r = $db->query("SELECT m.* FROM inw_move_files m WHERE ".$where);
	while ($r && ($x = $r->fetch_assoc())) { $sources[] = $x; }
	$uid = (int)(isset($_COOKIE['user_id']) ? $_COOKIE['user_id'] : 0);
	$done = 0;
	$db->begin_transaction();
	$ok = true;
	foreach ($targets as $t) {
		$r = $db->query("SELECT j_id FROM adm_journals WHERE j_id = ".$t." AND j_cust_id = ".$cust_id);
		if ($t === $j_id || !$r || !$r->num_rows) { continue; }
		foreach ($sources as $s) {
			$r = $db->query("SELECT mf_id FROM inw_move_files WHERE cust_id = ".$cust_id." AND j_id = ".$t." AND dept_id = ".(int)$s['dept_id']." AND input_type = '".$it_sql."' LIMIT 1");
			$x = $r ? $r->fetch_assoc() : null;
			if ($x) { $mf = (int)$x['mf_id']; }
			else {
				$ok = $ok && $db->query("INSERT INTO inw_move_files (cust_id, j_id, dept_id, input_type, stage, accept_files, created_by, created_on, b_id) SELECT cust_id, ".$t.", dept_id, input_type, stage, accept_files, ".$uid.", NOW(), b_id FROM inw_move_files WHERE mf_id = ".(int)$s['mf_id']);
				$mf = (int)$db->insert_id;
			}
			$ok = $ok && $mf
				&& $db->query("DELETE FROM inw_move_files_dept_wise WHERE mf_id = ".$mf)
				&& $db->query("INSERT INTO inw_move_files_dept_wise (mf_id, stage, dept_id, move_files, optional_files, move_name_rules, move_folders, cut_move, created_by) SELECT ".$mf.", stage, dept_id, move_files, optional_files, move_name_rules, move_folders, cut_move, ".$uid." FROM inw_move_files_dept_wise WHERE mf_id = ".(int)$s['mf_id']);
			if (!$ok) { break 2; }
		}
		$done++;
	}
	if ($ok) {
		$db->commit();
		$msg = 'Configuration copied to '.$done.' journal(s).';
		if ($done) {
			try { send_change_log_mail('Move Files', 0, 'Copied '.$input_type.' movements of journal '.$j_id.' (customer '.$cust_id.') to journal id(s): '.implode(', ', $targets), $done); }
			catch (Exception $e) { error_log('move-files-central change-log mail failed: '.$e->getMessage()); }
		}
	} else { $err = 'Nothing was copied: '.$db->error; $db->rollback(); }
}

$customers = array(); $journals = array();
$r = $db->query("SELECT id, cust_name FROM adm_customer_master ORDER BY cust_name");
while ($r && ($x = $r->fetch_assoc())) { $customers[] = $x; }
if ($cust_id) {
	$r = $db->query("SELECT j_id, j_code FROM adm_journals WHERE j_cust_id = ".$cust_id." ORDER BY j_code");
	while ($r && ($x = $r->fetch_assoc())) { $journals[$x['j_id']] = $x['j_code']; }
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
<!DOCTYPE html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <?php include('includes/title.php'); ?>
    <?php echo styles(); ?>
    <style>
      .mfc{padding:18px 24px 60px}.mfc h1{font-size:20px;color:#14304a;margin:0 0 14px}
      .mfc .card-x{background:#fff;border:1px solid #e3e8ef;border-radius:12px;padding:14px 16px;margin-bottom:14px}
      .mfc .tabs{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px}
      .mfc .tabs button{border:1px solid #dfe5ec;background:#fff;border-radius:8px;padding:7px 14px;font-weight:600;font-size:13px;color:#55657a}
      .mfc .tabs button.on{background:#e8742a;border-color:#e8742a;color:#fff}
      .mfc table{width:100%;font-size:13px}.mfc th{font-size:11px;text-transform:uppercase;color:#6b7785;padding:6px 8px;text-align:left}
      .mfc td{padding:4px 8px;border-top:1px solid #eef1f5}.mfc td input[type=text]{width:100%}
      .mfc tr.empty{display:none}.mfc.all tr.empty{display:table-row}
      .mfc .targets{display:flex;flex-wrap:wrap;gap:6px 18px;max-height:180px;overflow:auto}
    </style>
  </head>
  <body>
    <div class="wholeouter">
    <?php include("includes/top-header.php"); ?>
    <div class="mfc">
      <h1>File Movement - All Departments</h1>
      <?php if ($msg !== '') { ?><div class="alert alert-success"><?php echo mfc_h($msg); ?></div><?php } ?>
      <?php if ($err !== '') { ?><div class="alert alert-danger"><?php echo mfc_h($err); ?></div><?php } ?>

      <form method="get" class="card-x row g-3" id="mfc-filter">
        <div class="col-md-4"><label>Customer</label><select name="cust_id" class="form-select" onchange="this.form.j_id.value='';this.form.submit()">
          <option value="">Select customer</option>
          <?php foreach ($customers as $c) { ?><option value="<?php echo (int)$c['id']; ?>"<?php echo $c['id'] == $cust_id ? ' selected' : ''; ?>><?php echo mfc_h($c['cust_name']); ?></option><?php } ?>
        </select></div>
        <div class="col-md-4"><label>Journal</label><select name="j_id" class="form-select" onchange="this.form.submit()">
          <option value="">Select journal</option>
          <?php foreach ($journals as $id => $code) { ?><option value="<?php echo (int)$id; ?>"<?php echo $id == $j_id ? ' selected' : ''; ?>><?php echo mfc_h($code); ?></option><?php } ?>
        </select></div>
        <div class="col-md-4"><label>Input type</label><select name="input_type" class="form-select" onchange="this.form.submit()">
          <?php foreach (mf_input_types($db) as $it) { ?><option value="<?php echo mfc_h($it); ?>"<?php echo strcasecmp($it, $input_type) == 0 ? ' selected' : ''; ?>><?php echo mfc_h($it); ?></option><?php } ?>
        </select></div>
      </form>

      <?php if ($cust_id && $j_id && !$rows) { ?>
        <div class="card-x">No file movement is configured for this journal and input type. <a href="<?php echo mfc_h($_COOKIE['set_url']); ?>/addmovefiles">Add File Movement</a></div>
      <?php } elseif ($rows) { ?>
        <div class="tabs">
          <?php foreach ($project_status_types as $st => $label) { if (empty($rows[$st])) { continue; } ?><button type="button" data-st="<?php echo mfc_h($st); ?>"><?php echo mfc_h($label); ?></button><?php } ?>
        </div>
        <label class="mb-2"><input type="checkbox" id="mfc-all"> Show destinations that move nothing</label>
        <?php foreach ($project_status_types as $st => $label) { if (empty($rows[$st])) { continue; } ?>
          <div class="pane" data-st="<?php echo mfc_h($st); ?>" hidden>
          <?php foreach ($rows[$st] as $src => $list) { ?>
            <div class="card-x">
              <b>From <?php echo mfc_h(isset($dept[$src]) ? $dept[$src] : $src); ?></b>
              <table>
                <tr><th style="width:170px">To</th><th>Files (tex|pdf)</th><th>Optional</th><th>Folders</th><th style="width:90px">Cut</th></tr>
                <?php foreach ($list as $x) { $empty = $x['move_files'].$x['optional_files'].$x['move_folders'] === ''; ?>
                <tr class="mv<?php echo $empty ? ' empty' : ''; ?>" data-id="<?php echo (int)$x['f_id']; ?>">
                  <td><?php echo mfc_h(isset($dept[$x['dept_id']]) ? $dept[$x['dept_id']] : $x['dept_id']); ?></td>
                  <td><input type="text" class="form-control form-control-sm" data-k="files" maxlength="125" value="<?php echo mfc_h($x['move_files']); ?>"></td>
                  <td><input type="text" class="form-control form-control-sm" data-k="optional" maxlength="125" value="<?php echo mfc_h($x['optional_files']); ?>"></td>
                  <td><input type="text" class="form-control form-control-sm" data-k="folders" maxlength="125" value="<?php echo mfc_h($x['move_folders']); ?>"></td>
                  <td><input type="checkbox" data-k="cut"<?php echo $x['cut_move'] ? ' checked' : ''; ?>></td>
                </tr>
                <?php } ?>
              </table>
            </div>
          <?php } ?>
          </div>
        <?php } ?>

        <form method="post" id="mfc-save">
          <input type="hidden" name="action" value="save"><input type="hidden" name="payload">
          <button type="submit" class="btn btn-primary">Save changes</button>
        </form>

        <form method="post" id="mfc-copy" class="card-x mt-4">
          <input type="hidden" name="action" value="copy">
          <b>Copy this journal's configuration (<?php echo mfc_h($input_type); ?>) to other journals</b>
          <p class="text-muted mb-2">The selected journals' movements for the departments shown above are replaced. Save your changes first.</p>
          <label><input type="checkbox" id="mfc-every"> <b>All journals</b></label>
          <div class="targets my-2">
            <?php foreach ($journals as $id => $code) { if ($id == $j_id) { continue; } ?><label><input type="checkbox" name="targets[]" value="<?php echo (int)$id; ?>"> <?php echo mfc_h($code); ?></label><?php } ?>
          </div>
          <button type="submit" class="btn btn-warning">Copy configuration</button>
        </form>
      <?php } ?>
    </div>
    <?php echo footer(); ?>
    <?php echo scripts(); ?>
<script>
(function ($) {
  function show(st) { $('.mfc .tabs button').removeClass('on').filter('[data-st="' + st + '"]').addClass('on'); $('.mfc .pane').prop('hidden', true).filter('[data-st="' + st + '"]').prop('hidden', false); }
  $('.mfc .tabs button').on('click', function () { show($(this).data('st')); });
  if ($('.mfc .tabs button').length) { show($('.mfc .tabs button').first().data('st')); }
  $('#mfc-all').on('change', function () { $('.mfc').toggleClass('all', this.checked); });
  $('#mfc-every').on('change', function () { $('#mfc-copy [name="targets[]"]').prop('checked', this.checked); });
  function dirty(el) { return el.type === 'checkbox' ? el.checked !== el.defaultChecked : el.value !== el.defaultValue; }
  /* only the edited rows are posted: a journal has far more inputs than PHP's max_input_vars allows */
  $('#mfc-save').on('submit', function (e) {
    var out = {}, n = 0;
    $('.mfc tr.mv').each(function () {
      var $in = $(this).find('[data-k]');
      if (!$in.toArray().some(dirty)) { return; }
      var row = {}; $in.each(function () { row[$(this).data('k')] = this.type === 'checkbox' ? (this.checked ? 1 : 0) : this.value; });
      out[$(this).data('id')] = row; n++;
    });
    if (!n) { e.preventDefault(); alert('Nothing was changed.'); return; }
    this.payload.value = JSON.stringify(out);
  });
  $('#mfc-copy').on('submit', function (e) {
    var n = $(this).find('[name="targets[]"]:checked').length;
    if (!n) { e.preventDefault(); alert('Select at least one journal.'); return; }
    if (!confirm('Replace the file movement configuration of ' + n + ' journal(s)? This cannot be undone.')) { e.preventDefault(); }
  });
})(jQuery);
</script>
    </div>
  </body>
</html>
