<?php include "includes/includes.php";
/* Book a PMC round (PMC<n>) for an article under client review - /pmcarticles/<id>. Page, validation, file move and the booking e-mail: booking_lib.php */
require_once __DIR__.'/booking_lib.php';
$o = bk_run('PMC');
include __DIR__.'/booking_page.php';
