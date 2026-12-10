-- Reports > Archive Data (archive-list.php, route /archivelist)
-- Run once on the main database (not workflow_archive).

INSERT INTO wf_smenu (menu_id, smenu_type, smenu_order, smenu_item, smenu_title, smenu_class, smenu_link, smenu_link_demo, smenu_status, smenu_show)
VALUES (7, 'ADMIN', 16, 'Archive Data', 'Archive Data', '', 'archivelist', 'archivelist', 'Active', 1);

SET @sm := LAST_INSERT_ID();

-- Give the menu to roles: edit the id list as needed (1 = Portal Admin, 15 = Super Admin, 17 = ...).
UPDATE user_role_master
SET menu_id  = IF(FIND_IN_SET('7', menu_id), menu_id, CONCAT_WS(',', NULLIF(menu_id, ''), '7')),
    smenu_id = IF(FIND_IN_SET(@sm, smenu_id), smenu_id, CONCAT_WS(',', NULLIF(smenu_id, ''), @sm))
WHERE user_role_id IN (1, 15, 17);

-- Users see the new menu item after they log out and back in.
