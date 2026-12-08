-- localca: tables of the master database only (the CA key itself never enters the database)
CREATE TABLE IF NOT EXISTS `localca_ca` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL DEFAULT '',
  `cert` text,
  `fingerprint` varchar(128) NOT NULL DEFAULT '',
  `fingerprint_sha1` varchar(64) NOT NULL DEFAULT '',
  `constraints` text,
  `not_before` int(11) unsigned NOT NULL DEFAULT '0',
  `not_after` int(11) unsigned NOT NULL DEFAULT '0',
  `server_id` int(11) unsigned NOT NULL DEFAULT '0',
  `active` enum('n','y') NOT NULL DEFAULT 'y',
  `created` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `localca_cert` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `domain_id` int(11) unsigned NOT NULL DEFAULT '0',
  `domain` varchar(255) NOT NULL DEFAULT '',
  `state` varchar(20) NOT NULL DEFAULT 'requested',
  `reason` varchar(255) NOT NULL DEFAULT '',
  `names` text,
  `skipped` text,
  `ca_id` int(11) unsigned NOT NULL DEFAULT '0',
  `serial` varchar(64) NOT NULL DEFAULT '',
  `fingerprint` varchar(128) NOT NULL DEFAULT '',
  `not_before` int(11) unsigned NOT NULL DEFAULT '0',
  `not_after` int(11) unsigned NOT NULL DEFAULT '0',
  `redirect` enum('n','y') NOT NULL DEFAULT 'n',
  `redirect_set` enum('n','y') NOT NULL DEFAULT 'n',
  `auto` enum('n','y') NOT NULL DEFAULT 'n',
  `message` text,
  `requested` int(11) unsigned NOT NULL DEFAULT '0',
  `updated` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `domain_id` (`domain_id`)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `localca_setting` (
  `name` varchar(64) NOT NULL,
  `value` text,
  PRIMARY KEY (`name`)
) DEFAULT CHARSET=utf8mb4;
