<?php
include("includes/check.php");
//read data
$jid = $_REQUEST['j_id'];

$showjournal= $auth->showjournals($jid);

$j_wp_fp=$showjournal[0]['j_fp_wf'];
$j_rev_wf=$showjournal[0]['j_rev_wf'];
$j_fin_wf=$showjournal[0]['j_fin_wf'];
$j_jstage_wf=isset($showjournal[0]['j_jstage_wf']) ? $showjournal[0]['j_jstage_wf'] : '';

$showjournalworkflow= $auth->getJournalWorkflow($j_wp_fp,$j_rev_wf,$j_fin_wf,$j_jstage_wf);


    $jsource_wf = array();
    if($showjournalworkflow!='')
{
    foreach($showjournalworkflow as $row)
    {
        $jsource_wf[] = $row;
    }
    /* Latex input switches to the TEX version of a stage workflow (see add-article.php), so those must be in the list too */
    $have = array();
    foreach($jsource_wf as $row) { $have[strtolower($row['wf_name'])] = 1; }
    foreach(array($j_wp_fp,$j_rev_wf,$j_fin_wf,$j_jstage_wf) as $nm)
    {
        if($nm==='' || $nm===null) { continue; }
        foreach(array(str_ireplace('-PC-','-TEX-',$nm), str_ireplace('-Word','-Tex',$nm), $nm.'-TEX', $nm.'-Tex', $nm.' (Tex)', $nm.'(Tex)') as $cn)
        {
            if(isset($have[strtolower($cn)])) { continue; }
            $q = $db->query("SELECT * FROM adm_workflow_master WHERE wf_name = '".$db->real_escape_string($cn)."' ORDER BY wf_id ASC LIMIT 1");
            if($q && ($w = $q->fetch_assoc())) { $jsource_wf[] = $w; $have[strtolower($cn)] = 1; break; }
        }
    }
    echo json_encode($jsource_wf);
}
?>
