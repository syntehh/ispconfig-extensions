-- ISPConfig extension "container" - node scope
-- Runs on every server against its local ISPConfig database.
-- container_instance is replicated to the servers through sys_datalog, so it
-- must exist in every local database (master included).

CREATE TABLE IF NOT EXISTS `container_instance` (
  `container_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `parent_domain_id` int(11) unsigned NOT NULL DEFAULT 0,
  `name` varchar(63) NOT NULL DEFAULT '',
  `description` varchar(255) NOT NULL DEFAULT '',
  `image` varchar(255) NOT NULL DEFAULT '',
  `registry_id` int(11) unsigned NOT NULL DEFAULT 0,
  `entrypoint` varchar(255) NOT NULL DEFAULT '',
  `command` text,
  `ports` text,
  `port_map` text,
  `env` text,
  `volumes` text,
  `memory_limit` int(11) unsigned NOT NULL DEFAULT 256,
  `cpu_limit` int(11) unsigned NOT NULL DEFAULT 100,
  `run_as_site_user` enum('n','y') NOT NULL DEFAULT 'y',
  `restart_policy` varchar(20) NOT NULL DEFAULT 'unless-stopped',
  `proxy_port` int(11) unsigned NOT NULL DEFAULT 0,
  `admin_locked` enum('n','y') NOT NULL DEFAULT 'n',
  `active` enum('n','y') NOT NULL DEFAULT 'y',
  PRIMARY KEY (`container_id`),
  KEY `server_id` (`server_id`),
  KEY `parent_domain_id` (`parent_domain_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Docker Compose deployments
CREATE TABLE IF NOT EXISTS `container_deployment` (
  `deployment_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT '',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `parent_domain_id` int(11) unsigned NOT NULL DEFAULT 0,
  `description` varchar(255) NOT NULL DEFAULT '',
  `compose` mediumtext,
  `port_map` text,
  `service_count` int(11) unsigned NOT NULL DEFAULT 0,
  `container_ssl` enum('n','y') NOT NULL DEFAULT 'n',
  `auto_update` enum('none','daily','weekly') NOT NULL DEFAULT 'none',
  `memory_limit` int(11) unsigned NOT NULL DEFAULT 256,
  `cpu_limit` int(11) unsigned NOT NULL DEFAULT 100,
  `run_as_site_user` enum('n','y') NOT NULL DEFAULT 'y',
  `registry_host` varchar(255) NOT NULL DEFAULT '',
  `registry_user` varchar(255) NOT NULL DEFAULT '',
  `registry_password` varchar(1024) NOT NULL DEFAULT '',
  `proxy_managed` enum('n','y') NOT NULL DEFAULT 'n',
  `admin_locked` enum('n','y') NOT NULL DEFAULT 'n',
  `active` enum('n','y') NOT NULL DEFAULT 'y',
  PRIMARY KEY (`deployment_id`),
  KEY `server_id` (`server_id`),
  KEY `parent_domain_id` (`parent_domain_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
