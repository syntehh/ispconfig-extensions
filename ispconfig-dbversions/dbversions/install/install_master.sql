-- Server-Einstellungen (Admin) und vom Server gemeldete Werte
CREATE TABLE IF NOT EXISTS `dbversions_server` (
  `server_id` int(11) unsigned NOT NULL,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 1,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 1,
  `sys_perm_user` varchar(5) NOT NULL DEFAULT 'riud',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT 'riud',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `enabled` enum('n','y') NOT NULL DEFAULT 'n',
  `versions` text,
  `port_min` int(11) unsigned NOT NULL DEFAULT 33000,
  `port_max` int(11) unsigned NOT NULL DEFAULT 33999,
  `bind_ip` varchar(45) NOT NULL DEFAULT '127.0.0.1',
  `remote_enabled` enum('n','y') NOT NULL DEFAULT 'y',
  `remote_ip` varchar(45) NOT NULL DEFAULT '',
  `firewall` enum('n','y') NOT NULL DEFAULT 'y',
  `memory_default` int(11) unsigned NOT NULL DEFAULT 1024,
  `memory_max` int(11) unsigned NOT NULL DEFAULT 8192,
  `cpu_limit` decimal(5,2) NOT NULL DEFAULT 0,
  `uid_base` int(11) unsigned NOT NULL DEFAULT 200000,
  `data_dir` varchar(255) NOT NULL DEFAULT '/var/lib/ispconfig-dbversions',
  `backup_dir` varchar(255) NOT NULL DEFAULT '/var/backup/dbversions',
  `backup_keep_manual` int(11) unsigned NOT NULL DEFAULT 5,
  `docker_bin` varchar(255) NOT NULL DEFAULT '/usr/bin/docker',
  `image_registry` varchar(255) NOT NULL DEFAULT '',
  `docker_version` varchar(64) NOT NULL DEFAULT '',
  `gateway_ip` varchar(45) NOT NULL DEFAULT '',
  `images` text,
  `last_seen` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Zustand der Container-Datenbanken, minütlich vom Server geschrieben
CREATE TABLE IF NOT EXISTS `dbversions_status` (
  `database_id` int(11) unsigned NOT NULL,
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `state` varchar(32) NOT NULL DEFAULT '',
  `health` varchar(32) NOT NULL DEFAULT '',
  `version_full` varchar(64) NOT NULL DEFAULT '',
  `image_id` varchar(80) NOT NULL DEFAULT '',
  `size_bytes` bigint(20) unsigned NOT NULL DEFAULT 0,
  `mem_bytes` bigint(20) unsigned NOT NULL DEFAULT 0,
  `mem_limit` bigint(20) unsigned NOT NULL DEFAULT 0,
  `cpu_percent` decimal(7,2) NOT NULL DEFAULT 0,
  `quota_exceeded` enum('n','y') NOT NULL DEFAULT 'n',
  `applied_settings` text,
  `last_error` text,
  `log_tail` mediumtext,
  `pending` varchar(255) NOT NULL DEFAULT '',
  `action_msg` text,
  `action_time` int(11) unsigned NOT NULL DEFAULT 0,
  `last_update` int(11) unsigned NOT NULL DEFAULT 0,
  `last_backup` int(11) unsigned NOT NULL DEFAULT 0,
  `updated` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`database_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Backups der Container-Datenbanken
CREATE TABLE IF NOT EXISTS `dbversions_backup` (
  `backup_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `database_id` int(11) unsigned NOT NULL DEFAULT 0,
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `filename` varchar(255) NOT NULL DEFAULT '',
  `size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created` int(11) unsigned NOT NULL DEFAULT 0,
  `kind` varchar(16) NOT NULL DEFAULT 'auto',
  `db_version` varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`backup_id`),
  KEY `database_id` (`database_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Eigene (exakte) Versionen des Admins
CREATE TABLE IF NOT EXISTS `dbversions_version` (
  `version_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `engine` varchar(16) NOT NULL DEFAULT '',
  `version` varchar(16) NOT NULL DEFAULT '',
  `label` varchar(64) NOT NULL DEFAULT '',
  `eol` varchar(7) NOT NULL DEFAULT '',
  `created` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`version_id`),
  UNIQUE KEY `engine_version` (`engine`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Limits (Kunde/Reseller/Kundenvorlage)
ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_dbversions` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_dbversions_memory` int(11) NOT NULL DEFAULT 1024;
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_dbversions` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_dbversions_memory` int(11) NOT NULL DEFAULT 1024;
