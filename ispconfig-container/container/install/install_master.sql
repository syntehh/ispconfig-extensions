-- ISPConfig extension "container" - master scope
-- Runs only where the master database is local.

-- Per server settings, edited by the admin in the panel, read by the servers.
CREATE TABLE IF NOT EXISTS `container_server` (
  `container_server_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `docker_binary` varchar(255) NOT NULL DEFAULT '/usr/bin/docker',
  `bind_ip` varchar(45) NOT NULL DEFAULT '127.0.0.1',
  `port_min` int(11) unsigned NOT NULL DEFAULT 20000,
  `port_max` int(11) unsigned NOT NULL DEFAULT 29999,
  `pids_limit` int(11) unsigned NOT NULL DEFAULT 512,
  `log_max_size` varchar(10) NOT NULL DEFAULT '10m',
  `allow_image_user` enum('n','y') NOT NULL DEFAULT 'n',
  `allow_host_gateway` enum('n','y') NOT NULL DEFAULT 'n',
  `active` enum('n','y') NOT NULL DEFAULT 'y',
  PRIMARY KEY (`container_server_id`),
  UNIQUE KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Private registries of a client. Read by the servers when they pull an image.
CREATE TABLE IF NOT EXISTS `container_registry` (
  `registry_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `name` varchar(64) NOT NULL DEFAULT '',
  `registry_host` varchar(255) NOT NULL DEFAULT '',
  `username` varchar(255) NOT NULL DEFAULT '',
  `password` varchar(1024) NOT NULL DEFAULT '',
  `active` enum('n','y') NOT NULL DEFAULT 'y',
  PRIMARY KEY (`registry_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Runtime state written by the servers, shown in the panel.
CREATE TABLE IF NOT EXISTS `container_status` (
  `container_id` int(11) unsigned NOT NULL,
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `docker_id` varchar(64) NOT NULL DEFAULT '',
  `state` varchar(20) NOT NULL DEFAULT 'pending',
  `health` varchar(20) NOT NULL DEFAULT '',
  `status_text` varchar(255) NOT NULL DEFAULT '',
  `image_id` varchar(128) NOT NULL DEFAULT '',
  `started_at` varchar(40) NOT NULL DEFAULT '',
  `cpu_percent` decimal(8,2) NOT NULL DEFAULT 0,
  `mem_usage` bigint(20) unsigned NOT NULL DEFAULT 0,
  `mem_limit` bigint(20) unsigned NOT NULL DEFAULT 0,
  `net_rx` bigint(20) unsigned NOT NULL DEFAULT 0,
  `net_tx` bigint(20) unsigned NOT NULL DEFAULT 0,
  `blk_read` bigint(20) unsigned NOT NULL DEFAULT 0,
  `blk_write` bigint(20) unsigned NOT NULL DEFAULT 0,
  `pids` int(11) unsigned NOT NULL DEFAULT 0,
  `user_stopped` enum('n','y') NOT NULL DEFAULT 'n',
  `last_action` varchar(32) NOT NULL DEFAULT '',
  `last_action_ts` int(11) unsigned NOT NULL DEFAULT 0,
  `last_error` text,
  `log_tail` mediumtext,
  `log_updated` int(11) unsigned NOT NULL DEFAULT 0,
  `log_watch_until` int(11) unsigned NOT NULL DEFAULT 0,
  `updated` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`container_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `container_deployment_status` (
  `deployment_id` int(11) unsigned NOT NULL,
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `state` varchar(20) NOT NULL DEFAULT 'pending',
  `services` mediumtext,
  `effective_compose` mediumtext,
  `history` mediumtext,
  `backups` mediumtext,
  `user_stopped` enum('n','y') NOT NULL DEFAULT 'n',
  `last_action` varchar(32) NOT NULL DEFAULT '',
  `last_action_ts` int(11) unsigned NOT NULL DEFAULT 0,
  `last_update_ts` int(11) unsigned NOT NULL DEFAULT 0,
  `last_error` text,
  `log_tail` mediumtext,
  `log_updated` int(11) unsigned NOT NULL DEFAULT 0,
  `log_watch_until` int(11) unsigned NOT NULL DEFAULT 0,
  `updated` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`deployment_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_container_deployment` int(11) NOT NULL DEFAULT '0';
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_container_deployment` int(11) NOT NULL DEFAULT '0';

-- Client / reseller / client template limits (rendered by the core limit registry)
ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_container` int(11) NOT NULL DEFAULT '0';
ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_container_ram` int(11) NOT NULL DEFAULT '1024';
ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_container_cpu` int(11) NOT NULL DEFAULT '100';
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_container` int(11) NOT NULL DEFAULT '0';
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_container_ram` int(11) NOT NULL DEFAULT '1024';
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_container_cpu` int(11) NOT NULL DEFAULT '100';

-- Enable the panel module for the admin users
UPDATE `sys_user` SET `modules` = CONCAT(`modules`, ',container') WHERE `typ` = 'admin' AND NOT FIND_IN_SET('container', `modules`);
-- ... and for clients that already have a container limit (reinstall)
UPDATE `sys_user` u JOIN `client` c ON u.`client_id` = c.`client_id` SET u.`modules` = CONCAT(u.`modules`, ',container') WHERE u.`client_id` > 0 AND (c.`limit_container` != 0 OR c.`limit_container_deployment` != 0) AND NOT FIND_IN_SET('container', u.`modules`);
