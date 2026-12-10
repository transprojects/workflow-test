<?php
/* Archive Data report: articles stored in the archive database (workflow_archive),
 * each with a link to its job card (jobcard-archive/ID reads the archive copy).
 * The table is paged on the server (31k+ rows); Export CSV returns every filtered row. */
include('includes/includes.php');

define('ARCH_DB', 'workflow_archive');

function arl_date($v)
{
	$d = DateTime::createFromFormat('d-m-Y', trim((string)$v));
	return $d ? $d->format('Y-m-d') : '';
}

/* WHERE clause from the filter form (all values cast or escaped) */
function arl_where($db, $src, $search = '')
{
	$w = array('1=1');
	if (!empty($src['cust_id'])) { $w[] = "wd.cust_id = '".(int)$src['cust_id']."'"; }   // cust_id is varchar: compare as string so the index is used
	if (!empty($src['j_id']))    { $w[] = "wd.j_id = ".(int)$src['j_id']; }
	if (!empty($src['status']))  { $w[] = "wd.status = '".$db->real_escape_string($src['status'])."'"; }
	$f = arl_date(isset($src['from_dt']) ? $src['from_dt'] : '');
	$t = arl_date(isset($src['to_dt']) ? $src['to_dt'] : '');
	if ($f !== '') { $w[] = "wd.recv_dt >= '".$f."'"; }
	if ($t !== '') { $w[] = "wd.recv_dt <= '".$t."'"; }
	$search = trim((string)$search);
	if ($search !== '') {
		$s = $db->real_escape_string(addcslashes($search, '%_'));
		$w[] = "(wd.pub_id LIKE '%".$s."%' OR wd.issueorgroup_folder LIKE '%".$s."%' OR wd.article_title LIKE '%".$s."%')";
	}
	return implode(' AND ', $w);
}

$ARL_FROM = "FROM ".ARCH_DB.".inw_inward_dtl AS wd
             LEFT JOIN adm_customer_master AS c ON c.id = wd.cust_id
             LEFT JOIN adm_journals AS j ON j.j_id = wd.j_id";
$ARL_COLS = "wd.id, wd.pub_id, wd.issueorgroup_folder, wd.recv_dt, wd.created_dt, wd.stage, wd.status,
             wd.manuscript_count, wd.page_count, wd.fig, wd.tab, c.cust_name, j.j_code";
/* DataTables column index -> ORDER BY expression */
$ARL_ORDER = array(0 => 'c.cust_name', 1 => 'j.j_code', 2 => 'wd.pub_id', 3 => 'wd.issueorgroup_folder', 4 => 'wd.recv_dt',
                   5 => 'wd.stage', 6 => 'wd.status', 7 => 'wd.manuscript_count', 8 => 'wd.page_count', 9 => 'wd.fig', 10 => 'wd.tab');

function arl_dmy($v) { return ($v && substr($v, 0, 4) !== '0000') ? date('d-m-Y', strtotime($v)) : ''; }

