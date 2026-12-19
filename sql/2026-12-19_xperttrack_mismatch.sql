-- Migration: Reports > "Xperttrack Mismatch" (xperttrack_mismatch_report.php), Reports > "Mismatch Email Schedule"
-- (xperttrack_mismatch_schedule.php) + combined scheduler xperttrack-workflow-mismatch-all.php.
-- Safe to run more than once. 1) tables, 2) menu items, 3) menu access for Portal Admin (1). Other roles: Users > Roles > Menu Access Permission.

-- 1) one row per mismatched article (open until the portal and Workflow agree again)
CREATE TABLE IF NOT EXISTS `inw_xperttrack_mismatch` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- one row per check
CREATE TABLE IF NOT EXISTS `inw_xperttrack_mismatch_run` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- one row (id 1): schedule and recipients, set on the schedule page (off until switched on there)
CREATE TABLE IF NOT EXISTS `inw_xperttrack_mismatch_schedule` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2) menu items under Reports (menu_id 7)
INSERT INTO wf_smenu (menu_id, smenu_type, smenu_order, smenu_item, smenu_title, smenu_class, smenu_link, smenu_link_demo, smenu_status, smenu_show)
SELECT 7, 'ADMIN', 20, 'Mismatch Email Schedule', 'Mismatch Email Schedule', '', 'xperttrack_mismatch_schedule.php', 'xperttrack_mismatch_schedule.php', 'Active', 1
 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM wf_smenu WHERE smenu_link = 'xperttrack_mismatch_schedule.php');

INSERT INTO wf_smenu (menu_id, smenu_type, smenu_order, smenu_item, smenu_title, smenu_class, smenu_link, smenu_link_demo, smenu_status, smenu_show)
SELECT 7, 'ADMIN', 19, 'Xperttrack Mismatch', 'Xperttrack Mismatch', '', 'xperttrack_mismatch_report.php', 'xperttrack_mismatch_report.php', 'Active', 1
 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM wf_smenu WHERE smenu_link = 'xperttrack_mismatch_report.php');

-- 3) role access for Portal Admin (1); log in again to see the menu
UPDATE user_role_master r
   SET r.smenu_id = CONCAT(r.smenu_id, ',', (SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'xperttrack_mismatch_report.php' LIMIT 1))
 WHERE r.user_role_id = 1
   AND NOT FIND_IN_SET((SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'xperttrack_mismatch_report.php' LIMIT 1), r.smenu_id);
UPDATE user_role_master r
   SET r.smenu_id = CONCAT(r.smenu_id, ',', (SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'xperttrack_mismatch_schedule.php' LIMIT 1))
 WHERE r.user_role_id = 1
   AND NOT FIND_IN_SET((SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'xperttrack_mismatch_schedule.php' LIMIT 1), r.smenu_id);
