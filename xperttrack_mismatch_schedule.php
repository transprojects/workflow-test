<?php include "includes/includes.php";
date_default_timezone_set('Asia/Kolkata');
include_once "includes/xperttrack_mismatch.php";

/* Reports > "Mismatch Email Schedule": when the combined mismatch email goes out and to whom, "Send now", a test
 * email and a preview of the template. The scheduled task (Mismatch-Report-Xperttrack.bat) reads these settings.
 * Menu: sql/2026-12-19_xperttrack_mismatch.sql. */

const XMS_SELF = 'xperttrack_mismatch_schedule.php';

$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };

$me = xm_user($db, XMS_SELF, !empty($isLoggedIn));
if ($me === '') { http_response_code(403); exit('You do not have access to the Mismatch Email Schedule.'); }

xm_ensure_tables($db);
if (empty($_SESSION['xm_token'])) { $_SESSION['xm_token'] = bin2hex(random_bytes(16)); }
$report_url = xm_report_url();

/* ---------- actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$action = isset($_POST['action']) && !is_array($_POST['action']) ? $_POST['action'] : '';
	if (!isset($_POST['token']) || !hash_equals($_SESSION['xm_token'], (string)$_POST['token'])) {
		$_SESSION['xms_flash'] = array('bad', 'The page had expired. Please try again.');
	} elseif ($action === 'save') {
		$err = xm_schedule_save($db, $_POST, $me);
		if ($err) {
			$_SESSION['xms_flash'] = array('bad', implode(' ', $err));
			$_SESSION['xms_form'] = $_POST;   // keep what was typed
		} else {
			$_SESSION['xms_flash'] = array('ok', 'Schedule saved.');
		}
	} elseif ($action === 'send') {
		set_time_limit(0);
		$s = xm_schedule($db);
		$res = xm_run($db, $me, 'always', $report_url, $s['portals']);
		if ($res['busy']) {
			$_SESSION['xms_flash'] = array('bad', 'A check is already running. Try again in a minute.');
		} else {
			$_SESSION['xms_flash'] = array($res['failed'] || strpos($res['mail'], 'Failed') === 0 ? 'bad' : 'ok',
				'Checked ' . count($res['portals']) . ' portal(s): ' . $res['total'] . ' mismatch(es)' . ($res['failed'] ? ', ' . $res['failed'] . ' not checked' : '') . '. Email: ' . $res['mail'] . '.');
		}
	} elseif ($action === 'test') {
		list($to, $bad) = xm_emails(isset($_POST['test_to']) && !is_array($_POST['test_to']) ? $_POST['test_to'] : '');
		if (!$to || $bad) {
			$_SESSION['xms_flash'] = array('bad', 'Enter a valid email address for the test.');
		} else {
			$s = xm_schedule($db);
			$sample = !empty($_POST['sample']);
			$status = xm_send($db, $sample ? xm_sample() : xm_snapshot($db, $s['portals']), $report_url, implode(',', $to));
			$_SESSION['xms_flash'] = array(strpos($status, 'Failed') === 0 ? 'bad' : 'ok', 'Test email: ' . $status . '.');
		}
	}
	header('Location: ' . XMS_SELF);
	exit;
}
$flash = isset($_SESSION['xms_flash']) ? $_SESSION['xms_flash'] : null;
$typed = isset($_SESSION['xms_form']) ? $_SESSION['xms_form'] : null;
unset($_SESSION['xms_flash'], $_SESSION['xms_form']);

/* ---------- page data ---------- */
$s = xm_schedule($db);
$portals = array_keys(xm_portals());
$f = $s;   // what the form shows
if ($typed) {
	$f = array_merge($s, array(
		'enabled' => !empty($typed['enabled']), 'send_always' => !empty($typed['send_always']),
		'days' => array_map('intval', isset($typed['days']) ? (array)$typed['days'] : array()),
		'times' => isset($typed['times']) ? array_filter((array)$typed['times'], 'is_string') : array(),
		'portals' => isset($typed['portals']) ? (array)$typed['portals'] : array(),
		'mail_to' => (string)$typed['mail_to'], 'mail_cc' => (string)$typed['mail_cc'], 'mail_bcc' => (string)$typed['mail_bcc'],
	));
}
$next = xm_next_run($s, time());
$r = $db->query("SELECT run_on, total, mail_status FROM inw_xperttrack_mismatch_run WHERE run_by = 'Scheduled' ORDER BY id DESC LIMIT 1");
$lastRun = $r ? $r->fetch_assoc() : null;
$tick = $s['last_tick'] ? strtotime($s['last_tick']) : 0;
$alive = $tick && time() - $tick < 15 * 60;   // the task should call in every 5 minutes