/* ---- ajax: one page of rows for DataTables ---- */
if (isset($_POST['ajax'])) {
	while (ob_get_level() > 0) { ob_end_clean(); }
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	ini_set('display_errors', '0');
	$search = isset($_POST['search']['value']) ? $_POST['search']['value'] : '';
	$start  = max(0, (int)(isset($_POST['start']) ? $_POST['start'] : 0));
	$len    = (int)(isset($_POST['length']) ? $_POST['length'] : 50);
	if ($len < 1 || $len > 500) { $len = 50; }
	$oc  = isset($_POST['order'][0]['column']) ? (int)$_POST['order'][0]['column'] : -1;
	$od  = (isset($_POST['order'][0]['dir']) && strtolower($_POST['order'][0]['dir']) === 'asc') ? 'ASC' : 'DESC';
	$ord = isset($ARL_ORDER[$oc]) ? $ARL_ORDER[$oc].' '.$od.', wd.id DESC' : 'wd.id DESC';

	$base  = arl_where($db, $_POST);
	$where = arl_where($db, $_POST, $search);
	$total = 0; $filtered = 0; $data = array();
	$r = $db->query("SELECT COUNT(*) AS n FROM ".ARCH_DB.".inw_inward_dtl AS wd WHERE ".$base);
	if ($r) { $total = (int)$r->fetch_assoc()['n']; }
	if ($where === $base) { $filtered = $total; }
	else {
		$r = $db->query("SELECT COUNT(*) AS n FROM ".ARCH_DB.".inw_inward_dtl AS wd WHERE ".$where);
		if ($r) { $filtered = (int)$r->fetch_assoc()['n']; }
	}
	$r = $db->query("SELECT ".$ARL_COLS." ".$ARL_FROM." WHERE ".$where." ORDER BY ".$ord." LIMIT ".$start.", ".$len);
	$jc = rtrim($_COOKIE['set_url'], '/').'/jobcard-archive/';
	while ($r && ($x = $r->fetch_assoc())) {
		$data[] = array(
			htmlspecialchars((string)$x['cust_name']), htmlspecialchars((string)$x['j_code']), htmlspecialchars((string)$x['pub_id']),
			htmlspecialchars(ltrim((string)$x['issueorgroup_folder'], '/')), arl_dmy($x['recv_dt']),
			htmlspecialchars((string)$x['stage']), htmlspecialchars((string)$x['status']),
			(int)$x['manuscript_count'], (int)$x['page_count'], (int)$x['fig'], (int)$x['tab'],
			'<a class="btn btn-xs btn-primary btn-sm" target="_blank" href="'.htmlspecialchars($jc.(int)$x['id'], ENT_QUOTES).'"><i class="fa fa-id-card-o"></i> Job Card</a>'
		);
	}
	echo json_encode(array('draw' => (int)(isset($_POST['draw']) ? $_POST['draw'] : 0), 'recordsTotal' => $total,
	                       'recordsFiltered' => $filtered, 'data' => $data, 'error' => $r ? null : 'Query failed'));
	exit;
}

/* ---- export: every filtered row as CSV ---- */
if (isset($_GET['export'])) {
	$where = arl_where($db, $_GET, isset($_GET['q']) ? $_GET['q'] : '');
	while (ob_get_level() > 0) { ob_end_clean(); }   // drop blank lines the includes printed, so the BOM is the first byte
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="archive-data-'.date('Y-m-d').'.csv"');
	$out = fopen('php://output', 'w');
	fwrite($out, "\xEF\xBB\xBF");   // BOM so Excel reads UTF-8
	fputcsv($out, array('Customer', 'Journal', 'Article', 'Group folder', 'Received Date', 'Created On', 'Stage', 'Status', 'Manuscript', 'Pages', 'Fig', 'Table'));
	$r = $db->query("SELECT ".$ARL_COLS." ".$ARL_FROM." WHERE ".$where." ORDER BY wd.id DESC", MYSQLI_USE_RESULT);
	while ($r && ($x = $r->fetch_assoc())) {
		fputcsv($out, array($x['cust_name'], $x['j_code'], $x['pub_id'], ltrim((string)$x['issueorgroup_folder'], '/'), arl_dmy($x['recv_dt']),
		                    arl_dmy($x['created_dt']), $x['stage'], $x['status'], $x['manuscript_count'], $x['page_count'], $x['fig'], $x['tab']));
	}
	fclose($out);
	exit;
}

