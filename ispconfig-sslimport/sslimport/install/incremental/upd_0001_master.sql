-- ISPConfig extension "sslimport": certificate store (master database only, used by the panel)
CREATE TABLE IF NOT EXISTS `sslimport_cert` (
  `sslimport_cert_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT '0',
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT '0',
  `sys_perm_user` varchar(5) NOT NULL DEFAULT 'riud',
  `sys_perm_group` varchar(5) NOT NULL DEFAULT 'riud',
  `sys_perm_other` varchar(5) NOT NULL DEFAULT '',
  `name` varchar(255) NOT NULL DEFAULT '',
  `cert` mediumtext,
  `bundle` mediumtext,
  `privkey` mediumtext,
  `fingerprint` char(64) NOT NULL DEFAULT '',
  `common_name` varchar(255) NOT NULL DEFAULT '',
  `sans` text,
  `issuer` varchar(255) NOT NULL DEFAULT '',
  `key_type` varchar(64) NOT NULL DEFAULT '',
  `valid_from` int(11) unsigned NOT NULL DEFAULT '0',
  `valid_to` int(11) unsigned NOT NULL DEFAULT '0',
  `created` int(11) unsigned NOT NULL DEFAULT '0',
  `updated` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`sslimport_cert_id`),
  KEY `fingerprint` (`fingerprint`),
  KEY `sys_groupid` (`sys_groupid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- website (web_domain.domain_id) follows a stored certificate; applied_fingerprint = what was written
CREATE TABLE IF NOT EXISTS `sslimport_assign` (
  `domain_id` int(11) unsigned NOT NULL,
  `sslimport_cert_id` int(11) unsigned NOT NULL,
  `applied_fingerprint` char(64) NOT NULL DEFAULT '',
  `assigned` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`domain_id`),
  KEY `sslimport_cert_id` (`sslimport_cert_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
