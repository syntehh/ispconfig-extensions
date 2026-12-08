DROP TABLE IF EXISTS `container_status`;
DROP TABLE IF EXISTS `container_deployment_status`;
DROP TABLE IF EXISTS `container_registry`;
DROP TABLE IF EXISTS `container_server`;
-- The limit columns on client / client_template are kept on purpose: the core
-- ignores them once the limits.d file is gone, and a reinstall keeps the values.
UPDATE `sys_user` SET `modules` = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', `modules`, ','), ',container,', ',')) WHERE FIND_IN_SET('container', `modules`);
UPDATE `sys_user` SET `startmodule` = 'dashboard' WHERE `startmodule` = 'container';
