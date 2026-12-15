-- PeerJ (adm_customer_master.id = 33) has no rows in ftp_customer_stage, so REV / FIN booking cannot read its carry-over folders.
-- add_dept 9 = Graphics, 10 = PAG: only these folders move from the previous stage into the new one.
-- Run once on the target database (deploying the code does not run SQL).
INSERT INTO ftp_customer_stage (cust_id, stage, add_dept)
SELECT 33, s.stage, '9,10'
FROM (SELECT 'REV1,REV2,REV3,REV4,REV5,REV6,REV7,REV8,REV9,REV10' AS stage
      UNION ALL SELECT 'FIN1,FIN2,FIN3,FIN4,FIN5,FIN6,FIN7,FIN8,FIN9,FIN10') s
WHERE NOT EXISTS (SELECT 1 FROM ftp_customer_stage f WHERE f.cust_id = 33 AND FIND_IN_SET(SUBSTRING_INDEX(s.stage, ',', 1), f.stage));
