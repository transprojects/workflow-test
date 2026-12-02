-- Stage file move log: one row per file moved by the FTP download scripts
-- (python revises_final_download.py, per customer) from the previous stage folder to the new stage folder.
-- Safe to run more than once. The page ftp_stage_move_log.php and the python scripts also create it if missing.

CREATE TABLE IF NOT EXISTS `ftp_stage_file_move_log` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `batch_id` CHAR(32) NOT NULL,
  `customer_code` VARCHAR(20) NOT NULL,
  `article_id` VARCHAR(100) NOT NULL,
  `workflow_id` INT NULL,
  `from_stage` VARCHAR(20) NULL,
  `to_stage` VARCHAR(20) NULL,
  `department_folder` VARCHAR(255) NULL,
  `file_name` VARCHAR(500) NOT NULL,
  `file_size` BIGINT NULL,
  `result` ENUM('Moved','Failed') NOT NULL,
  `reason` VARCHAR(1000) NULL,
  `source_path` VARCHAR(1000) NULL,
  `dest_path` VARCHAR(1000) NULL,
  `moved_on` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_batch` (`batch_id`),
  KEY `idx_article` (`article_id`),
  KEY `idx_moved_on` (`moved_on`),
  KEY `idx_customer` (`customer_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
