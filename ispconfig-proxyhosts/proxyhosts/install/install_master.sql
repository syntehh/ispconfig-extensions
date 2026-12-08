-- ISPConfig extension "proxyhosts" - master scope
-- Runs only where the master database is local.

-- Reachability and certificate status, written every minute by the monitor of each server.
CREATE TABLE IF NOT EXISTS `proxyhosts_status` (
  `status_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `domain_id` int(11) unsigned NOT NULL DEFAULT 0,
  `state` varchar(16) NOT NULL DEFAULT 'unknown',
  `http_code` int(11) NOT NULL DEFAULT 0,
  `latency_ms` int(11) NOT NULL DEFAULT 0,
  `message` varchar(255) NOT NULL DEFAULT '',
  `locations_state` text,
  `ssl_expires` int(11) unsigned NOT NULL DEFAULT 0,
  `ssl_issuer` varchar(255) NOT NULL DEFAULT '',
  `config_error` text,
  `checked_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`status_id`),
  UNIQUE KEY `domain_id` (`domain_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Per server settings of the admin (panel only).
CREATE TABLE IF NOT EXISTS `proxyhosts_server` (
  `proxyhosts_server_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `client_allowlist` text,
  `allow_container_ports` enum('n','y') NOT NULL DEFAULT 'y',
  PRIMARY KEY (`proxyhosts_server_id`),
  UNIQUE KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Results of "Ziel testen" on servers other than the panel server (remote action).
CREATE TABLE IF NOT EXISTS `proxyhosts_test` (
  `test_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `token` char(32) NOT NULL DEFAULT '',
  `result` text,
  `created` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`test_id`),
  UNIQUE KEY `token` (`token`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
