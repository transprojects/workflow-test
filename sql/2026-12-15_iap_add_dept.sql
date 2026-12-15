-- IAP (adm_customer_master.id = 57): carry only Graphics (9) and PAG (10) into a new REV / FIN / PMC stage.
-- The automation download scripts read the same column, so this changes what they copy too.
-- Run once on the target database (deploying the code does not run SQL). Keep the output of the first SELECT: it is the undo information.
-- Values in the local test copy before the change: REV '1,2,9,10', FIN '1,2,5,9,10', PMC '1,2,9,10'.

SELECT id, stage, add_dept, skip_dept FROM ftp_customer_stage WHERE cust_id = 57;

UPDATE ftp_customer_stage SET add_dept = '9,10'
WHERE cust_id = 57 AND (stage LIKE 'REV%' OR stage LIKE 'FIN%' OR stage LIKE 'PMC%');

SELECT id, stage, add_dept, skip_dept FROM ftp_customer_stage WHERE cust_id = 57;
