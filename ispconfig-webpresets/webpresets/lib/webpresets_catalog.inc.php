<?php

/*
 * ISPConfig extension "webpresets" - catalogue of ready-made directive snippets.
 *
 * The extension ships nginx and PHP snippets in catalog/ and keeps them in the
 * core table directive_snippets. Everything goes through the datalog
 * (datalogInsert/Update/Delete), so slave servers receive the snippets the
 * same way as snippets created in System > Directive Snippets.
 *
 * webpresets_snippet (master database) maps a catalogue key to the snippet ID
 * and remembers the hash of the content the extension delivered last:
 *   current content != delivered  -> the admin changed the snippet: never overwritten
 *   catalogue      != delivered  -> a newer version is delivered on the next sync
 *   snippet missing               -> the admin deleted it: not recreated until restored
 *
 * Used by the installer (server context, master database is local) and by the
 * panel page (interface context). Both provide $app->db with the same datalog API.
 */

class webpresets_catalog {

	private $catalog_dir;
	private $catalog = null;
	private $report = array();

	public function __construct($catalog_dir = '') {
		if($catalog_dir == '') $catalog_dir = '/usr/local/ispconfig/extensions/webpresets/catalog';
		$this->catalog_dir = rtrim($catalog_dir, '/');
	}

	/* ------------------------------------------------------------------ */
	/* catalogue                                                           */
	/* ------------------------------------------------------------------ */

	/*
	 * Entries keyed by catalogue key, PHP snippets first (nginx snippets
	 * reference them). Each entry: name, type (nginx|php), version,
	 * requires (keys of PHP snippets), description, source, content.
	 */
	public function get_catalog() {
		if($this->catalog !== null) return $this->catalog;
		$index = $this->catalog_dir.'/catalog.php';
		if(!is_file($index)) {
			$this->catalog = array();
			return $this->catalog;
		}
		$entries = include $index;
		if(!is_array($entries)) $entries = array();
		$php = array();
		$nginx = array();
		foreach($entries as $key => $e) {
			if(!preg_match('/^[a-z0-9][a-z0-9\-]{0,62}$/', $key)) continue;
			if(!isset($e['type']) || !in_array($e['type'], array('nginx', 'php'), true)) continue;
			$file = $this->catalog_dir.'/'.$key.($e['type'] == 'php' ? '.ini' : '.conf');
			if(!is_file($file)) continue;
			$e['key'] = $key;
			$e['content'] = $this->normalize(file_get_contents($file));
			if(!isset($e['requires']) || !is_array($e['requires'])) $e['requires'] = array();
			if(!isset($e['version'])) $e['version'] = '1';
			if(!isset($e['description'])) $e['description'] = '';
			if(!isset($e['source'])) $e['source'] = '';
			if($e['type'] == 'php') {
				$e['requires'] = array();
				$php[$key] = $e;
			} else {
				$nginx[$key] = $e;
			}
		}
		// drop requirements that are not PHP entries of this catalogue
		foreach($nginx as $key => $e) {
			$nginx[$key]['requires'] = array_values(array_filter($e['requires'], function($k) use ($php) { return isset($php[$k]); }));
		}
		$this->catalog = $php + $nginx;
		return $this->catalog;
	}

	public function get_report() {
		return $this->report;
	}

	/*
	 * Report entries carry a code and parameters, the panel translates them
	 * (lang file key report_<code>_txt), the installer prints the English text.
	 */
	private static $report_text = array(
		'deleted'   => 'deleted in the panel, not recreated (restore it on the page "Ready-made configurations")',
		'adopted'   => 'existing identical snippet #%1$s taken over',
		'failed'    => 'could not create the snippet',
		'created'   => 'created as snippet #%1$s',
		'modified'  => 'snippet #%1$s was changed in the panel, version %2$s was not applied',
		'updated'   => 'updated to version %2$s (snippet #%1$s)',
		'reset'     => 'reset to version %2$s (snippet #%1$s)',
		'resave'    => 'website %1$s is written again',
		'kept'      => 'snippet #%1$s "%2$s" is still in use and stays as ordinary snippet',
		'removed'   => 'unused snippet #%1$s removed',
	);

	private function note($level, $key, $code, $params = array()) {
		$this->report[] = array('level' => $level, 'key' => $key, 'code' => $code, 'params' => $params,
			'msg' => vsprintf(self::$report_text[$code], $params));
	}

