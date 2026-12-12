-- Migration: Articles > "Stage Folder Cleanup" (stage_cleanup.php) and Reports > "Folder Cleanup Log" (stage_cleanup_log.php).
-- Safe to run more than once. 1) log table, 2) menu items, 3) menu access for Portal Admin (1). Other roles: Users > Roles > Menu Access Permission.

-- 1) one row per stage folder (or per skipped article) of every dry run and delete
CREATE TABLE IF NOT EXISTS `inw_stage_cleanup_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch_id` varchar(32) NOT NULL,
  `mode` varchar(10) NOT NULL,
  `a_id` bigint(20) NOT NULL,
  `pub_id` varchar(150) DEFAULT NULL,
  `cust_id` int(11) DEFAULT NULL,
  `j_id` int(11) DEFAULT NULL,
  `current_stage` varchar(25) DEFAULT NULL,
  `stage_folder` varchar(25) DEFAULT NULL,
  `folder_path` varchar(600) DEFAULT NULL,
  `file_count` int(11) NOT NULL DEFAULT 0,
  `size_bytes` bigint(20) NOT NULL DEFAULT 0,
  `result` varchar(20) NOT NULL,
  `message` varchar(300) DEFAULT NULL,
  `done_by` varchar(100) DEFAULT NULL,
  `done_on` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `batch_id` (`batch_id`),
  KEY `a_id` (`a_id`),
  KEY `done_on` (`done_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2) menu item under Articles (menu_id 9)
INSERT INTO wf_smenu (menu_id, smenu_type, smenu_order, smenu_item, smenu_title, smenu_class, smenu_link, smenu_link_demo, smenu_status, smenu_show)
SELECT 9, 'ADMIN', 15, 'Stage Folder Cleanup', 'Stage Folder Cleanup', '', 'stage_cleanup.php', 'stage_cleanup.php', 'Active', 1
 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM wf_smenu WHERE smenu_link = 'stage_cleanup.php');

-- report menu item under Reports (menu_id 7)
INSERT INTO wf_smenu (menu_id, smenu_type, smenu_order, smenu_item, smenu_title, smenu_class, smenu_link, smenu_link_demo, smenu_status, smenu_show)
SELECT 7, 'ADMIN', 18, 'Folder Cleanup Log', 'Folder Cleanup Log', '', 'stage_cleanup_log.php', 'stage_cleanup_log.php', 'Active', 1
 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM wf_smenu WHERE smenu_link = 'stage_cleanup_log.php');

-- 3) role access for Portal Admin (1); log in again to see the menu
UPDATE user_role_master r
   SET r.smenu_id = CONCAT(r.smenu_id, ',', (SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'stage_cleanup.php' LIMIT 1))
 WHERE r.user_role_id = 1
   AND NOT FIND_IN_SET((SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'stage_cleanup.php' LIMIT 1), r.smenu_id);
UPDATE user_role_master r
   SET r.smenu_id = CONCAT(r.smenu_id, ',', (SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'stage_cleanup_log.php' LIMIT 1))
 WHERE r.user_role_id = 1
   AND NOT FIND_IN_SET((SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'stage_cleanup_log.php' LIMIT 1), r.smenu_id);
