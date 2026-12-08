-- appinstaller: tables of the master database (panel), written by the servers through dbmaster
CREATE TABLE IF NOT EXISTS `appinstaller_status` (
  `instance_id` int(11) unsigned NOT NULL,
  `server_id` int(11) unsigned NOT NULL DEFAULT '0',
  `state` varchar(16) NOT NULL DEFAULT 'queued',
  `progress` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `step` varchar(255) NOT NULL DEFAULT '',
  `message` text,
  `installed_version` varchar(64) NOT NULL DEFAULT '',
  `url` varchar(255) NOT NULL DEFAULT '',
  `admin_url` varchar(255) NOT NULL DEFAULT '',
  `info` mediumtext,
  `log` mediumtext,
  `container_log` mediumtext,
  `attempts` int(11) unsigned NOT NULL DEFAULT '0',
  `started` int(11) unsigned NOT NULL DEFAULT '0',
  `finished` int(11) unsigned NOT NULL DEFAULT '0',
  `updated` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`instance_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `appinstaller_server` (
  `server_id` int(11) unsigned NOT NULL,
  `enabled` enum('n','y') NOT NULL DEFAULT 'n',
  `allow_programs` enum('n','y') NOT NULL DEFAULT 'y',
  `allow_containers` enum('n','y') NOT NULL DEFAULT 'n',
  `docker_ok` enum('n','y') NOT NULL DEFAULT 'n',
  `disabled_apps` text,
  `port_from` int(11) unsigned NOT NULL DEFAULT '25000',
  `port_to` int(11) unsigned NOT NULL DEFAULT '25999',
  `bind_ip` varchar(64) NOT NULL DEFAULT '127.0.0.1',
  `container_cpus` decimal(4,2) NOT NULL DEFAULT '2.00',
  `send_mail` enum('n','y') NOT NULL DEFAULT 'y',
  `mail_from` varchar(255) NOT NULL DEFAULT '',
  `max_parallel` int(11) unsigned NOT NULL DEFAULT '2',
  `server_info` mediumtext,
  `updated` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_appinstaller` int(11) NOT NULL DEFAULT '-1';
ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_appinstaller_container` int(11) NOT NULL DEFAULT '0';
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_appinstaller` int(11) NOT NULL DEFAULT '-1';
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_appinstaller_container` int(11) NOT NULL DEFAULT '0';