$statuses = array();
$r = $db->query("SELECT DISTINCT status FROM ".ARCH_DB.".inw_inward_dtl WHERE status <> '' ORDER BY status");
while ($r && ($x = $r->fetch_assoc())) { $statuses[] = $x['status']; }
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
      .af-bar .select2-container{min-width:200px;width:200px !important;}
      .af-bar .select2-container--default .select2-selection--single{height:38px;border:1px solid #d5dde6;border-radius:9px;}
      .af-bar .select2-container--default .select2-selection--single .select2-selection__rendered{line-height:36px;padding-left:12px;}
      .af-bar .select2-container--default .select2-selection--single .select2-selection__arrow{height:36px;}
      #articles td:first-child,#articles th:first-child{width:auto;}
    </style>
  </head>
  <body>
  <div class="wholeouter">
    <?php include("includes/top-header.php"); ?>
    <div class="container-fluid" style="justify-content: space-between;">
      <div class="af-page" style="padding-bottom:0;">
        <div class="af-hero"><div><small>Archive database</small><h1>Archive Data</h1></div></div>
      </div>
    </div>

    <div class="af-page"><div class="af-wrap">
      <form id="arl-form" class="formouter" onsubmit="return false;">
        <div class="af-bar">
          <div class="af-field"><label>Customer</label>
            <select class="form-select customer_drop" name="cust_id" id="cust_id">
              <option value="">All Customers</option>
              <?php foreach ($auth->showCustomerlist() as $c) { ?>
                <option value="<?php echo (int)$c['id']; ?>"><?php echo htmlspecialchars($c['cust_name']); ?></option>
              <?php } ?>
            </select>
          </div>
          <div class="af-field"><label>Journal</label>
            <select class="form-select journal_drop" name="j_id" id="j_id">
              <option value="">All Journals</option>
              <?php foreach ($auth->showJournallist('0', 2) as $j) { ?>
                <option value="<?php echo (int)$j['j_id']; ?>"><?php echo htmlspecialchars($j['j_code']); ?></option>
              <?php } ?>
            </select>
          </div>
          <div class="af-field"><label>Status</label>
            <select class="form-select" name="status" id="status" style="height:38px;border-radius:9px;">
              <option value="">All</option>
              <?php foreach ($statuses as $s) { ?><option><?php echo htmlspecialchars($s); ?></option><?php } ?>
            </select>
          </div>
          <div class="af-field date dvr-field">
            <label>Received date</label>
            <div class="dvr" data-from-name="from_dt" data-to-name="to_dt" data-from="" data-to=""></div>
          </div>
          <link rel="stylesheet" href="dv-rangepicker.css?v=1"><script src="dv-rangepicker.js?v=1"></script>
          <div class="af-actions">
            <button type="submit" id="arl-go" class="af-btn primary"><i class="fa fa-search"></i> Get Result</button>
            <button type="button" id="arl-export" class="af-btn" title="Download every filtered row"><i class="fa fa-download"></i> Export CSV</button>
            <a class="af-btn" href="archivelist" title="Reset filters"><i class="fa fa-refresh"></i></a>
          </div>
        </div>
      </form>
    </div></div>

    <div class="row"><div class="col-xs-12">
      <div class="af-page"><div class="af-card"><div class="table-responsive">
        <table id="articles" class="table custtable table-primary" style="width:100% !important; text-wrap:nowrap !important">
          <thead><tr>
            <th data-af-role="client">Customer</th>
            <th data-af-role="journal">Journal</th>
            <th data-af-role="file">Article</th>
            <th>Group folder</th>
            <th data-af-role="recv">Received Date</th>
            <th data-af-role="stage">Stage</th>
            <th data-af-role="none">Status</th>
            <th data-af-role="num">Manuscript</th>
            <th data-af-role="num">Pages</th>
            <th data-af-role="num">Fig</th>
            <th data-af-role="num">Table</th>
            <th data-af-role="none">Job Card</th>
          </tr></thead>
          <tbody></tbody>
        </table>
      </div></div></div>
    </div></div>

    <?php echo scripts(); ?>
    <?php af_foot(); ?>
    <?php echo footer(); ?>
  </div>
  <script src="assets/js/select2/select2.min.js"></script>
  <script>
  $(function () {
    $('.customer_drop').select2({ placeholder: 'All Customers' });
    $('.journal_drop').select2({ placeholder: 'All Journals' });

    function filters() {
      var f = {};
      $.each($('#arl-form').serializeArray(), function (_, p) { f[p.name] = p.value; });
      return f;
    }

    var table = $('#articles').DataTable({
      serverSide: true, processing: true, searchDelay: 400, pageLength: 50, lengthMenu: [25, 50, 100, 250, 500],
      order: [], dom: 'lfr<"table-wrapper"t>ip',
      ajax: { url: 'archive-list.php', type: 'POST', data: function (d) { return $.extend(d, filters(), { ajax: 1 }); } },
      columnDefs: [{ targets: [3, 11], orderable: false }]
    });

    $('#arl-form').on('submit', function () { table.ajax.reload(); return false; });

    $('#arl-export').on('click', function () {
      var p = $.extend(filters(), { export: 1, q: table.search() });
      window.location = 'archive-list.php?' + $.param(p);
    });

    /* journals of the chosen customer ("All Journals" stays first) */
    $('#cust_id').on('change', function () {
      var cid = $.trim($(this).val()), $j = $('#j_id');
      $j.empty().append($('<option value="">').text('All Journals'));
      if (!cid) { $j.trigger('change'); return; }
      $.getJSON('get_journal.php', { cust_id: cid }, function (data) {
        $.each(data || [], function (_, it) { $j.append($('<option>').val(it.j_id).text(it.j_code)); });
        $j.trigger('change');
      });
    });
  });
  </script>
  </body>
</html>
