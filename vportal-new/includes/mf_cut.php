<?php
/* "Cut" option of the Move Files configuration (inw_move_files_dept_wise.cut_move for the mandatory files and folders, cut_optional for the optional files): when ticked for a movement (e.g. CE -> PAG), the files and
   folders that movement transfers are MOVED - each source file is deleted once its copy in the destination is verified - instead of leaving a copy. */

function mf_cut_ensure($db)
{
	static $done = false;
	if ($done) { return; }
	$done = true;
	$t = '`inw_move_files_dept_wise`';
	$has = function ($col) use ($db, $t) { $r = $db->query("SHOW COLUMNS FROM $t LIKE '$col'"); return !$r || $r->num_rows > 0; };
	if (!$has('cut_move')) {
		$renamed = false;
		foreach (array('cut_files', 'cut_zip') as $old) {   // earlier test versions of this option
			$o = $db->query("SHOW COLUMNS FROM $t LIKE '$old'");
			if ($o && $o->num_rows > 0) {
				$db->query("ALTER TABLE $t CHANGE `$old` `cut_move` TINYINT(1) NOT NULL DEFAULT 0");
				$db->query("UPDATE $t SET `cut_move` = IF(`cut_move` IN (0), 0, 1)");
				$renamed = true;
				break;
			}
		}
		if (!$renamed) { $db->query("ALTER TABLE $t ADD COLUMN `cut_move` TINYINT(1) NOT NULL DEFAULT 0"); }
	}
	/* separate switch for the optional files; rows that were already cut keep cutting both lists */
	if (!$has('cut_optional')) {
		if ($db->query("ALTER TABLE $t ADD COLUMN `cut_optional` TINYINT(1) NOT NULL DEFAULT 0")) { $db->query("UPDATE $t SET `cut_optional` = `cut_move`"); }
	}
}

/* Start Work switches this on for the movement row it is processing, and off again (mf_cut_set(false)) when the row is done */
function mf_cut_set($row = null)
{
	static $v = array('req' => false, 'opt' => false, 'opt_ext' => array());
	if ($row === null) { return $v; }
	$v = array('req' => false, 'opt' => false, 'opt_ext' => array());
	if (is_array($row)) {
		$v['req'] = !empty($row['cut_move']);
		$v['opt'] = !empty($row['cut_optional']);
		$list = function ($s) { $o = array(); foreach (explode('|', (string)$s) as $e) { $k = strtolower(trim($e, " .\t\r\n")); if ($k !== '') { $o[$k] = true; } } return $o; };
		/* extensions that are only optional: one that is also mandatory follows the mandatory switch */
		$v['opt_ext'] = array_diff_key($list(isset($row['optional_files']) ? $row['optional_files'] : ''), $list(isset($row['move_files']) ? $row['move_files'] : ''));
	}
	return $v;
}

/* called after a file was copied: when cutting, delete the source once the destination copy is the same size */
function mf_cut_source($sfn, $dfn, $in_folder = false)
{
	$cut = mf_cut_set();
	/* files of a transferred folder follow the mandatory switch, whatever their type */
	$optional = !$in_folder && isset($cut['opt_ext'][strtolower(pathinfo($sfn, PATHINFO_EXTENSION))]);
	if (!($optional ? $cut['opt'] : $cut['req'])) { return; }
	clearstatcache(true, $sfn); clearstatcache(true, $dfn);
	if (!is_file($sfn) || !is_file($dfn)) { return; }
	$rs = @realpath($sfn); $rd = @realpath($dfn);
	if ($rs !== false && $rd !== false && strcasecmp(str_replace(chr(92), '/', $rs), str_replace(chr(92), '/', $rd)) === 0) { return; }
	$name = basename($sfn);
	if (filesize($sfn) !== filesize($dfn)) { fml_add('FILE', 'FAILED', $name, $sfn, $dfn, 'Cut: the copy in the destination is not the same size, so the source file was kept.', @filesize($sfn)); return; }
	if (@unlink($sfn)) { fml_add('FILE', 'MOVED', $name, $sfn, $dfn, 'Cut: removed from the source folder.', @filesize($dfn)); }
	else { fml_add('FILE', 'FAILED', $name, $sfn, $dfn, 'Copied, but the source file could not be deleted (it may be open in another program).', @filesize($dfn)); }
}
