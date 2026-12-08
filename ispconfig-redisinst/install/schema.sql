-- redisinst: Redis instances per website - table schema
--
-- NOT named install_node.sql on purpose: the core extension framework runs those
-- files as the ISPConfig database user, which only has SELECT/INSERT/UPDATE/DELETE
-- on a standard installation. install/installer.php runs this file with the MySQL
-- root credentials instead, on every server (slaves replicate the datalog into
-- their local copy of the table).

CREATE TABLE IF NOT EXISTS `redisinst_instance` (
  `instance_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT '0',
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT '0',
  `sys_perm_user` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `server_id` int(11) unsigned NOT NULL DEFAULT '0',
  `parent_domain_id` int(11) unsigned NOT NULL DEFAULT '0',
  `description` varchar(64) NOT NULL DEFAULT '',
  `password` varchar(64) NOT NULL DEFAULT '',
  `maxmemory` int(11) unsigned NOT NULL DEFAULT '64',
  `db_count` int(11) unsigned NOT NULL DEFAULT '4',
  `maxmemory_policy` varchar(32) NOT NULL DEFAULT 'allkeys-lru',
  `persistence` varchar(8) NOT NULL DEFAULT 'none',
  `socket_path` varchar(255) NOT NULL DEFAULT '',
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `status_msg` varchar(255) NOT NULL DEFAULT '',
  `memory_used_mb` int(11) unsigned NOT NULL DEFAULT '0',
  `status_updated` datetime DEFAULT NULL,
  `active` enum('n','y') NOT NULL DEFAULT 'y',
  PRIMARY KEY (`instance_id`),
  KEY `server_id` (`server_id`),
  KEY `parent_domain_id` (`parent_domain_id`),
  KEY `sys_groupid` (`sys_groupid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
