<?php
error_reporting(E_ALL & ~E_NOTICE);
include "../includes/Auth.php";
include "../includes/function.php";
$auth = new Auth();
$db_handle = new DBController();
$start 	= $_REQUEST['iDisplayStart'];
$length = $_REQUEST['iDisplayLength'];
$sSearch = $_REQUEST['sSearch'];
$col = $_REQUEST['iSortCol_0'];
$gSearch="";

$arr = array(0 => 'cust_name', 1 => 'j_code', 2 => 'dept_name', 3 => 'cust_name', 4 => 'created_on', 5 => 'mf_id');

$sort_by = $arr[$col];
$sort_type = $_REQUEST['sSortDir_0'];


// if($_COOKIE['staff_type']!='1')
// 	$gSearch .=' and staff_id='.$_COOKIE['staff_id'];
// else	
// 	$gSearch .=' and (staff_id not in (1,9) )';


 $res_prof = $auth->SelectMovefiles($sSearch, $sort_by, $sort_type, $start, $length,$gSearch);
 //print_r($res_prof);
//echo count($res_prof);
//$rec='';
$rec = array(
	'iTotalRecords' => 0,
	'iTotalDisplayRecords' =>0,
	'aaData' => array()
);
if($res_prof!='')
{

	if(count($res_prof)>0 && count($res_prof)!='NULL')
	{
		foreach($res_prof as $row)
		{
			$data[] = $row;
		}
	}
	else {
		$data[] = '';
	}

$qry = "";	
$qry = $auth->CountMovefiles($sSearch,$gSearch);
foreach($qry as $row)
{	
	$iTotal = $row['count'];
}
//echo $iTotal;

$rec = array(
	'iTotalRecords' => $iTotal,
	'iTotalDisplayRecords' => $iTotal,
	'aaData' => array()
);

$k=0;
$it_map = array();
if (isset($data) && is_array($data)) {
	require_once __DIR__ . '/../includes/mf_input_type.php'; mf_input_ensure($db);
	$ids = array();
	foreach ($data as $m) { if (isset($m['mf_id'])) { $ids[] = (int)$m['mf_id']; } }
	if ($ids) { $ir = $db->query("SELECT mf_id, input_type FROM inw_move_files WHERE mf_id IN (" . implode(',', $ids) . ")"); while ($ir && ($ix = $ir->fetch_assoc())) { $it_map[(int)$ix['mf_id']] = $ix['input_type']; } }
}
if (isset($data) && is_array($data)) {
	foreach ($data as $movefiles) {		
		$rec['aaData'][$k] = array(
			0 => $movefiles['cust_name'],
			1 => $movefiles['j_code'],
			2 => $movefiles['dept_name'],
			3 => htmlspecialchars(isset($it_map[(int)$movefiles['mf_id']]) ? $it_map[(int)$movefiles['mf_id']] : 'Word'),
			4 => $movefiles['created_on'],
			5 => '<div class="hidden-sm hidden-xs action-buttons">
		  <a title="Edit Article" class="btn btn-xs btn-warning" href="'.$_COOKIE['set_url'].'/edit-move-files/'.$movefiles['mf_id'].'">
		   <i class="ace-icon fa fa-pencil bigger-120"></i>
		    </a> <a title="Clone" class="btn btn-xs btn-info" href="'.$_COOKIE['set_url'].'/clone-move-files/'.$movefiles['mf_id'].'">
			   <i class="ace-icon fa fa-clone bigger-120"></i>
			    </a> <button data-delete="'.$movefiles['mf_id'].'" class="btn btn-danger demo4   delete-article" type="button"><i class="ace-icon fa fa-trash-o bigger-120"></i></button>
																		 </div>'
		);
		$k++;
	}
}
}

echo json_encode($rec);