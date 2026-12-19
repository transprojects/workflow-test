<?php include "includes/includes.php";
date_default_timezone_set('Asia/Kolkata');

/* Settings > "OneDrive Settings": which OneDrive receives the old stage folders.
 * The person who owns the account signs in on microsoft.com with a one-time code; this page never sees the password. */
require_once __DIR__ . '/includes/onedrive.php';

$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
$me = !empty($isLoggedIn) ? od_user($db, 'onedrive_settings.php') : null;
if (!$me) { http_response_code(403); exit('You do not have access to OneDrive Settings.'); }
if (empty($_SESSION['od_token'])) { $_SESSION['od_token'] = bin2hex(random_bytes(16)); }

$msg = ''; $bad = '';
if (isset($_POST['action'])) {
	$isAjax = $_POST['action'] === 'poll';
	if (!isset($_POST['token']) || !hash_equals($_SESSION['od_token'], (string)$_POST['token'])) {
		$bad = 'Page expired. Reload and try again.';
	} else {
		try {
			if ($_POST['action'] === 'save') {
				$tenant = trim((string)$_POST['tenant_id']); $client = trim((string)$_POST['client_id']);
				$email = trim((string)$_POST['account_email']);
				$folder = implode('/', array_filter(array_map('od_clean_name', array_filter(explode('/', (string)$_POST['root_folder']), 'strlen'))));
				if ($tenant !== '' && !preg_match('/^[A-Za-z0-9.\-]+$/', $tenant)) { throw new Exception('The tenant ID has characters that are not allowed.'); }
				if ($client !== '' && !preg_match('/^[A-Fa-f0-9\-]{36}$/', $client)) { throw new Exception('The client ID must be the 36-character ID of the app registration.'); }
				if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new Exception('The account email is not valid.'); }
				od_set($db, 'tenant_id', $tenant); od_set($db, 'client_id', $client); od_set($db, 'account_email', $email);
				od_set($db, 'root_folder', $folder !== '' ? $folder : 'Workflow Archive');
				od_set($db, 'remove_local', empty($_POST['remove_local']) ? '0' : '1');
				od_log($db, 0, $email, 'settings', 'Folder "' . $folder . '", remove local copy: ' . (empty($_POST['remove_local']) ? 'no' : 'yes'), $me['user_name']);
				$msg = 'Settings saved.';
			} elseif ($_POST['action'] === 'connect') {
				$s = od_settings($db);
				if ($s['tenant_id'] === '' || $s['client_id'] === '') { throw new Exception('Save the tenant ID and client ID first.'); }
				$d = od_device_start($s['tenant_id'], $s['client_id']);
				$_SESSION['od_device'] = array('code' => $d['device_code'], 'user_code' => $d['user_code'], 'url' => $d['verification_uri'],
					'until' => time() + (int)$d['expires_in'], 'wait' => max(5, (int)(isset($d['interval']) ? $d['interval'] : 5)), 'tenant' => $s['tenant_id'], 'client' => $s['client_id']);
			} elseif ($_POST['action'] === 'cancel') {
				unset($_SESSION['od_device']);
			} elseif ($_POST['action'] === 'poll') {
				$d = isset($_SESSION['od_device']) ? $_SESSION['od_device'] : null;
				if (!$d || $d['until'] < time()) { unset($_SESSION['od_device']); throw new Exception('The code expired. Connect again.'); }
				$upn = od_device_finish($db, $d['tenant'], $d['client'], $d['code'], $me['user_name']);
				header('Content-Type: application/json');
				if ($upn === null) { exit(json_encode(array('ok' => true, 'done' => false))); }
				unset($_SESSION['od_device']);
				exit(json_encode(array('ok' => true, 'done' => true)));
			} elseif ($_POST['action'] === 'activate') {
				$a = od_account($db, (int)$_POST['id']);
				if (!$a) { throw new Exception('Account not found.'); }
				$db->query("UPDATE inw_onedrive_account SET is_active = (id = " . (int)$a['id'] . ")");
				od_set($db, 'account_email', $a['upn']);
				od_log($db, 0, $a['upn'], 'activated', 'New backups go to this account.', $me['user_name']);
				$msg = 'New backups now go to ' . $a['upn'] . '.';
			} elseif ($_POST['action'] === 'test') {
				$a = od_account($db);
				if (!$a) { throw new Exception('No account is connected.'); }
				$d = od_api($db, $a, 'GET', '/me/drive');
				$gb = function ($b) { return round($b / 1073741824, 1) . ' GB'; };
				$msg = $a['upn'] . ' is reachable.' . (isset($d['quota']['total']) ? ' Used ' . $gb($d['quota']['used']) . ' of ' . $gb($d['quota']['total']) . '.' : '');
			}
		} catch (Exception $x) {
			if ($isAjax) { header('Content-Type: application/json'); unset($_SESSION['od_device']); exit(json_encode(array('ok' => false, 'error' => $x->getMessage()))); }
			$bad = $x->getMessage();
		}
	}
}