$sample = isset($_GET['preview']) ? $_GET['preview'] === 'sample' : !$db->query("SELECT 1 FROM inw_xperttrack_mismatch_run LIMIT 1")->num_rows;
$mail = $sample ? xm_sample() : xm_snapshot($db, $s['portals']);

$when = function ($t) { return date('D, d-M H:i', $t); };
$dayNames = array(1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun');
$token = $_SESSION['xm_token'];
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
    .xs-grid{display:grid;grid-template-columns:minmax(340px,430px) minmax(0,1fr);gap:16px;align-items:start;}
    @media(max-width:1000px){.xs-grid{grid-template-columns:1fr;}}
    .xs-card{margin:0 0 16px;width:100%;box-sizing:border-box;padding:16px 18px;}
    .xs-card textarea.form-control,.xs-card select.form-control{width:100%;box-sizing:border-box;}
    .xs-card h3{margin:0 0 12px;font-size:15px;font-weight:700;color:#14304a;}
    .xs-sum{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;}
    .xs-sum div{flex:1;min-width:200px;background:#fff;border:1px solid #e4e9ef;border-top:4px solid #1b6ca8;border-radius:12px;padding:10px 18px;font-size:11px;text-transform:uppercase;color:#6b7785;font-weight:700;}
    .xs-sum b{display:block;font-size:18px;color:#14304a;text-transform:none;margin-top:2px;}
    .xs-sum small{display:block;font-weight:600;text-transform:none;}
    .xs-sum div.ok{border-top-color:#1e9e61;} .xs-sum div.bad{border-top-color:#d64545;} .xs-sum div.off{border-top-color:#a7b0bd;}
    .xs-label{display:block;font-size:11px;text-transform:uppercase;color:#6b7785;font-weight:700;margin:14px 0 6px;}
    .xs-chips{display:flex;flex-wrap:wrap;gap:6px;}
    .xs-chips label{margin:0;cursor:pointer;}
    .xs-chips input{position:absolute;opacity:0;}
    .xs-chips span{display:inline-block;padding:6px 13px;border-radius:999px;border:1px solid #d5dee8;background:#fff;font-weight:600;font-size:12.5px;color:#6b7785;}
    .xs-chips input:checked + span{background:#14304a;border-color:#14304a;color:#fff;}
    .xs-chips input:focus-visible + span{outline:2px solid #e8742a;outline-offset:1px;}
    .xs-times{display:flex;flex-wrap:wrap;gap:8px;align-items:center;}
    .xs-time{display:inline-flex;align-items:center;border:1px solid #d5dee8;border-radius:9px;background:#fff;}
    .xs-time input{border:0;background:transparent;padding:6px 8px;}
    .xs-time button{border:0;background:transparent;color:#d64545;font-size:17px;padding:0 9px;cursor:pointer;}
    .xs-switch{display:flex;align-items:center;gap:10px;margin:0;font-weight:700;cursor:pointer;}
    .xs-switch input{width:18px;height:18px;margin:0;}
    .xs-hint{font-size:12px;color:#6b7785;margin-top:4px;}
    .xs-flash{padding:10px 16px;border-radius:10px;margin-bottom:12px;font-weight:600;}
    .xs-flash.ok{background:#eaf7f0;color:#1e8a55;} .xs-flash.bad{background:#fdecec;color:#c63b3b;}
    .xs-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;}
    .xs-row .form-control{flex:1;min-width:200px;}
    .xs-frame{width:100%;height:860px;border:1px solid #e4e9ef;border-radius:10px;background:#eef1f5;}
    .xs-tabs a{display:inline-block;padding:5px 14px;border-radius:999px;border:1px solid #d5dee8;font-weight:600;font-size:12.5px;text-decoration:none;color:#14304a;}
    .xs-tabs a.on{background:#e8742a;border-color:#e8742a;color:#fff;}
  </style>
</head>
<body>
<div class="wholeouter">
  <?php include("includes/top-header.php"); ?>
  <div class="af-page" style="padding-bottom:0;">
    <div class="af-hero">
      <div><small>Reports</small><h1>Mismatch Email Schedule</h1><small>Xperttrack &ndash; Workflow mismatch</small></div>
      <a class="af-btn" href="xperttrack_mismatch_report.php"><i class="fa fa-list"></i> Mismatch report</a>
    </div>
  </div>
  <div class="af-page" style="padding-top:0;">
<?php if ($flash) { ?><div class="xs-flash <?php echo $e($flash[0]); ?>"><?php echo $e($flash[1]); ?></div><?php } ?>
    <div class="xs-sum">
      <div class="<?php echo $s['enabled'] ? 'ok' : 'off'; ?>">Schedule<b><?php echo $s['enabled'] ? 'On' : 'Off'; ?></b><small><?php echo $next ? 'Next: ' . $e($when($next)) : 'No email will go out by itself'; ?></small></div>
      <div>Last scheduled run<b><?php echo $lastRun ? $e($when(strtotime($lastRun['run_on']))) : 'None yet'; ?></b><small><?php echo $lastRun ? (int)$lastRun['total'] . ' mismatch(es). ' . $e($lastRun['mail_status']) : '&nbsp;'; ?></small></div>
      <div class="<?php echo $alive ? 'ok' : 'bad'; ?>">Server task<b><?php echo $alive ? 'Running' : 'Not running'; ?></b><small><?php echo $tick ? 'Last called ' . $e($when($tick)) : 'Never called. Set the Windows task to run every 5 minutes.'; ?></small></div>
    </div>

    <div class="xs-grid">
      <div>
        <form class="af-card xs-card" method="post" action="<?php echo XMS_SELF; ?>">
          <input type="hidden" name="token" value="<?php echo $e($token); ?>"><input type="hidden" name="action" value="save">
          <h3><i class="fa fa-clock-o"></i> Schedule</h3>
          <label class="xs-switch"><input type="checkbox" name="enabled" value="1"<?php echo $f['enabled'] ? ' checked' : ''; ?>> Send automatically</label>

          <span class="xs-label">Days</span>
          <div class="xs-chips">
<?php foreach ($dayNames as $n => $t) { ?>
            <label><input type="checkbox" name="days[]" value="<?php echo $n; ?>"<?php echo in_array($n, $f['days'], true) ? ' checked' : ''; ?>><span><?php echo $t; ?></span></label>
<?php } ?>
          </div>

          <span class="xs-label">Times (India time)</span>
          <div class="xs-times" id="xs-times">
<?php foreach ($f['times'] ?: array('') as $t) { ?>
            <span class="xs-time"><input type="time" name="times[]" value="<?php echo $e($t); ?>"><button type="button" title="Remove this time">&times;</button></span>
<?php } ?>
            <button type="button" class="af-btn" id="xs-add"><i class="fa fa-plus"></i> Add time</button>
            <button type="button" class="af-btn" id="xs-4h" title="Replaces the times above; press Save schedule after"><i class="fa fa-repeat"></i> Every 4 hours</button>
          </div>

          <span class="xs-label">Portals</span>
          <div class="xs-chips">
<?php foreach ($portals as $p) { ?>
            <label><input type="checkbox" name="portals[]" value="<?php echo $e($p); ?>"<?php echo in_array($p, $f['portals'], true) ? ' checked' : ''; ?>><span><?php echo $e($p); ?></span></label>
<?php } ?>
          </div>

          <span class="xs-label">When to email</span>
          <select class="form-control" name="send_always">
            <option value="">Only when there is a mismatch or a portal fails</option>
            <option value="1"<?php echo $f['send_always'] ? ' selected' : ''; ?>>Every scheduled time, even if all match</option>
          </select>

          <span class="xs-label">To</span>
          <textarea class="form-control" name="mail_to" rows="2"><?php echo $e($f['mail_to']); ?></textarea>
          <span class="xs-label">CC</span>
          <textarea class="form-control" name="mail_cc" rows="2"><?php echo $e($f['mail_cc']); ?></textarea>
          <span class="xs-label">BCC</span>
          <textarea class="form-control" name="mail_bcc" rows="2"><?php echo $e($f['mail_bcc']); ?></textarea>
          <div class="xs-hint">Separate addresses with a comma or a new line.</div>

          <div class="xs-row" style="margin-top:14px;">
            <button type="submit" class="af-btn primary"><i class="fa fa-save"></i> Save schedule</button>
            <span class="xs-hint"><?php echo $s['updated_on'] ? 'Saved ' . $e($when(strtotime($s['updated_on']))) . ' by ' . $e($s['updated_by']) : 'Not saved yet'; ?></span>
          </div>
        </form>

        <div class="af-card xs-card">
          <h3><i class="fa fa-paper-plane"></i> Send</h3>
          <form method="post" action="<?php echo XMS_SELF; ?>" data-busy="Checking and sending..." data-confirm="<?php echo $e('Check ' . implode(', ', $s['portals']) . ' now and email ' . $s['mail_to'] . ($s['mail_cc'] . $s['mail_bcc'] !== '' ? ' (plus CC/BCC)' : '') . '?'); ?>">
            <input type="hidden" name="token" value="<?php echo $e($token); ?>"><input type="hidden" name="action" value="send">
            <button type="submit" class="af-btn dark"><i class="fa fa-send"></i> Send now</button>
            <div class="xs-hint">Checks the saved portals and emails the saved recipients.</div>
          </form>
          <span class="xs-label">Test email</span>
          <form method="post" action="<?php echo XMS_SELF; ?>" data-busy="Sending...">
            <input type="hidden" name="token" value="<?php echo $e($token); ?>"><input type="hidden" name="action" value="test">
            <input type="hidden" name="sample" value="<?php echo $sample ? '1' : ''; ?>">
            <div class="xs-row">
              <input class="form-control" type="email" name="test_to" placeholder="name@transforma.in" required>
              <button type="submit" class="af-btn"><i class="fa fa-envelope-o"></i> Send test</button>
            </div>
            <div class="xs-hint">Sends the preview shown on the right to this address only, marked [TEST].</div>
          </form>
        </div>
      </div>

      <div class="af-card xs-card">
        <div class="xs-row" style="justify-content:space-between;margin-bottom:10px;">
          <h3 style="margin:0;"><i class="fa fa-eye"></i> Email preview</h3>
          <span class="xs-tabs">
            <a class="<?php echo $sample ? '' : 'on'; ?>" href="<?php echo XMS_SELF; ?>?preview=data">Latest results</a>
            <a class="<?php echo $sample ? 'on' : ''; ?>" href="<?php echo XMS_SELF; ?>?preview=sample">Sample</a>
          </span>
        </div>
        <div class="xs-hint" style="margin-bottom:8px;"><b>Subject:</b> <?php echo $e(xm_subject($mail)); ?></div>
        <iframe class="xs-frame" title="Email preview" sandbox="" srcdoc="<?php echo $e('<!DOCTYPE html><meta charset="utf-8"><body style="margin:0">' . xm_email_html($mail, $report_url)); ?>"></iframe>
      </div>
    </div>
  </div>
</div>
<?php echo scripts(); ?>
<script>
(function () {
  var box = document.getElementById('xs-times'), add = document.getElementById('xs-add');
  function addTime(value) {
    var chip = document.createElement('span');
    chip.className = 'xs-time';
    chip.innerHTML = '<input type="time" name="times[]"><button type="button" title="Remove this time">&times;</button>';
    chip.firstChild.value = value;
    box.insertBefore(chip, add);
    return chip;
  }
  add.onclick = function () { addTime('').firstChild.focus(); };
  document.getElementById('xs-4h').onclick = function () {
    Array.prototype.forEach.call(box.querySelectorAll('.xs-time'), function (c) { box.removeChild(c); });
    <?php echo json_encode(explode(',', XM_EVERY_4H)); ?>.forEach(addTime);
  };
  box.onclick = function (ev) {
    if (ev.target.parentNode.className === 'xs-time' && ev.target.tagName === 'BUTTON') { box.removeChild(ev.target.parentNode); }
  };
  /* ask before sending, and stop a second click while it runs */
  Array.prototype.forEach.call(document.querySelectorAll('form[data-busy]'), function (form) {
    form.onsubmit = function () {
      var ask = form.getAttribute('data-confirm');
      if (ask && !window.confirm(ask)) { return false; }
      var b = form.querySelector('button[type=submit]');
      b.disabled = true;
      b.textContent = form.getAttribute('data-busy');
    };
  });
})();
</script>
<?php echo footer(); ?>
</body>
</html>
