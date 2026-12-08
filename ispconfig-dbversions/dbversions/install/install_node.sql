-- Einstellungen der Container-Datenbanken (pro Datenbank). Über das Datalog an alle Server repliziert.
CREATE TABLE IF NOT EXISTS `dbversions_database` (
  `dbv_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `database_id` int(11) unsigned NOT NULL DEFAULT 0,
  `host_port` int(11) unsigned NOT NULL DEFAULT 0,
  `memory_limit` int(11) unsigned NOT NULL DEFAULT 1024,
  `ssl_enforce` enum('n','y') NOT NULL DEFAULT 'n',
  `timezone` varchar(64) NOT NULL DEFAULT 'Europe/Berlin',
  `update_schedule` varchar(16) NOT NULL DEFAULT 'never',
  `settings` text,
  PRIMARY KEY (`dbv_id`),
  UNIQUE KEY `database_id` (`database_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `dbversions_userpw` (
  `userpw_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `database_user_id` int(11) unsigned NOT NULL DEFAULT 0,
  `database_user` varchar(64) NOT NULL DEFAULT '',
  `md5_hash` varchar(35) NOT NULL DEFAULT '',
  PRIMARY KEY (`userpw_id`),
  UNIQUE KEY `database_user_id` (`database_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
