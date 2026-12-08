-- 1.1.0: md5-Passwörter für PostgreSQL < 10 (über das Datalog an den Server des Benutzers)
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
