<?php
/**
 * Scheduler for the Xperttrack / Workflow mismatch email (TSP, IAP, ACG, EOS, GlemPub).
 *
 * The Windows task runs this EVERY 5 MINUTES (Mismatch-Report-Xperttrack.bat). It does nothing until a time saved
 * on Reports > "Mismatch Email Schedule" is due; days, times, portals and recipients are all set there.
 *
 *     php xperttrack-workflow-mismatch-all.php              (run only if a saved time is due)
 *     php xperttrack-workflow-mismatch-all.php --now        (check all portals and email now)
 *     php xperttrack-workflow-mismatch-all.php --no-mail    (check all portals now, no email)
 *
 * Opened in a browser, it goes to the report page instead.
 */
if (PHP_SAPI !== 'cli') {
    header('Location: xperttrack_mismatch_report.php');
    exit;
}

set_time_limit(0);
chdir(__DIR__);
include "includes/conn.php";
date_default_timezone_set('Asia/Kolkata');
include_once "includes/xperttrack_mismatch.php";

$url = xm_report_url();
$quiet = in_array('--no-mail', $argv, true);
if ($quiet || in_array('--now', $argv, true)) {
    $res = xm_run($db, 'Command line', !$quiet, $url);
} else {
    $res = xm_tick($db, $url);
    if ($res === null) { exit(0); }   // nothing due: print nothing, so the log stays small
}

if ($res['busy']) {
    echo "Another check is still running.\n";
    exit(1);
}
foreach ($res['portals'] as $name => $one) {
    echo str_pad($name, 8) . ($one['ok'] ? count($one['rows']) . " mismatch(es)" : "NOT CHECKED - " . $one['error']) . "\n";
    foreach ($one['rows'] as $x) {
        echo "         " . $x['pub_id'] . "\n";
    }
}
echo date('Y-m-d H:i:s') . " - total " . $res['total'] . ", new " . $res['new'] . ", resolved " . $res['resolved'] . ". Email: " . $res['mail'] . "\n";
