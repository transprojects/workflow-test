<?php
/**
 * Xperttrack vs Internal Workflow mismatch: one check for every client portal.
 *
 * Mismatch = the client portal still shows the article with TRANSFORMA (stage_with),
 * while the Workflow already has it in "Client Review".
 *
 * Used by xperttrack-workflow-mismatch-all.php (scheduler), xperttrack_mismatch_report.php and
 * xperttrack_mismatch_schedule.php (Reports menu).
 * Tables: sql/2026-12-19_xperttrack_mismatch.sql
 */
if (!defined('GODADDY_DB_IP')) { include_once __DIR__ . '/../global_ip_config_godaddy.php'; }

const XM_MAIL_TO = 'marimuthu@transforma.in';   // used until recipients are saved on the schedule page
const XM_MAIL_SETTING_ID = 1;                   // email_settings row the email is sent from (address, name, password, server)
const XM_LIVE_URL = 'http://103.66.12.3:8010/workflow-new/';   // same address the other workflow emails link to
const XM_EVERY_4H = '00:00,04:00,08:00,12:00,16:00,20:00';   // starting schedule, and the "Every 4 hours" button
const XM_GRACE_MIN = 60;                        // a scheduled time missed by more than this is skipped

/** Report link put in the email. conn.php's BASE_URL is localhost, which recipients cannot open. */
function xm_report_url()
{
    $base = defined('BASE_URL') && stripos(BASE_URL, '//localhost') === false ? BASE_URL : XM_LIVE_URL;
    return $base . 'xperttrack_mismatch_report.php';
}

/**
 * Client portals. cust_id = the ftp_credentials row that holds the portal database login (no login is kept in the code).
 * skip_stage = workflow stages that are not counted as a mismatch for that portal.
 */
function xm_portals()
{
    return array(
        'TSP'     => array('cust_id' => 42, 'skip_stage' => 'ISSC'),
        'IAP'     => array('cust_id' => 57),
        'ACG'     => array('cust_id' => 77),
        'EOS'     => array('cust_id' => 66),
        'GlemPub' => array('cust_id' => 68),
    );
}