	private function normalize($text) {
		$text = str_replace(array("\r\n", "\r"), "\n", (string)$text);
		return trim($text);
	}

	private function normalize_required($required) {
		$ids = array();
		foreach(explode(',', (string)$required) as $id) {
			$id = intval(trim($id));
			if($id > 0) $ids[] = $id;
		}
		$ids = array_unique($ids);
		sort($ids);
		return implode(',', $ids);
	}

	/* Hash of what defines the behaviour of a snippet: its text and the linked PHP snippets. */
	public function content_hash($snippet, $required) {
		return hash('sha256', $this->normalize($snippet)."\n#required:".$this->normalize_required($required));
	}

	/* ------------------------------------------------------------------ */
	/* state                                                               */
	/* ------------------------------------------------------------------ */

	private function mapping() {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT * FROM webpresets_snippet");
		$map = array();
		if(is_array($rows)) foreach($rows as $r) $map[$r['preset_key']] = $r;
		return $map;
	}

	private function snippet($id) {
		global $app;
		if(intval($id) < 1) return null;
		$rec = $app->db->queryOneRecord("SELECT * FROM directive_snippets WHERE directive_snippets_id = ?", intval($id));
		return is_array($rec) && !empty($rec) ? $rec : null;
	}

	/* Website IDs that use a snippet (directly for nginx, through an nginx snippet for PHP). */
	public function sites_using($id, $type) {
		global $app;
		$id = intval($id);
		if($id < 1) return array();
		if($type == 'php') {
			$rlike = '(^|,)'.$id.'(,|$)';
			$rows = $app->db->queryAllRecords("SELECT directive_snippets_id FROM directive_snippets WHERE type IN ('nginx', 'apache') AND required_php_snippets REGEXP ?", $rlike);
			$ids = array();
			if(is_array($rows)) foreach($rows as $r) $ids[] = intval($r['directive_snippets_id']);
			if(empty($ids)) return array();
			$sites = $app->db->queryAllRecords("SELECT domain_id, domain FROM web_domain WHERE directive_snippets_id IN ? ORDER BY domain", $ids);
		} else {
			$sites = $app->db->queryAllRecords("SELECT domain_id, domain FROM web_domain WHERE directive_snippets_id = ? ORDER BY domain", $id);
		}
		return is_array($sites) ? $sites : array();
	}

	/* nginx snippets that link a PHP snippet (any origin) */
	private function php_snippet_linked($id) {
		global $app;
		$rlike = '(^|,)'.intval($id).'(,|$)';
		$rec = $app->db->queryOneRecord("SELECT COUNT(*) AS cnt FROM directive_snippets WHERE required_php_snippets REGEXP ?", $rlike);
		return is_array($rec) && $rec['cnt'] > 0;
	}

	/*
	 * Status of every catalogue entry for the panel page.
	 * status: ok | update | modified | deleted | missing | inactive
	 */
	public function status() {
		$catalog = $this->get_catalog();
		$map = $this->mapping();
		$ids = $this->resolved_ids($map);
		$out = array();
		foreach($catalog as $key => $e) {
			$row = isset($map[$key]) ? $map[$key] : null;
			$snip = $row ? $this->snippet($row['directive_snippets_id']) : null;
			$required = $this->required_ids($e, $ids);
			$catalog_hash = $this->content_hash($e['content'], $required);
			$st = array(
				'key' => $key,
				'name' => $e['name'],
				'type' => $e['type'],
				'version' => $e['version'],
				'installed_version' => $row ? $row['version'] : '',
				'description' => $e['description'],
				'source' => $e['source'],
				'requires' => $e['requires'],
				'id' => $snip ? intval($snip['directive_snippets_id']) : 0,
				'active' => $snip ? $snip['active'] : 'n',
				'sites' => $snip ? $this->sites_using($snip['directive_snippets_id'], $e['type']) : array(),
			);
			if(!$row) {
				$st['status'] = 'missing';
			} elseif($row['state'] == 'deleted' || !$snip) {
				$st['status'] = 'deleted';
			} elseif($this->content_hash($snip['snippet'], $snip['required_php_snippets']) != $row['content_hash']) {
				$st['status'] = 'modified';
			} elseif($catalog_hash != $row['content_hash']) {
				$st['status'] = 'update';
			} elseif($snip['active'] != 'y') {
				$st['status'] = 'inactive';
			} else {
				$st['status'] = 'ok';
			}
			$out[$key] = $st;
		}
		return $out;
	}

