-- File movement config: input type (Word / Latex / XML / PDF ...). Existing movements are all Word.
-- The pages also add this column themselves on first use (includes/mf_input_type.php); run this to do it up front.
ALTER TABLE `inw_move_files` ADD COLUMN `input_type` VARCHAR(50) NOT NULL DEFAULT 'Word' AFTER `dept_id`;
UPDATE `inw_move_files` SET `input_type` = 'Word';
