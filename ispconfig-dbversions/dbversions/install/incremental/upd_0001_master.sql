-- 1.1.0: eigene (exakte) Versionen, Registry-Präfix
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
ALTER TABLE `dbversions_server` ADD COLUMN IF NOT EXISTS `image_registry` varchar(255) NOT NULL DEFAULT '' AFTER `docker_bin`;