$ready = $db->query("SHOW TABLES LIKE 'inw_onedrive_setting'");
if (!$ready || !$ready->num_rows) { exit('Run sql/2026-12-19_onedrive_archive.sql on this database first.'); }
$s = od_settings($db);
$accounts = $db->query("SELECT a.*, (SELECT COUNT(*) FROM inw_onedrive_archive x WHERE x.account_id = a.id AND x.stored_on IS NOT NULL) AS files FROM inw_onedrive_account a ORDER BY a.is_active DESC, a.upn");
$device = isset($_SESSION['od_device']) && $_SESSION['od_device']['until'] > time() ? $_SESSION['od_device'] : null;

/* what this server needs */
$checks = array('PHP curl' => extension_loaded('curl'), 'PHP zip' => class_exists('ZipArchive'), 'PHP openssl' => extension_loaded('openssl'));
try { od_key(); $checks['Key folder ' . od_secret_dir()] = true; } catch (Exception $x) { $checks[$x->getMessage()] = false; }
$seen = $s['worker_last_run'] !== '' && time() - strtotime($s['worker_last_run']) < 900;
$checks['Background worker (last run: ' . ($s['worker_last_run'] !== '' ? $s['worker_last_run'] : 'never') . ')'] = $seen;
$phpExe = str_replace('\\', '/', dirname((string)ini_get('extension_dir'))) . '/php.exe';
$token = $_SESSION['od_token'];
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
    .od-card{margin-bottom:16px;padding:14px 16px;} .od-card h2{font-size:14px;font-weight:700;color:#14304a;margin:0 0 10px;}
    .od-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px;} .od-grid label{font-size:12px;font-weight:700;color:#6b7785;}
    .od-msg{font-size:12.5px;color:#6b7785;} .od-ok{color:#1e9e61;font-weight:700;} .od-bad{color:#d64545;font-weight:700;}
    .od-tbl{width:100%;border-collapse:collapse;font-size:13px;} .od-tbl th{background:#eef3f8;color:#14304a;font-size:11px;text-transform:uppercase;padding:8px 10px;text-align:left;}
    .od-tbl td{padding:8px 10px;border-bottom:1px solid #eef1f5;} .od-code{font-size:26px;font-weight:800;letter-spacing:3px;color:#14304a;}
  </style>
</head>
<body>
<div class="wholeouter">
  <?php include("includes/top-header.php"); ?>
  <div class="af-page">
    <div class="af-hero"><div><small>Settings</small><h1>OneDrive Settings</h1></div></div>
<?php if ($msg !== '') { ?><div class="af-card od-card od-ok"><?php echo $e($msg); ?></div><?php } ?>
<?php if ($bad !== '') { ?><div class="af-card od-card od-bad"><?php echo $e($bad); ?></div><?php } ?>

    <div class="af-card od-card">
      <h2>1. Configuration</h2>
      <form method="post">
        <input type="hidden" name="token" value="<?php echo $token; ?>"><input type="hidden" name="action" value="save">
        <div class="od-grid">
          <div><label>Directory (tenant) ID - from IT</label><input class="form-control" name="tenant_id" value="<?php echo $e($s['tenant_id']); ?>"></div>
          <div><label>Application (client) ID - from IT</label><input class="form-control" name="client_id" value="<?php echo $e($s['client_id']); ?>"></div>
          <div><label>Account that must sign in</label><input class="form-control" type="email" name="account_email" value="<?php echo $e($s['account_email']); ?>"></div>
          <div><label>Folder in that OneDrive</label><input class="form-control" name="root_folder" value="<?php echo $e($s['root_folder']); ?>"></div>
        </div>
        <p style="margin:12px 0 6px;"><label style="font-weight:600;"><input type="checkbox" name="remove_local" value="1" <?php echo $s['remove_local'] === '1' ? 'checked' : ''; ?>>
          Remove the folder from the server after the upload is verified</label></p>
        <p class="od-msg">Leave this unticked while testing: folders are then copied to OneDrive and stay on the server. Retention years are set per customer in Customer Master.</p>
        <button class="af-btn primary"><i class="fa fa-save"></i> Save</button>
      </form>
    </div>

    <div class="af-card od-card">
      <h2>2. Accounts</h2>
      <table class="od-tbl"><thead><tr><th>Account</th><th>Connected</th><th>By</th><th>Folders stored</th><th></th></tr></thead><tbody>
<?php if (!$accounts || !$accounts->num_rows) { ?><tr><td colspan="5" class="od-msg">No account connected yet.</td></tr><?php } ?>
<?php while ($accounts && ($a = $accounts->fetch_assoc())) { ?>
        <tr><td><b><?php echo $e($a['upn']); ?></b> <?php echo $a['is_active'] ? '<span class="od-ok">(receives new backups)</span>' : ''; ?></td>
          <td><?php echo $e($a['connected_on']); ?></td><td><?php echo $e($a['connected_by']); ?></td><td><?php echo (int)$a['files']; ?></td>
          <td><?php if (!$a['is_active']) { ?><form method="post" style="margin:0;"><input type="hidden" name="token" value="<?php echo $token; ?>"><input type="hidden" name="action" value="activate"><input type="hidden" name="id" value="<?php echo (int)$a['id']; ?>"><button class="af-btn">Use for new backups</button></form><?php } ?></td></tr>
<?php } ?>
      </tbody></table>
<?php if ($device) { ?>
      <div style="margin-top:12px;">
        <p>Open <a href="<?php echo $e($device['url']); ?>" target="_blank" rel="noopener"><?php echo $e($device['url']); ?></a>, enter this code and sign in with the account:</p>
        <p class="od-code"><?php echo $e($device['user_code']); ?></p>
        <p class="od-msg" id="od-wait">Waiting for the sign-in...</p>
        <form method="post"><input type="hidden" name="token" value="<?php echo $token; ?>"><input type="hidden" name="action" value="cancel"><button class="af-btn">Cancel</button></form>
      </div>
<?php } ?>
      <div style="margin-top:12px;display:flex;gap:10px;">
        <form method="post" style="margin:0;"><input type="hidden" name="token" value="<?php echo $token; ?>"><input type="hidden" name="action" value="connect"><button class="af-btn primary"><i class="fa fa-cloud"></i> Connect an account</button></form>
        <form method="post" style="margin:0;"><input type="hidden" name="token" value="<?php echo $token; ?>"><input type="hidden" name="action" value="test"><button class="af-btn">Test the connection</button></form>
      </div>
      <p class="od-msg" style="margin-top:8px;">Changing the account does not move old backups. Each backup is restored from the account that holds it, so keep that account open.</p>
    </div>

    <div class="af-card od-card">
      <h2>3. This server</h2>
<?php foreach ($checks as $name => $ok) { ?>
      <div><span class="<?php echo $ok ? 'od-ok' : 'od-bad'; ?>"><?php echo $ok ? 'OK' : 'Missing'; ?></span> <?php echo $e($name); ?></div>
<?php } ?>
      <p class="od-msg" style="margin-top:8px;">Uploads and restores run in the background. Create the Windows task once (administrator command prompt on this server):</p>
      <pre style="white-space:pre-wrap;">schtasks /Create /TN "Workflow OneDrive" /SC MINUTE /MO 5 /RU SYSTEM /TR "\"<?php echo $e($phpExe); ?>\" \"<?php echo $e(str_replace('\\', '/', __DIR__)); ?>/onedrive_worker.php\""</pre>
    </div>
  </div>
</div>
<?php echo scripts(); ?>
<?php if ($device) { ?>
<script>
(function () {
  var fd = function () { var f = new FormData(); f.append('token', <?php echo json_encode($token); ?>); f.append('action', 'poll'); return f; };
  function poll() {
    fetch('onedrive_settings.php', { method: 'POST', body: fd(), credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (j.ok && j.done) { location.href = 'onedrive_settings.php'; }
      else if (j.ok) { setTimeout(poll, <?php echo (int)$device['wait'] * 1000 + 1000; ?>); }
      else { document.getElementById('od-wait').textContent = j.error; document.getElementById('od-wait').className = 'od-bad'; }
    }).catch(function () { setTimeout(poll, 8000); });
  }
  setTimeout(poll, <?php echo (int)$device['wait'] * 1000; ?>);
})();
</script>
<?php } ?>
<?php echo footer(); ?>
</body>
</html>
