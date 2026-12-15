<?php
/* "Optional files" of a file movement row (inw_move_files_dept_wise.optional_files): extensions such as "pdf|zip" that are moved when they
   exist in the source folder but are NOT required - a missing one never blocks Start Work or delivery. "Files" (move_files) stays the
   required list. Everything that copies files uses the union of both (mf_merge_files); only the "file missing" checks use move_files. */

function mf_optional_ensure($db)
{
	static $done = false;
	if ($done) { return; }
	$done = true;
	$r = $db->query("SHOW COLUMNS FROM `inw_move_files_dept_wise` LIKE 'optional_files'");
	if ($r && $r->num_rows == 0) {
		$db->query("ALTER TABLE `inw_move_files_dept_wise` ADD COLUMN `optional_files` VARCHAR(125) NOT NULL DEFAULT '' AFTER `move_files`");
	}
}

/* "pdf| |zip " -> "pdf|zip"; a box holding only spaces means nothing (it must never create a destination folder) */
function mf_clean_list($s)
{
	$out = array();
	foreach (explode('|', (string)$s) as $e) { $t = trim($e); if ($t !== '') { $out[] = $t; } }
	return implode('|', $out);
}

/* "tex|docx" + "pdf|tex" -> "tex|docx|pdf" (required first, no duplicates, as typed) */
function mf_merge_files($required, $optional)
{
	$out = array(); $seen = array();
	foreach (array((string)$required, (string)$optional) as $list) {
		foreach (explode('|', $list) as $e) {
			$t = trim($e);
			$k = strtolower(trim($t, " .\t\r\n"));
			if ($k === '' || isset($seen[$k])) { continue; }
			$seen[$k] = 1; $out[] = $t;
		}
	}
	return implode('|', $out);
}

/* the optional list as posted: cleaned up, an extension that is already required is dropped from it */
function mf_clean_optional($required, $optional)
{
	$req = array();
	foreach (explode('|', (string)$required) as $e) { $k = strtolower(trim($e, " .\t\r\n")); if ($k !== '') { $req[$k] = 1; } }
	$out = array();
	foreach (explode('|', (string)$optional) as $e) {
		$t = trim($e); $k = strtolower(trim($t, " .\t\r\n"));
		if ($k === '' || isset($req[$k]) || isset($out[$k])) { continue; }
		$out[$k] = $t;
	}
	return implode('|', $out);
}
