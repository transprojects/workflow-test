-- File movement config: optional files (moved when present, never required). Empty for every existing row.
-- The pages also add this column themselves on first use (includes/mf_optional.php); run this to do it up front.
ALTER TABLE `inw_move_files_dept_wise` ADD COLUMN `optional_files` VARCHAR(125) NOT NULL DEFAULT '' AFTER `move_files`;
