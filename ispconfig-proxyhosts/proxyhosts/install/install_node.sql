-- ISPConfig extension "proxyhosts" - node scope
-- proxyhosts_host is replicated to the servers through sys_datalog, so it must exist
-- in every local database (on the master this is the master database).

CREATE TABLE IF NOT EXISTS `proxyhosts_host` (
  `host_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `domain_id` int(11) unsigned NOT NULL DEFAULT 0,
  `mode` enum('host','site') NOT NULL DEFAULT 'host',
  `forward_scheme` varchar(5) NOT NULL DEFAULT 'http',
  `forward_host` varchar(255) NOT NULL DEFAULT '',
  `forward_port` int(11) unsigned NOT NULL DEFAULT 0,
  `websockets` enum('n','y') NOT NULL DEFAULT 'n',
  `cache_assets` enum('n','y') NOT NULL DEFAULT 'n',
  `block_exploits` enum('n','y') NOT NULL DEFAULT 'n',
  `hsts` enum('n','y') NOT NULL DEFAULT 'n',
  `hsts_subdomains` enum('n','y') NOT NULL DEFAULT 'n',
  `max_body_mb` int(11) unsigned NOT NULL DEFAULT 2000,
  `locations` mediumtext,
  `auth_realm` varchar(64) NOT NULL DEFAULT 'Restricted',
  `auth_users` mediumtext,
  `pass_auth` enum('n','y') NOT NULL DEFAULT 'n',
  `access_rules` mediumtext,
  `access_default` enum('allow','deny') NOT NULL DEFAULT 'allow',
  `satisfy` enum('all','any') NOT NULL DEFAULT 'all',
  `advanced` mediumtext,
  `admin_locked` enum('n','y') NOT NULL DEFAULT 'n',
  `active` enum('n','y') NOT NULL DEFAULT 'y',
  PRIMARY KEY (`host_id`),
  UNIQUE KEY `domain_id` (`domain_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
