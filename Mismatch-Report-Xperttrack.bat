@echo off
cd C:\LAMP\Apache\htdocs\workflow-new

:: Run this task EVERY 5 MINUTES. It only sends when a time saved in Reports > Mismatch Email Schedule is due.
php xperttrack-workflow-mismatch-all.php >> C:\LAMP\Apache\htdocs\workflow-new\cron_log.txt 2>&1
