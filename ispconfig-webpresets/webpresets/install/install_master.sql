-- ISPConfig extension "webpresets" - master scope
-- Maps the catalogue entries of the extension to rows of directive_snippets.
CREATE TABLE IF NOT EXISTS `webpresets_snippet` (
  `preset_key` varchar(64) NOT NULL,
  `directive_snippets_id` int(11) unsigned NOT NULL DEFAULT 0,
  `type` varchar(16) NOT NULL DEFAULT 'nginx',
  `version` varchar(32) NOT NULL DEFAULT '',
  `content_hash` char(64) NOT NULL DEFAULT '',
  `delivered_name` varchar(255) NOT NULL DEFAULT '',
  `state` enum('managed','deleted') NOT NULL DEFAULT 'managed',
  `updated` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`preset_key`),
  KEY `directive_snippets_id` (`directive_snippets_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