/** The portal's ftp_credentials row that has a database login, or null. */
function xm_login_row($db, $cust_id)
{
    $r = $db->query("SELECT db_host, db_username, db_password, db_name FROM ftp_credentials
        WHERE cust_id = " . (int) $cust_id . " AND status = 'Active' AND db_name <> '' AND db_username <> ''
        ORDER BY (config_type = 'ftp') DESC, id LIMIT 1");
    return $r ? $r->fetch_assoc() : null;
}

/** Database login of one portal. Throws when it is missing, or is another portal's database. */
function xm_login($db, $name)
{
    $portals = xm_portals();
    $row = xm_login_row($db, $portals[$name]['cust_id']);
    if (!$row) {
        throw new Exception('Login not set up: ftp_credentials has no Active row with database details for customer id ' . $portals[$name]['cust_id']);
    }
    /* a copied row would report one portal's articles twice, so the database must not be that of a portal listed before */
    foreach ($portals as $other => $p) {
        if ($other === $name) { break; }
        $o = xm_login_row($db, $p['cust_id']);
        if ($o && strcasecmp($o['db_name'], $row['db_name']) === 0) {
            throw new Exception('Login not set up: the ftp_credentials row of customer id ' . $portals[$name]['cust_id'] . ' points to the ' . $other . ' database');
        }
    }
    return array('host' => $row['db_host'] !== '' && $row['db_host'] !== null ? $row['db_host'] : GODADDY_DB_IP,
        'user' => $row['db_username'], 'pass' => (string) $row['db_password'], 'db' => $row['db_name']);
}

/** user_name of the logged-in user whose role has the menu item $page, or '' (role read from the database, not the cookie). */
function xm_user($db, $page, $logged_in)
{
    if (!$logged_in || empty($_COOKIE['staff_login'])) { return ''; }
    $r = $db->query("SELECT u.user_name FROM users u JOIN user_role_master r ON r.user_role_id = u.user_level
        JOIN wf_smenu s ON s.smenu_link = '" . $db->real_escape_string($page) . "' AND FIND_IN_SET(s.smenu_id, r.smenu_id)
        WHERE u.user_name = '" . $db->real_escape_string($_COOKIE['staff_login']) . "' LIMIT 1");
    return $r && ($u = $r->fetch_assoc()) ? $u['user_name'] : '';
}

function xm_ensure_tables($db)
{
    $db->query("CREATE TABLE IF NOT EXISTS `inw_xperttrack_mismatch` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `portal` varchar(20) NOT NULL,
        `pub_id` varchar(150) NOT NULL,
        `a_id` bigint(20) NOT NULL,
        `cust_name` varchar(150) DEFAULT NULL,
        `j_code` varchar(50) DEFAULT NULL,
        `wf_stage` varchar(50) DEFAULT NULL,
        `wf_status` varchar(50) DEFAULT NULL,
        `portal_stage` varchar(50) DEFAULT NULL,
        `dispatched_on` datetime DEFAULT NULL,
        `first_seen` datetime NOT NULL,
        `last_seen` datetime NOT NULL,
        `resolved_on` datetime DEFAULT NULL,
        `seen_count` int(11) NOT NULL DEFAULT 1,
        PRIMARY KEY (`id`),
        KEY `portal_open` (`portal`, `resolved_on`),
        KEY `pub_id` (`pub_id`),
        KEY `first_seen` (`first_seen`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS `inw_xperttrack_mismatch_run` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `run_on` datetime NOT NULL,
        `run_by` varchar(100) DEFAULT NULL,
        `total` int(11) NOT NULL DEFAULT 0,
        `new_count` int(11) NOT NULL DEFAULT 0,
        `resolved_count` int(11) NOT NULL DEFAULT 0,
        `failed_count` int(11) NOT NULL DEFAULT 0,
        `portal_result` text DEFAULT NULL,
        `mail_status` varchar(500) DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `run_on` (`run_on`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    /* one row (id 1): the schedule and recipients set on the schedule page */
    $db->query("CREATE TABLE IF NOT EXISTS `inw_xperttrack_mismatch_schedule` (
        `id` int(11) NOT NULL,
        `enabled` tinyint(1) NOT NULL DEFAULT 0,
        `run_days` varchar(20) NOT NULL DEFAULT '1,2,3,4,5,6',
        `run_times` varchar(200) NOT NULL DEFAULT '10:00',
        `portals` varchar(100) NOT NULL DEFAULT '',
        `send_always` tinyint(1) NOT NULL DEFAULT 0,
        `mail_to` varchar(1000) NOT NULL DEFAULT '',
        `mail_cc` varchar(1000) NOT NULL DEFAULT '',
        `mail_bcc` varchar(1000) NOT NULL DEFAULT '',
        `last_slot` datetime DEFAULT NULL,
        `last_tick` datetime DEFAULT NULL,
        `updated_by` varchar(100) DEFAULT NULL,
        `updated_on` datetime DEFAULT NULL,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* ======================= schedule ======================= */

/** The saved schedule; days / times / portals come back as arrays. */
function xm_schedule($db)
{
    xm_ensure_tables($db);
    $db->query("INSERT IGNORE INTO inw_xperttrack_mismatch_schedule (id, run_times, portals, mail_to) VALUES (1, '" . XM_EVERY_4H . "', '"
        . $db->real_escape_string(implode(',', array_keys(xm_portals()))) . "', '" . $db->real_escape_string(XM_MAIL_TO) . "')");
    $s = $db->query("SELECT * FROM inw_xperttrack_mismatch_schedule WHERE id = 1")->fetch_assoc();
    $s['enabled'] = (int) $s['enabled'];
    $s['send_always'] = (int) $s['send_always'];
    $s['days'] = array_map('intval', array_filter(explode(',', $s['run_days'])));
    $s['times'] = array_values(array_filter(explode(',', $s['run_times'])));
    $s['portals'] = array_values(array_intersect(array_keys(xm_portals()), explode(',', $s['portals'])));
    return $s;
}

/** Split a typed address list. Returns array(valid, invalid). */
function xm_emails($text)
{
    $good = $bad = array();
    foreach (preg_split('/[\s,;]+/', (string) $text, -1, PREG_SPLIT_NO_EMPTY) as $a) {
        if (filter_var($a, FILTER_VALIDATE_EMAIL)) { $good[strtolower($a)] = $a; } else { $bad[] = $a; }
    }
    return array(array_values($good), $bad);
}

/** Check the form and save it. Returns a list of errors (empty = saved). */
function xm_schedule_save($db, $in, $by)
{
    $list = function ($k) use ($in) { return isset($in[$k]) && is_array($in[$k]) ? $in[$k] : array(); };
    $text = function ($k) use ($in) { return isset($in[$k]) && !is_array($in[$k]) ? trim($in[$k]) : ''; };
    $err = array();

    $days = array_values(array_intersect(array(1, 2, 3, 4, 5, 6, 7), array_map('intval', $list('days'))));
    $times = array();
    foreach ($list('times') as $t) {
        if (is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) { $times[$t] = $t; }
    }
    sort($times);
    $portals = array_values(array_intersect(array_keys(xm_portals()), $list('portals')));
    $mail = array();
    foreach (array('mail_to' => 'To', 'mail_cc' => 'CC', 'mail_bcc' => 'BCC') as $k => $label) {
        list($good, $bad) = xm_emails($text($k));
        if ($bad) { $err[] = $label . ' has invalid address(es): ' . implode(', ', $bad); }
        $mail[$k] = implode(', ', $good);
        if (strlen($mail[$k]) > 1000) { $err[] = $label . ' list is too long.'; }
    }
    $enabled = empty($in['enabled']) ? 0 : 1;
    if ($mail['mail_to'] === '') { $err[] = 'Enter at least one "To" address.'; }
    if (!$portals) { $err[] = 'Select at least one portal.'; }
    if ($enabled && !$days) { $err[] = 'Select at least one day.'; }
    if ($enabled && !$times) { $err[] = 'Add at least one time.'; }
    if (count($times) > 24) { $err[] = 'Use 24 times a day at most.'; }
    if ($err) { return $err; }

    xm_schedule($db);
    $e = function ($v) use ($db) { return "'" . $db->real_escape_string((string) $v) . "'"; };
    /* last_slot = now: a time that already passed today does not fire because of this save */
    $now = date('Y-m-d H:i:s');
    $ok = $db->query("UPDATE inw_xperttrack_mismatch_schedule SET enabled = " . $enabled . ", run_days = " . $e(implode(',', $days))
        . ", run_times = " . $e(implode(',', $times)) . ", portals = " . $e(implode(',', $portals))
        . ", send_always = " . (empty($in['send_always']) ? 0 : 1) . ", mail_to = " . $e($mail['mail_to'])
        . ", mail_cc = " . $e($mail['mail_cc']) . ", mail_bcc = " . $e($mail['mail_bcc'])
        . ", last_slot = " . $e($now) . ", updated_by = " . $e($by) . ", updated_on = " . $e($now) . " WHERE id = 1");
    return $ok ? array() : array('Could not save: ' . $db->error);
}

/** The scheduled time (timestamp) that should run now, or 0. */
function xm_due_slot($s, $now)
{
    if (!$s['enabled']) { return 0; }
    $last = $s['last_slot'] ? strtotime($s['last_slot']) : 0;
    $due = 0;
    foreach (array(strtotime('yesterday', $now), strtotime('today', $now)) as $day) {
        if (!in_array((int) date('N', $day), $s['days'], true)) { continue; }
        foreach ($s['times'] as $t) {
            $slot = strtotime(date('Y-m-d', $day) . ' ' . $t);
            if ($slot <= $now && $now - $slot <= XM_GRACE_MIN * 60 && $slot > $last && $slot > $due) { $due = $slot; }
        }
    }
    return $due;
}

/** Next scheduled time after $now (timestamp), or 0 when the schedule is off. */
function xm_next_run($s, $now)
{
    if (!$s['enabled']) { return 0; }
    for ($i = 0; $i <= 7; $i++) {
        $day = strtotime('today +' . $i . ' day', $now);
        if (!in_array((int) date('N', $day), $s['days'], true)) { continue; }
        foreach ($s['times'] as $t) {
            $slot = strtotime(date('Y-m-d', $day) . ' ' . $t);
            if ($slot > $now) { return $slot; }
        }
    }
    return 0;
}

/**
 * Called by the scheduled task every few minutes: runs the check when a saved time is due.
 * Returns the run result, or null when there is nothing to do.
 */
function xm_tick($db, $report_url)
{
    $s = xm_schedule($db);
    $now = time();
    $db->query("UPDATE inw_xperttrack_mismatch_schedule SET last_tick = '" . date('Y-m-d H:i:s', $now) . "' WHERE id = 1");
    $slot = xm_due_slot($s, $now);
    if (!$slot) { return null; }
    /* claim the time first, so two overlapping ticks cannot send twice */
    $at = date('Y-m-d H:i:s', $slot);
    $db->query("UPDATE inw_xperttrack_mismatch_schedule SET last_slot = '$at' WHERE id = 1 AND (last_slot IS NULL OR last_slot < '$at')");
    if ($db->affected_rows < 1) { return null; }
    $res = xm_run($db, 'Scheduled', $s['send_always'] ? 'always' : true, $report_url, $s['portals']);
    if ($res['busy']) {   // a manual check is running: give the time back, the next tick tries again
        $old = $s['last_slot'] ? "'" . $db->real_escape_string($s['last_slot']) . "'" : 'NULL';
        $db->query("UPDATE inw_xperttrack_mismatch_schedule SET last_slot = $old WHERE id = 1");
    }
    return $res;
}

/* ======================= check ======================= */

/** Articles the portal says are with Transforma: array(UPPER(pub_id) => portal stage). Throws when unreachable. */
function xm_portal_articles($p)
{
    $m = mysqli_init();
    $m->options(MYSQLI_OPT_CONNECT_TIMEOUT, 20);
    if (!@$m->real_connect($p['host'], $p['user'], $p['pass'], $p['db'])) {
        throw new Exception('Could not connect: ' . mysqli_connect_error());
    }
    $r = $m->query("SELECT pub_id, stage FROM inw_inward_dtl WHERE stage_with = 'TRANSFORMA'");
    if (!$r) {
        throw new Exception('Portal query failed: ' . $m->error);
    }
    $list = array();
    while ($x = $r->fetch_assoc()) {
        $id = trim((string) $x['pub_id']);
        if ($id !== '') { $list[strtoupper($id)] = trim((string) $x['stage']); }
    }
    $m->close();
    return $list;
}

/** The portal articles that the Workflow already has in Client Review. */
function xm_match($db, $p, $portal_list)
{
    $found = array();
    foreach (array_chunk(array_keys($portal_list), 500) as $chunk) {
        $in = array();
        foreach ($chunk as $id) { $in[] = "'" . $db->real_escape_string((string) $id) . "'"; }
        $skip = empty($p['skip_stage']) ? '' : " AND a.stage NOT LIKE '%" . $db->real_escape_string($p['skip_stage']) . "%'";
        $r = $db->query("SELECT a.id, a.pub_id, a.stage, a.status, c.cust_name, j.j_code,
                (SELECT MAX(h.sent_date) FROM inw_dispatch_history h WHERE h.a_id = a.id) AS sent_on
            FROM inw_inward_dtl a
            LEFT JOIN adm_customer_master c ON c.id = a.cust_id
            LEFT JOIN adm_journals j ON j.j_id = a.j_id
            WHERE a.pub_id IN (" . implode(',', $in) . ") AND a.status = 'Client Review'" . $skip . "
            ORDER BY a.pub_id");
        if (!$r) {
            throw new Exception('Workflow query failed: ' . $db->error);
        }
        while ($x = $r->fetch_assoc()) {
            $key = strtoupper(trim($x['pub_id']));
            $found[$key] = array(
                'a_id' => (int) $x['id'],
                'pub_id' => trim($x['pub_id']),
                'cust_name' => html_entity_decode((string) $x['cust_name'], ENT_QUOTES, 'UTF-8'),
                'j_code' => (string) $x['j_code'],
                'wf_stage' => trim((string) $x['stage']),
                'wf_status' => (string) $x['status'],
                'portal_stage' => isset($portal_list[$key]) ? $portal_list[$key] : '',
                'dispatched_on' => $x['sent_on'],
            );
        }
    }
    return $found;
}

/**
 * Save what one portal returned: new mismatches are added, known ones updated, the ones that are gone are closed.
 * Returns the rows with first_seen / is_new, and the number closed. Call only when the portal was read successfully.
 */
function xm_track($db, $portal, $found, $now)
{
    $e = function ($v) use ($db) { return $v === null || $v === '' ? 'NULL' : "'" . $db->real_escape_string((string) $v) . "'"; };
    $q = function ($sql) use ($db) {
        $r = $db->query($sql);
        if (!$r) { throw new Exception('Could not save tracking: ' . $db->error); }
        return $r;
    };
    $open = array();
    $r = $q("SELECT id, pub_id, first_seen FROM inw_xperttrack_mismatch WHERE portal = " . $e($portal) . " AND resolved_on IS NULL");
    while ($x = $r->fetch_assoc()) { $open[strtoupper($x['pub_id'])] = $x; }

    foreach ($found as $key => $row) {
        $set = "a_id = " . (int) $row['a_id'] . ", cust_name = " . $e($row['cust_name']) . ", j_code = " . $e($row['j_code'])
            . ", wf_stage = " . $e($row['wf_stage']) . ", wf_status = " . $e($row['wf_status']) . ", portal_stage = " . $e($row['portal_stage'])
            . ", dispatched_on = " . $e($row['dispatched_on']) . ", last_seen = " . $e($now);
        if (isset($open[$key])) {
            $q("UPDATE inw_xperttrack_mismatch SET " . $set . ", seen_count = seen_count + 1 WHERE id = " . (int) $open[$key]['id']);
            $found[$key]['first_seen'] = $open[$key]['first_seen'];
            $found[$key]['is_new'] = false;
            unset($open[$key]);
        } else {
            $q("INSERT INTO inw_xperttrack_mismatch SET " . $set . ", portal = " . $e($portal) . ", pub_id = " . $e($row['pub_id']) . ", first_seen = " . $e($now));
            $found[$key]['first_seen'] = $now;
            $found[$key]['is_new'] = true;
        }
    }
    $gone = array();
    foreach ($open as $x) { $gone[] = (int) $x['id']; }
    if ($gone) {
        $q("UPDATE inw_xperttrack_mismatch SET resolved_on = " . $e($now) . " WHERE id IN (" . implode(',', $gone) . ")");
    }
    return array($found, count($gone));
}

/**
 * Check the portals, save the result and (optionally) send the one combined email.
 * $send_mail: false, true (only when there is a mismatch or a portal failed) or 'always'.
 * $only: a portal name or a list of them; empty = all.
 * A portal that cannot be read is reported as failed; its open records are left as they are.
 */
function xm_run($db, $run_by, $send_mail = true, $report_url = '', $only = array())
{
    $lock = fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xperttrack_mismatch.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return array('busy' => true);
    }
    xm_ensure_tables($db);
    $only = array_filter((array) $only);
    $now = date('Y-m-d H:i:s');
    $res = array('busy' => false, 'run_on' => $now, 'total' => 0, 'new' => 0, 'resolved' => 0, 'failed' => 0, 'portals' => array(), 'mail' => 'Not requested');

    foreach (xm_portals() as $name => $p) {
        if ($only && !in_array($name, $only, true)) { continue; }
        $one = array('ok' => true, 'error' => '', 'rows' => array(), 'resolved' => 0);
        try {
            $found = xm_match($db, $p, xm_portal_articles(xm_login($db, $name)));
            list($one['rows'], $one['resolved']) = xm_track($db, $name, $found, $now);
        } catch (Throwable $ex) {
            $one['ok'] = false;
            $one['error'] = $ex->getMessage();
            $res['failed']++;
        }
        $res['total'] += count($one['rows']);
        foreach ($one['rows'] as $row) { $res['new'] += $row['is_new'] ? 1 : 0; }
        $res['resolved'] += $one['resolved'];
        $res['portals'][$name] = $one;
    }

    if ($send_mail) {
        $res['mail'] = ($send_mail === 'always' || $res['total'] || $res['failed']) ? xm_send($db, $res, $report_url) : 'Not sent: no mismatch';
    }

    $summary = array();
    foreach ($res['portals'] as $name => $one) {
        $summary[$name] = array('ok' => $one['ok'], 'count' => count($one['rows']), 'error' => substr($one['error'], 0, 300));
    }
    $e = function ($v) use ($db) { return "'" . $db->real_escape_string((string) $v) . "'"; };
    $db->query("INSERT INTO inw_xperttrack_mismatch_run (run_on, run_by, total, new_count, resolved_count, failed_count, portal_result, mail_status) VALUES ("
        . $e($now) . ", " . $e($run_by) . ", " . (int) $res['total'] . ", " . (int) $res['new'] . ", " . (int) $res['resolved'] . ", " . (int) $res['failed']
        . ", " . $e(json_encode($summary)) . ", " . $e(substr($res['mail'], 0, 500)) . ")");

    flock($lock, LOCK_UN);
    fclose($lock);
    return $res;
}

/* ======================= preview data ======================= */

/** What the last saved checks say (no portal is contacted), in the same shape as xm_run. For preview and test email. */
function xm_snapshot($db, $only = array())
{
    xm_ensure_tables($db);
    $status = array();
    $at = '';
    $r = $db->query("SELECT run_on, portal_result FROM inw_xperttrack_mismatch_run ORDER BY id DESC LIMIT 100");
    while ($r && ($x = $r->fetch_assoc())) {
        if ($at === '') { $at = $x['run_on']; }
        $status += (array) json_decode($x['portal_result'], true);
    }
    $res = array('busy' => false, 'run_on' => $at ?: date('Y-m-d H:i:s'), 'total' => 0, 'new' => 0, 'resolved' => 0, 'failed' => 0, 'portals' => array(), 'mail' => '');
    foreach (array_keys(xm_portals()) as $name) {
        if ($only && !in_array($name, (array) $only, true)) { continue; }
        $ok = isset($status[$name]) && !empty($status[$name]['ok']);
        $one = array('ok' => $ok, 'error' => $ok ? '' : (isset($status[$name]) ? $status[$name]['error'] : 'Not checked yet'), 'rows' => array(), 'resolved' => 0);
        if ($ok) {
            $q = $db->query("SELECT * FROM inw_xperttrack_mismatch WHERE resolved_on IS NULL AND portal = '" . $db->real_escape_string($name) . "' ORDER BY pub_id");
            while ($q && ($row = $q->fetch_assoc())) {
                $row['is_new'] = $row['first_seen'] === $row['last_seen'];
                $res['new'] += $row['is_new'] ? 1 : 0;
                $one['rows'][] = $row;
            }
        } else {
            $res['failed']++;
        }
        $res['total'] += count($one['rows']);
        $res['portals'][$name] = $one;
    }
    return $res;
}

/** Made-up rows that show every part of the template. */
function xm_sample()
{
    $ago = function ($d) { return date('Y-m-d H:i:s', strtotime("-$d day")); };
    $row = function ($id, $j, $stage, $days, $new) use ($ago) {
        return array('pub_id' => $id, 'j_code' => $j, 'wf_stage' => $stage, 'portal_stage' => $stage, 'dispatched_on' => $ago($days), 'first_seen' => $ago($new ? 0 : $days), 'is_new' => $new);
    };
    $p = function ($rows, $ok = true) { return array('ok' => $ok, 'error' => $ok ? '' : 'Could not connect (sample)', 'rows' => $rows, 'resolved' => 0); };
    return array('busy' => false, 'run_on' => date('Y-m-d H:i:s'), 'total' => 3, 'new' => 1, 'resolved' => 2, 'failed' => 1, 'mail' => '', 'portals' => array(
        'TSP' => $p(array($row('TSP_IJG_TEST0005', 'IJG', 'FP', 12, false), $row('TSP_IJG_TEST0677', 'IJG', 'REV1', 4, false))),
        'IAP' => $p(array($row('IAP_SAMPLE_0001', 'JSTAGE', 'FIN1', 1, true))),
        'ACG' => $p(array()),
        'EOS' => $p(array()),
        'GlemPub' => $p(array(), false),
    ));
}

/* ======================= email ======================= */

function xm_subject($res)
{
    $what = $res['total'] ? $res['total'] . ' article' . ($res['total'] == 1 ? '' : 's') : ($res['failed'] ? 'no mismatch found' : 'all matched');
    if ($res['failed']) { $what .= ', ' . $res['failed'] . ' portal(s) not checked'; }
    $one = count($res['portals']) === 1 ? key($res['portals']) . ' ' : '';
    return $one . 'Xperttrack / Workflow Mismatch: ' . $what . ' - (Date: ' . date('d-m-Y H:i', strtotime($res['run_on'])) . ')';
}

/** Why a portal was not checked, in plain words. The database message (user name, IP) stays on the report page only. */
function xm_reason($error)
{
    if (stripos($error, 'login not set up') !== false) { return 'the portal database login is not set up correctly in ftp_credentials'; }
    if (stripos($error, 'access denied') !== false) { return 'the portal database does not allow access from this server'; }
    if (stripos($error, 'not checked yet') !== false) { return 'not checked yet'; }
    if (stripos($error, 'Workflow query') !== false || stripos($error, 'save tracking') !== false) { return 'the Workflow database returned an error'; }
    return 'the portal could not be reached';
}

/** Email body. Tables and inline styles only, so that Outlook shows it the same as a browser. */
function xm_email_html($res, $report_url = '')
{
    $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $font = "font-family:'Segoe UI',Arial,Helvetica,sans-serif;";
    $date = function ($v) { return $v ? date('d-M-Y', strtotime($v)) : '-'; };
    $run = strtotime($res['run_on']);
    $table = '<table width="100%" cellpadding="0" cellspacing="0" border="0"';
    $w = (int) floor(100 / max(1, count($res['portals'])));
    $total = (int) $res['total'];

    /* headline banner: one colour and one sentence for the whole result */
    if ($total) {
        list($bg, $fg, $big) = array('#fdecec', '#b83232', $total);
        $head = ($total == 1 ? 'article needs' : 'articles need') . ' attention';
    } elseif ($res['failed']) {
        list($bg, $fg, $big) = array('#fff4e0', '#8a5600', '!');
        $head = 'Some portals could not be checked';
    } else {
        list($bg, $fg, $big) = array('#e8f6ee', '#1a7a4a', '&#10003;');
        $head = 'All portals match the Workflow';
    }
    $facts = array();
    if ($res['new']) { $facts[] = (int) $res['new'] . ' new'; }
    if ($res['resolved']) { $facts[] = (int) $res['resolved'] . ' resolved since the last check'; }
    if ($res['failed']) { $facts[] = (int) $res['failed'] . ' portal(s) not checked'; }
    $banner = '<tr><td style="padding:0 24px;">' . $table . ' bgcolor="' . $bg . '" style="border-radius:10px;"><tr>'
        . '<td width="90" align="center" style="' . $font . 'font-size:38px;line-height:44px;font-weight:bold;color:' . $fg . ';padding:14px 0;">' . $big . '</td>'
        . '<td style="' . $font . 'padding:14px 16px 14px 0;"><div style="font-size:17px;font-weight:bold;color:' . $fg . ';">' . $head . '</div>'
        . '<div style="font-size:12px;color:#5b6776;">' . ($facts ? implode(' &middot; ', $facts) : 'Checked ' . count($res['portals']) . ' portal(s)') . '</div></td></tr></table></td></tr>';

    /* one count box per portal */
    $tiles = '';
    foreach ($res['portals'] as $name => $one) {
        $n = count($one['rows']);
        if (!$one['ok']) { $line = '#d98a06'; $fg = '#b06f00'; $val = '!'; $sub = 'Not checked'; }
        elseif ($n) { $line = '#d64545'; $fg = '#c63b3b'; $val = $n; $sub = 'Mismatch'; }
        else { $line = '#1e9e61'; $fg = '#1e8a55'; $val = '0'; $sub = 'Matched'; }
        $tiles .= '<td width="' . $w . '%" valign="top" style="padding:0 3px;">' . $table . ' bgcolor="#f7f9fc"><tr><td height="4" bgcolor="' . $line . '" style="font-size:0;line-height:0;">&nbsp;</td></tr>'
            . '<tr><td align="center" style="' . $font . 'padding:8px 2px 10px;">'
            . '<div style="font-size:12px;font-weight:bold;color:#14304a;">' . $h($name) . '</div>'
            . '<div style="font-size:22px;line-height:28px;font-weight:bold;color:' . $fg . ';">' . $val . '</div>'
            . '<div style="font-size:11px;color:#6b7785;">' . $sub . '</div></td></tr></table></td>';
    }

    $sections = '';
    $missed = array();   // reason => portal names, shown as one notice under the tables
    $th = function ($t, $align = 'left') use ($font) {
        return '<th align="' . $align . '" bgcolor="#eef3f8" style="' . $font . 'font-size:11px;color:#14304a;padding:7px 8px;border-bottom:1px solid #d5dee8;">' . $t . '</th>';
    };
    foreach ($res['portals'] as $name => $one) {
        if (!$one['ok']) {
            $missed[xm_reason($one['error'])][] = $name;
            continue;
        }
        if (!$one['rows']) { continue; }
        $list = array_values($one['rows']);
        usort($list, function ($a, $b) { return strcmp((string) $a['dispatched_on'], (string) $b['dispatched_on']); });   // longest waiting first
        $rows = '';
        foreach ($list as $i => $x) {
            $bg = ($i % 2) ? '#f9fbfd' : '#ffffff';
            $td = '<td bgcolor="' . $bg . '" style="' . $font . 'font-size:12.5px;color:#22303f;padding:8px;border-bottom:1px solid #e9edf2;">';
            $new = $x['is_new'] ? ' <span style="font-size:10px;font-weight:bold;color:#ffffff;background-color:#e8742a;">&nbsp;NEW&nbsp;</span>' : '';
            $days = $x['dispatched_on'] ? max(0, (int) floor(($run - strtotime($x['dispatched_on'])) / 86400)) : null;
            list($pill, $ink) = $days === null ? array('#eef1f5', '#6b7785') : ($days > 7 ? array('#fdecec', '#b83232') : ($days > 2 ? array('#fff4e0', '#8a5600') : array('#e8f6ee', '#1a7a4a')));
            $age = $days === null ? '-' : $days . ($days == 1 ? ' day' : ' days');
            $rows .= '<tr>' . $td . '<b style="color:#1b6ca8;">' . $h($x['pub_id']) . '</b>' . $new . '</td>'
                . $td . $h($x['j_code']) . '</td>'
                . $td . $h($x['wf_stage']) . '</td>'
                . $td . $h($x['portal_stage']) . '</td>'
                . $td . '<span style="white-space:nowrap;">' . $h($date($x['dispatched_on'])) . '</span></td>'
                . '<td align="right" bgcolor="' . $bg . '" style="' . $font . 'font-size:11.5px;padding:8px;border-bottom:1px solid #e9edf2;white-space:nowrap;"><span style="background-color:' . $pill . ';color:' . $ink . ';font-weight:bold;">&nbsp;' . $age . '&nbsp;</span></td></tr>';
        }
        $sections .= '<tr><td style="padding:18px 24px 0;">' . $table . '><tr>'
            . '<td bgcolor="#14304a" style="' . $font . 'font-size:14px;font-weight:bold;color:#ffffff;padding:8px 12px;">' . $h($name) . '</td>'
            . '<td bgcolor="#14304a" align="right" style="' . $font . 'font-size:12px;color:#b9c7d6;padding:8px 12px;">' . count($one['rows']) . ' article(s)</td></tr></table>'
            . $table . ' style="border-collapse:collapse;border:1px solid #e4e9ef;">'
            . '<tr>' . $th('Article ID') . $th('Journal') . $th('Workflow') . $th('Portal') . $th('Dispatched') . $th('Waiting', 'right') . '</tr>'
            . $rows . '</table></td></tr>';
    }
    if ($missed) {
        $lines = '';
        foreach ($missed as $why => $who) { $lines .= '<br><b>' . $h(implode(', ', $who)) . '</b> &ndash; ' . $h($why); }
        $sections .= '<tr><td style="padding:16px 24px 0;">' . $table . '><tr><td bgcolor="#fff4e0" style="' . $font . 'font-size:13px;line-height:21px;color:#7a4d00;padding:10px 14px;border-left:4px solid #d98a06;">'
            . 'Please verify these manually:' . $lines . '</td></tr></table></td></tr>';
    }

    $button = $report_url === '' ? '' : '<tr><td align="center" style="padding:22px 24px 0;"><table cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="#e8742a" style="padding:11px 26px;border-radius:8px;">'
        . '<a href="' . $h($report_url) . '" style="' . $font . 'font-size:13px;font-weight:bold;color:#ffffff;text-decoration:none;">Open mismatch report</a></td></tr></table></td></tr>';

    return '<div style="display:none;max-height:0;overflow:hidden;">' . ($total ? $total . ' ' . $head : $head) . '</div>'
        . $table . ' bgcolor="#eef1f5"><tr><td align="center" style="padding:20px 8px;">'
        . '<table width="760" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:760px;border:1px solid #e4e9ef;">'
        . '<tr><td bgcolor="#14304a" style="' . $font . 'padding:20px 24px;border-bottom:4px solid #e8742a;">'
        . '<div style="font-size:11px;letter-spacing:1px;color:#b9c7d6;">TRANSFORMA WORKFLOW</div>'
        . '<div style="font-size:21px;font-weight:bold;color:#ffffff;">Xperttrack &ndash; Workflow Mismatch</div>'
        . '<div style="font-size:12px;color:#b9c7d6;">' . $h(date('l, d-M-Y H:i', $run)) . '</div></td></tr>'
        . '<tr><td style="' . $font . 'font-size:13.5px;line-height:20px;color:#22303f;padding:18px 24px 14px;">Dear Team,<br><br>'
        . 'This compares articles in <b>Client Review</b> in the Internal Workflow with those the Xperttrack portals still show with <b>Transforma</b>.</td></tr>'
        . $banner
        . '<tr><td style="padding:14px 21px 0;">' . $table . '><tr>' . $tiles . '</tr></table></td></tr>'
        . $sections . $button
        . '<tr><td style="' . $font . 'font-size:13px;line-height:19px;color:#22303f;padding:22px 24px 18px;">Kind regards,<br>Transforma Tech Team</td></tr>'
        . '<tr><td bgcolor="#f7f9fc" style="' . $font . 'font-size:11px;color:#8a94a3;padding:10px 24px;border-top:1px solid #e4e9ef;">Automated message from the Workflow. Time and recipients are set in Reports &rsaquo; Mismatch Email Schedule.</td></tr>'
        . '</table></td></tr></table>';
}

/** Send with the saved recipients, or only to $test_to. Returns the text stored as mail_status. */
function xm_send($db, $res, $report_url, $test_to = '')
{
    $r = $db->query("SELECT * FROM email_settings WHERE id = " . (int) XM_MAIL_SETTING_ID);
    $es = $r ? $r->fetch_assoc() : null;
    if (!$es || empty($es['from_password'])) {
        return 'Failed: email_settings id ' . XM_MAIL_SETTING_ID . ' is missing or has no password';
    }
    $s = $test_to === '' ? xm_schedule($db) : array('mail_to' => $test_to, 'mail_cc' => '', 'mail_bcc' => '');
    list($to) = xm_emails($s['mail_to']);
    list($cc) = xm_emails($s['mail_cc']);
    list($bcc) = xm_emails($s['mail_bcc']);
    if (!$to) { return 'Failed: no recipient is set'; }

    include_once __DIR__ . '/../smtpmail/phpmailer/class.phpmailer.php';
    $mail = new PHPMailer();
    $mail->IsSMTP();
    $mail->CharSet = 'UTF-8';
    $mail->Host = $es['host'];
    $mail->SMTPAuth = true;
    $mail->Port = $es['port'];
    $mail->Username = $es['from_email'];
    $mail->Password = $es['from_password'];
    $mail->SMTPSecure = $es['secure'];
    $mail->From = $es['from_email'];
    $mail->FromName = $es['from_name'] ?: $es['from_email'];
    $mail->isHTML(true);
    $mail->Subject = ($test_to === '' ? '' : '[TEST] ') . xm_subject($res);
    $mail->Body = xm_email_html($res, $report_url);
    $alt = '';
    foreach ($res['portals'] as $name => $one) {
        $ids = array();
        foreach ($one['rows'] as $x) { $ids[] = $x['pub_id']; }
        $alt .= $name . ': ' . (!$one['ok'] ? 'could not be checked' : ($ids ? implode(', ', $ids) : 'no mismatch')) . "\r\n";
    }
    $mail->AltBody = $alt;
    foreach ($to as $a) { $mail->addAddress($a); }
    foreach ($cc as $a) { $mail->addCC($a); }
    foreach ($bcc as $a) { $mail->addBCC($a); }

    if (!$mail->Send()) { return 'Failed: ' . $mail->ErrorInfo; }
    return 'Sent to ' . implode(', ', $to) . (count($cc) + count($bcc) ? ' (+' . (count($cc) + count($bcc)) . ' cc/bcc)' : '');
}
