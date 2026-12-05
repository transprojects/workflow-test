<?php
/* "Input type" of a file movement (inw_move_files.input_type): the same customer + journal + department can have a different movement per
   input type of the article (Word / docx, Latex / tex, XML, PDF ...). The value comes from the Input Type master (inw_type.type_name)
   that the article carries in inw_inward_dtl.inw_type. Every movement that existed before this column is 'Word'. */

function mf_input_ensure($db)
{
	static $done = false;
	if ($done) { return; }
	$done = true;
	$r = $db->query("SHOW COLUMNS FROM `inw_move_files` LIKE 'input_type'");
	if ($r && $r->num_rows == 0) {
		$db->query("ALTER TABLE `inw_move_files` ADD COLUMN `input_type` VARCHAR(50) NOT NULL DEFAULT 'Word' AFTER `dept_id`");
		$db->query("UPDATE `inw_move_files` SET `input_type` = 'Word' WHERE `input_type` = '' OR `input_type` IS NULL");
	}
}

/* the input types the movement can be set for: the Input Type master, Word always present and first */
function mf_input_types($db)
{
	$out = array('Word' => 'Word');
	$r = @$db->query("SELECT type_name FROM inw_type ORDER BY type_name ASC");
	while ($r && ($x = $r->fetch_assoc())) {
		$n = trim((string)$x['type_name']);
		if ($n !== '' && !isset($out[$n])) { $out[$n] = $n; }
	}
	return $out;
}

/* the input type of an article (inw_inward_dtl.id); $inw_id 0 = the article id posted / requested by the page */
function mf_article_input_type($db, $inw_id = 0)
{
	$inw_id = (int)$inw_id;
	if ($inw_id <= 0) { $inw_id = (int)(isset($_REQUEST['id']) ? $_REQUEST['id'] : 0); }
	if ($inw_id <= 0) { return ''; }
	$r = $db->query("SELECT inw_type FROM inw_inward_dtl WHERE id = " . $inw_id);
	$x = $r ? $r->fetch_assoc() : null;
	return $x ? trim((string)$x['inw_type']) : '';
}

/* Which input type's movement applies to this article: its own type when that movement is configured for the customer + journal,
   else the Word one (every older movement), else whatever is configured. Nothing configured -> the article's own type. */
function mf_input_resolve($db, $cust_id, $j_id, $inw_id = 0, $inw_type = null)
{
	mf_input_ensure($db);
	$want = $inw_type !== null ? trim((string)$inw_type) : mf_article_input_type($db, $inw_id);
	$have = array();
	$r = $db->query("SELECT DISTINCT input_type FROM inw_move_files WHERE cust_id = '" . $db->real_escape_string($cust_id) . "' AND j_id = '" . $db->real_escape_string($j_id) . "'");
	while ($r && ($x = $r->fetch_assoc())) { $have[strtolower($x['input_type'])] = $x['input_type']; }
	if ($want !== '' && isset($have[strtolower($want)])) { return $have[strtolower($want)]; }
	if (isset($have['word'])) { return $have['word']; }
	if ($have) { return reset($have); }
	return $want !== '' ? $want : 'Word';
}

/* " AND <alias>input_type = '...'" for a movement lookup; $alias like 'f.' */
function mf_input_cond($db, $cust_id, $j_id, $inw_id = 0, $alias = '')
{
	return " AND " . $alias . "input_type = '" . $db->real_escape_string(mf_input_resolve($db, $cust_id, $j_id, $inw_id)) . "'";
}