	/* catalogue key => snippet ID for the entries that currently exist */
	private function resolved_ids($map) {
		$ids = array();
		foreach($map as $key => $row) {
			if($row['state'] == 'deleted') continue;
			if($this->snippet($row['directive_snippets_id'])) $ids[$key] = intval($row['directive_snippets_id']);
		}
		return $ids;
	}

	private function required_ids($entry, $ids) {
		$req = array();
		foreach($entry['requires'] as $k) {
			if(isset($ids[$k])) $req[] = $ids[$k];
		}
		return $this->normalize_required(implode(',', $req));
	}

	/* IDs of all snippets managed by the extension (for the website form plugin) */
	public static function managed_ids() {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT directive_snippets_id FROM webpresets_snippet WHERE state = 'managed' AND directive_snippets_id > 0");
		$ids = array();
		if(is_array($rows)) foreach($rows as $r) $ids[] = intval($r['directive_snippets_id']);
		return $ids;
	}

	/* ------------------------------------------------------------------ */
	/* sync                                                                */
	/* ------------------------------------------------------------------ */

	/*
	 * Bring directive_snippets in line with the catalogue.
	 *   $reset   keys whose local changes are discarded (admin chose "reset")
	 *   $restore keys the admin deleted and wants back
	 * Websites that use a changed snippet are written again through the datalog.
	 * Returns the number of changed snippets.
	 */
	public function sync($reset = array(), $restore = array()) {
		global $app;
		$catalog = $this->get_catalog();
		$map = $this->mapping();
		$changed = 0;
		$affected = array();

		// entries that left the catalogue: detach or remove
		foreach($map as $key => $row) {
			if(!isset($catalog[$key])) {
				$this->remove_entry($row, 'obsolete');
				unset($map[$key]);
			}
		}

		$ids = $this->resolved_ids($map);

		foreach($catalog as $key => $e) {
			$row = isset($map[$key]) ? $map[$key] : null;
			$required = $this->required_ids($e, $ids);
			$new_hash = $this->content_hash($e['content'], $required);
			$snip = $row ? $this->snippet($row['directive_snippets_id']) : null;

			// deleted by the admin
			if($row && ($row['state'] == 'deleted' || !$snip)) {
				if($row['state'] != 'deleted') {
					$app->db->query("UPDATE webpresets_snippet SET state = 'deleted', directive_snippets_id = 0, updated = UNIX_TIMESTAMP() WHERE preset_key = ?", $key);
					$this->note('info', $key, 'deleted');
				}
				if(!in_array($key, $restore, true)) continue;
				$row = null;
				$snip = null;
			}

			// new entry (or restored): adopt an identical snippet, otherwise create one
			if(!$row) {
				$id = $this->find_identical($e, $required);
				if($id) {
					$this->note('info', $key, 'adopted', array($id));
				} else {
					$id = $app->db->datalogInsert('directive_snippets', array(
						'sys_userid' => 1,
						'sys_groupid' => 1,
						'sys_perm_user' => 'riud',
						'sys_perm_group' => 'riud',
						'sys_perm_other' => '',
						'name' => $e['name'],
						'type' => $e['type'],
						'snippet' => $e['content'],
						// the core applies nginx snippets only when they are customer viewable;
						// clients still cannot choose them, see webpresets_interface_plugin
						'customer_viewable' => ($e['type'] == 'nginx' ? 'y' : 'n'),
						'required_php_snippets' => $required,
						'active' => 'y',
						'master_directive_snippets_id' => 0,
						'update_sites' => 'y',
					), 'directive_snippets_id');
					$id = intval($id);
					if($id < 1) {
						$this->note('error', $key, 'failed');
						continue;
					}
					$this->note('info', $key, 'created', array($id));
					$changed++;
				}
				$app->db->query("REPLACE INTO webpresets_snippet (preset_key, directive_snippets_id, type, version, content_hash, delivered_name, state, updated) VALUES (?, ?, ?, ?, ?, ?, 'managed', UNIX_TIMESTAMP())", $key, $id, $e['type'], $e['version'], $new_hash, $e['name']);
				$ids[$key] = $id;
				continue;
			}

			$ids[$key] = intval($snip['directive_snippets_id']);
			$current_hash = $this->content_hash($snip['snippet'], $snip['required_php_snippets']);
			$modified = ($current_hash != $row['content_hash']);

			if($modified && !in_array($key, $reset, true)) {
				if($new_hash != $row['content_hash']) {
					$this->note('warn', $key, 'modified', array($snip['directive_snippets_id'], $e['version']));
				}
				continue;
			}
			if(!$modified && $new_hash == $row['content_hash']) {
				// unchanged: only keep the version label current
				if($row['version'] != $e['version']) $app->db->query("UPDATE webpresets_snippet SET version = ? WHERE preset_key = ?", $e['version'], $key);
				continue;
			}

			$update = array(
				'snippet' => $e['content'],
				'required_php_snippets' => $required,
			);
			// keep a name the admin gave the snippet, follow catalogue renames otherwise
			if(!$modified && $snip['name'] == $this->delivered_name($row, $snip)) $update['name'] = $e['name'];
			$app->db->datalogUpdate('directive_snippets', $update, 'directive_snippets_id', $snip['directive_snippets_id']);
			$app->db->query("UPDATE webpresets_snippet SET version = ?, content_hash = ?, delivered_name = ?, state = 'managed', updated = UNIX_TIMESTAMP() WHERE preset_key = ?", $e['version'], $new_hash, isset($update['name']) ? $update['name'] : $snip['name'], $key);
			$this->note('info', $key, $modified ? 'reset' : 'updated', array($snip['directive_snippets_id'], $e['version']));
			$changed++;
			if($snip['active'] == 'y') {
				foreach($this->sites_using($snip['directive_snippets_id'], $e['type']) as $s) $affected[intval($s['domain_id'])] = $s['domain'];
			}
		}

		$this->resave_sites($affected);
		return $changed;
	}

