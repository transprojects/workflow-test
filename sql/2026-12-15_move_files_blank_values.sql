-- Movement boxes that hold only spaces / line breaks / "|" look empty on screen but count as an entry, and can create an
-- empty destination folder (seen on the test server: TSP rows for FXML, XML, Delivery, Proofing). This sets them to ''.
-- The rows themselves are kept: every department has a row, and the screens need it to edit that destination.
-- Run once on the target database (deploying the code does not run SQL).

SELECT f_id, mf_id, stage, dept_id, CONCAT('[', IFNULL(move_files,''), ']') AS files, CONCAT('[', IFNULL(move_folders,''), ']') AS folders
FROM inw_move_files_dept_wise
WHERE (move_files <> '' OR move_files LIKE ' %') AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(move_files, ' ', ''), '\t', ''), '\r', ''), '\n', ''), '|', '') = ''
   OR (move_folders <> '' OR move_folders LIKE ' %') AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(move_folders, ' ', ''), '\t', ''), '\r', ''), '\n', ''), '|', '') = '';

UPDATE inw_move_files_dept_wise SET move_files = ''
WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(move_files, ' ', ''), '\t', ''), '\r', ''), '\n', ''), '|', '') = '' AND LENGTH(move_files) > 0;

UPDATE inw_move_files_dept_wise SET move_folders = ''
WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(move_folders, ' ', ''), '\t', ''), '\r', ''), '\n', ''), '|', '') = '' AND LENGTH(move_folders) > 0;
