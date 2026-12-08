-- 1.1.0: Docker Compose deployments - runtime state written by the servers
CREATE TABLE IF NOT EXISTS `container_deployment_status` (
  `deployment_id` int(11) unsigned NOT NULL,
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `state` varchar(20) NOT NULL DEFAULT 'pending',
  `services` mediumtext,
  `effective_compose` mediumtext,
  `history` mediumtext,
  `backups` mediumtext,
  `user_stopped` enum('n','y') NOT NULL DEFAULT 'n',
  `last_action` varchar(32) NOT NULL DEFAULT '',
  `last_action_ts` int(11) unsigned NOT NULL DEFAULT 0,
  `last_update_ts` int(11) unsigned NOT NULL DEFAULT 0,
  `last_error` text,
  `log_tail` mediumtext,
  `log_updated` int(11) unsigned NOT NULL DEFAULT 0,
  `log_watch_until` int(11) unsigned NOT NULL DEFAULT 0,
  `updated` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`deployment_id`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `limit_container_deployment` int(11) NOT NULL DEFAULT '0';
ALTER TABLE `client_template` ADD COLUMN IF NOT EXISTS `limit_container_deployment` int(11) NOT NULL DEFAULT '0';