	private function delivered_name($row, $snip) {
		return (isset($row['delivered_name']) && $row['delivered_name'] != '') ? $row['delivered_name'] : $snip['name'];
	}

	/* an unmanaged snippet of the same type and content (e.g. left behind by an uninstall) */
	private function find_identical($e, $required) {
		global $app;
		$managed = self::managed_ids();
		$rows = $app->db->queryAllRecords("SELECT directive_snippets_id, snippet, required_php_snippets FROM directive_snippets WHERE type = ? AND name = ?", $e['type'], $e['name']);
		if(!is_array($rows)) return 0;
		$hash = $this->content_hash($e['content'], $required);
		foreach($rows as $r) {
			if(in_array(intval($r['directive_snippets_id']), $managed, true)) continue;
			if($this->content_hash($r['snippet'], $r['required_php_snippets']) == $hash) return intval($r['directive_snippets_id']);
		}
		return 0;
	}

	/* Rewrite the vhost/pool of websites through the datalog (same as the core snippet form). */
	private function resave_sites($affected) {
		global $app;
		foreach($affected as $domain_id => $domain) {
			$rec = $app->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ?", $domain_id);
			if(!is_array($rec) || empty($rec)) continue;
			$app->db->datalogSave('web_domain', 'UPDATE', 'domain_id', $domain_id, $rec, $rec, true);
			$this->note('info', '', 'resave', array($domain));
		}
	}

	/*
	 * Remove one mapped snippet: unused snippets are deleted, snippets that are
	 * still in use stay as ordinary snippets so no website loses its configuration.
	 */
	private function remove_entry($row, $why) {
		global $app;
		$snip = $this->snippet($row['directive_snippets_id']);
		if($snip && $row['state'] != 'deleted') {
			$in_use = ($row['type'] == 'php') ? $this->php_snippet_linked($snip['directive_snippets_id']) : (count($this->sites_using($snip['directive_snippets_id'], $row['type'])) > 0);
			if($in_use) {
				$this->note('warn', $row['preset_key'], 'kept', array($snip['directive_snippets_id'], $snip['name']));
			} else {
				$app->db->datalogDelete('directive_snippets', 'directive_snippets_id', $snip['directive_snippets_id']);
				$this->note('info', $row['preset_key'], 'removed', array($snip['directive_snippets_id']));
			}
		}
		$app->db->query("DELETE FROM webpresets_snippet WHERE preset_key = ?", $row['preset_key']);
	}

	/* Uninstall: nginx snippets first, so PHP snippets they linked count as unused afterwards. */
	public function remove_all() {
		$map = $this->mapping();
		uasort($map, function($a, $b) { return ($a['type'] == 'php') - ($b['type'] == 'php'); });
		foreach($map as $row) {
			$this->remove_entry($row, 'uninstall');
		}
	}
}
