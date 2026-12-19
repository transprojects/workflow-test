-- Migration: move old stage folders to OneDrive. Pages: Settings > "OneDrive Settings" (onedrive_settings.php) and
-- Articles > "OneDrive Archive" (onedrive_archive.php). Safe to run more than once. Run after 2026-12-12_stage_cleanup.sql.

-- settings (tenant id, client id, expected account, root folder, default retention, remove local copy)
CREATE TABLE IF NOT EXISTS `inw_onedrive_setting` (
  `name` varchar(40) NOT NULL,
  `value` varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- every OneDrive account that was ever connected: old archives are restored from the account that holds them
CREATE TABLE IF NOT EXISTS `inw_onedrive_account` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `upn` varchar(150) NOT NULL,
  `display_name` varchar(150) DEFAULT NULL,
  `tenant_id` varchar(80) NOT NULL,
  `client_id` varchar(80) NOT NULL,
  `drive_id` varchar(120) DEFAULT NULL,
  `token_enc` text,
  `token_on` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `connected_by` varchar(100) DEFAULT NULL,
  `connected_on` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `upn` (`upn`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- file retention period per customer (Customer Master), counted per article from its final delivery; 2 years is the minimum
-- (MySQL has no ADD COLUMN IF NOT EXISTS, so the column is looked up first)
SET @wf_sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'adm_customer_master' AND COLUMN_NAME = 'retention_years') = 0,
  'ALTER TABLE `adm_customer_master` ADD COLUMN `retention_years` tinyint(4) NOT NULL DEFAULT 2',
  'SELECT 1');
PREPARE wf_stmt FROM @wf_sql;
EXECUTE wf_stmt;
DEALLOCATE PREPARE wf_stmt;

-- one row per stage folder sent to OneDrive: the queue, and the record of where the backup is
CREATE TABLE IF NOT EXISTS `inw_onedrive_archive` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `a_id` bigint(20) NOT NULL,
  `pub_id` varchar(150) NOT NULL,
  `cust_id` int(11) NOT NULL,
  `j_id` int(11) NOT NULL,
  `current_stage` varchar(25) NOT NULL,
  `stage_folder` varchar(25) NOT NULL,
  `copy_loc` char(1) NOT NULL,
  `local_path` varchar(600) NOT NULL,
  `account_id` int(11) DEFAULT NULL,
  `account_upn` varchar(150) DEFAULT NULL,
  `drive_folder` varchar(600) DEFAULT NULL,
  `file_name` varchar(300) DEFAULT NULL,
  `item_id` varchar(200) DEFAULT NULL,
  `file_count` int(11) NOT NULL DEFAULT 0,
  `size_bytes` bigint(20) NOT NULL DEFAULT 0,
  `zip_bytes` bigint(20) NOT NULL DEFAULT 0,
  `zip_hash` varchar(64) DEFAULT NULL,
  `status` varchar(20) NOT NULL,
  `local_removed` tinyint(1) NOT NULL DEFAULT 0,
  `message` varchar(500) DEFAULT NULL,
  `queued_by` varchar(100) DEFAULT NULL,
  `queued_on` datetime NOT NULL,
  `stored_on` datetime DEFAULT NULL,
  `retain_until` date DEFAULT NULL,
  `restore_by` varchar(100) DEFAULT NULL,
  `restored_on` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `a_id` (`a_id`),
  KEY `status` (`status`),
  KEY `local_path` (`local_path`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- history: every connect, upload, removal, restore and download
CREATE TABLE IF NOT EXISTS `inw_onedrive_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `archive_id` int(11) NOT NULL DEFAULT 0,
  `account_upn` varchar(150) DEFAULT NULL,
  `event` varchar(30) NOT NULL,
  `message` varchar(800) DEFAULT NULL,
  `done_by` varchar(100) DEFAULT NULL,
  `done_on` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `archive_id` (`archive_id`),
  KEY `done_on` (`done_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- menus: Settings (menu_id 5) and Articles (menu_id 9)
INSERT INTO wf_smenu (menu_id, smenu_type, smenu_order, smenu_item, smenu_title, smenu_class, smenu_link, smenu_link_demo, smenu_status, smenu_show)
SELECT 5, 'ADMIN', 19, 'OneDrive Settings', 'OneDrive Settings', '', 'onedrive_settings.php', 'onedrive_settings.php', 'Active', 1
 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM wf_smenu WHERE smenu_link = 'onedrive_settings.php');

INSERT INTO wf_smenu (menu_id, smenu_type, smenu_order, smenu_item, smenu_title, smenu_class, smenu_link, smenu_link_demo, smenu_status, smenu_show)
SELECT 9, 'ADMIN', 16, 'OneDrive Archive', 'OneDrive Archive', '', 'onedrive_archive.php', 'onedrive_archive.php', 'Active', 1
 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM wf_smenu WHERE smenu_link = 'onedrive_archive.php');

-- access for Portal Admin (1); log in again to see the menu. Other roles: Users > Roles > Menu Access Permission.
UPDATE user_role_master r
   SET r.smenu_id = CONCAT(r.smenu_id, ',', (SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'onedrive_settings.php' LIMIT 1))
 WHERE r.user_role_id = 1
   AND NOT FIND_IN_SET((SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'onedrive_settings.php' LIMIT 1), r.smenu_id);
UPDATE user_role_master r
   SET r.smenu_id = CONCAT(r.smenu_id, ',', (SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'onedrive_archive.php' LIMIT 1))
 WHERE r.user_role_id = 1
   AND NOT FIND_IN_SET((SELECT smenu_id FROM wf_smenu WHERE smenu_link = 'onedrive_archive.php' LIMIT 1), r.smenu_id);
