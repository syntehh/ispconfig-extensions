<?php
/**
 * ISPConfig extension "deploy": reading and unpacking of uploaded archives.
 *
 * Used by the panel (preview, as user ispconfig) and by the unpack helper on the
 * server (as the website user). Both formats (.zip, .tar.gz) go through the same
 * checks:
 *  - names are normalized; absolute paths, "..", NUL and control characters are
 *    rejected
 *  - symlinks, hardlinks, device files and FIFOs are rejected
 *  - number of entries, total size and compression ratio are limited
 *  - while unpacking, the real number of bytes is counted, a wrong size in the
 *    archive header aborts (zip bombs lie about their sizes)
 *  - files are created with fopen('x') in a fresh directory, never through an
 *    existing file or link
 * Nothing in here needs root.
 */

class deploy_archive_error extends Exception {}

class deploy_archive {

	const JUNK_DIRS = array('__MACOSX');
	const JUNK_FILES = array('.DS_Store', 'Thumbs.db', 'desktop.ini');

	/** files whose content the detection wants (only near the root, only small) */
	const PROBE_FILES = array('composer.json', 'package.json', 'version.php', 'wp-config-sample.php', '.env.example');
	const PROBE_MAX_SIZE = 262144;
	const PROBE_MAX_DEPTH = 3;
	const PATH_MAX_DEPTH = 5;

	public static function default_limits() {
		return array(
			'max_entries' => 200000,
			'max_total_size' => 5368709120, // 5 GB unpacked
			'max_ratio' => 200,              // unpacked : packed
			'max_path_length' => 3000,
		);
	}

	/**
	 * Archive type by magic bytes, the file name is only a hint.
	 * @return string|false 'zip' or 'tgz'
	 */
	public static function detect_type($path) {
		$fh = @fopen($path, 'rb');
		if(!$fh) return false;
		$magic = fread($fh, 4);
		fclose($fh);
		if($magic === "PK\x03\x04" || $magic === "PK\x05\x06") return 'zip';
		if(substr($magic, 0, 2) === "\x1f\x8b") return 'tgz';
		return false;
	}

	/**
	 * Normalize an entry name. Returns array(path, is_dir) or throws.
	 * $path has no leading or trailing slash, '' for the root itself.
	 */
	public static function normalize_name($name, $limits = null) {
		if($limits === null) $limits = self::default_limits();
		if(strpos($name, "\0") !== false) throw new deploy_archive_error('NUL-Byte im Dateinamen');
		if(!mb_check_encoding($name, 'UTF-8')) throw new deploy_archive_error('Dateiname ist kein gültiges UTF-8: '.self::printable($name));
		if(preg_match('/[\x00-\x1f\x7f]/', $name)) throw new deploy_archive_error('Steuerzeichen im Dateinamen: '.self::printable($name));
		$is_dir = (substr($name, -1) === '/' || substr($name, -1) === '\\');
		$work = str_replace('\\', '/', $name);
		if(substr($work, 0, 1) === '/') throw new deploy_archive_error('Absoluter Pfad im Archiv: '.self::printable($name));
		if(preg_match('#^[A-Za-z]:#', $work)) throw new deploy_archive_error('Laufwerksbuchstabe im Pfad: '.self::printable($name));
		$parts = array();
		foreach(explode('/', $work) as $seg) {
			if($seg === '' || $seg === '.') continue;
			if($seg === '..') throw new deploy_archive_error('".." im Pfad: '.self::printable($name));
			if(strlen($seg) > 255) throw new deploy_archive_error('Namensteil länger als 255 Byte: '.self::printable($name));
			$parts[] = $seg;
		}
		$path = implode('/', $parts);
		if(strlen($path) > $limits['max_path_length']) throw new deploy_archive_error('Pfad zu lang: '.self::printable(substr($path, 0, 80)).'…');
		return array($path, $is_dir);
	}

	public static function is_junk($path) {
		$parts = explode('/', $path);
		foreach($parts as $seg) {
			if(in_array($seg, self::JUNK_DIRS, true)) return true;
		}
		return in_array(end($parts), self::JUNK_FILES, true);
	}

	public static function printable($s) {
		$s = preg_replace('/[\x00-\x1f\x7f]/', '?', $s);
		if(!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
		return $s;
	}

	/* ------------------------------------------------------------------ */
	/* entry iteration                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Walk all entries. $callback(array $entry, callable|null $read) is called per
	 * entry; $entry = name (raw, already UTF-8), type (file|dir|symlink|hardlink|
	 * special), size, mtime. $read($maxbytes) returns a stream reader for files:
	 * calling $read() returns a generator of data chunks.
	 */
	private static function walk($path, $type, $callback) {
		if($type === 'zip') return self::walk_zip($path, $callback);
		if($type === 'tgz') return self::walk_tar($path, $callback);
		throw new deploy_archive_error('Unbekanntes Archivformat (nur .zip und .tar.gz)');
	}

	private static function walk_zip($path, $callback) {
		if(!class_exists('ZipArchive')) throw new deploy_archive_error('PHP-Erweiterung zip fehlt');
		$zip = new ZipArchive();
		$res = $zip->open($path, ZipArchive::RDONLY);
		if($res !== true) throw new deploy_archive_error('ZIP-Datei kann nicht gelesen werden (Fehler '.$res.')');
		try {
			$count = $zip->numFiles;
			for($i = 0; $i < $count; $i++) {
				// default flags: libzip guesses the name encoding (UTF-8 flag, else CP437) and returns UTF-8
				$st = $zip->statIndex($i);
				if($st === false) throw new deploy_archive_error('ZIP-Eintrag '.$i.' kann nicht gelesen werden');
				if(!empty($st['encryption_method'])) throw new deploy_archive_error('Verschlüsselte ZIP-Dateien werden nicht unterstützt');
				$name = $st['name'];
				$etype = (substr($name, -1) === '/') ? 'dir' : 'file';
				$opsys = 0; $attr = 0;
				if($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys == ZipArchive::OPSYS_UNIX) {
					$mode = ($attr >> 16) & 0170000;
					if($mode == 0120000) $etype = 'symlink';
					elseif($mode == 0040000) $etype = 'dir';
					elseif($mode != 0 && $mode != 0100000) $etype = 'special';
				}
				$entry = array('name' => $name, 'type' => $etype, 'size' => (int)$st['size'], 'csize' => (int)$st['comp_size'], 'mtime' => (int)$st['mtime']);
				$reader = null;
				if($etype === 'file') {
					$reader = function() use ($zip, $i) {
						$fp = $zip->getStreamIndex($i);
						if(!$fp) throw new deploy_archive_error('ZIP-Eintrag kann nicht entpackt werden');
						try {
							while(!feof($fp)) {
								$buf = fread($fp, 1048576);
								if($buf === false) throw new deploy_archive_error('Lesefehler beim Entpacken');
								if($buf === '') {
									if(feof($fp)) break;
									continue;
								}
								yield $buf;
							}
						} finally {
							fclose($fp);
						}
					};
				}
				if($callback($entry, $reader) === false) break;
			}
		} finally {
			$zip->close();
		}
	}

	private static function tar_octal($field) {
		$field = rtrim($field, "\0 ");
		if($field === '') return 0;
		// base-256 (GNU) for big values: high bit of the first byte
		if(ord($field[0]) & 0x80) {
			$val = ord($field[0]) & 0x7f;
			for($i = 1; $i < strlen($field); $i++) $val = $val * 256 + ord($field[$i]);
			return $val;
		}
		$field = trim($field);
		if(!preg_match('/^[0-7]*$/', $field)) throw new deploy_archive_error('Ungültiger tar-Header');
		return (int)octdec($field);
	}

	private static function walk_tar($path, $callback) {
		$fp = @fopen('compress.zlib://'.$path, 'rb');
		if(!$fp) throw new deploy_archive_error('tar.gz-Datei kann nicht gelesen werden');
		$read_exact = function($len) use ($fp) {
			$data = '';
			while(strlen($data) < $len) {
				$chunk = fread($fp, $len - strlen($data));
				if($chunk === false || $chunk === '') {
					if(feof($fp)) break;
					throw new deploy_archive_error('Lesefehler im tar-Archiv');
				}
				$data .= $chunk;
			}
			return $data;
		};
		try {
			$long_name = null; $long_link = null; $pax = array(); $zero_blocks = 0;
			while(true) {
				$hdr = $read_exact(512);
				if($hdr === '') break;
				if(strlen($hdr) < 512) throw new deploy_archive_error('tar-Archiv ist abgeschnitten');
				if($hdr === str_repeat("\0", 512)) {
					$zero_blocks++;
					if($zero_blocks >= 2) break;
					continue;
				}
				$zero_blocks = 0;
				// checksum: header with the checksum field as spaces
				$sum = 0;
				$tmp = substr_replace($hdr, '        ', 148, 8);
				for($i = 0; $i < 512; $i++) $sum += ord($tmp[$i]);
				if($sum !== self::tar_octal(substr($hdr, 148, 8))) throw new deploy_archive_error('tar-Header mit falscher Prüfsumme (kein tar-Archiv?)');

				$name = rtrim(substr($hdr, 0, 100), "\0");
				$size = self::tar_octal(substr($hdr, 124, 12));
				$mtime = self::tar_octal(substr($hdr, 136, 12));
				$flag = $hdr[156];
				$magic = substr($hdr, 257, 6);
				if(substr($magic, 0, 5) === 'ustar') {
					$prefix = rtrim(substr($hdr, 345, 155), "\0");
					if($prefix !== '' && substr($magic, 0, 6) === "ustar\0") $name = $prefix.'/'.$name;
				}
				$padded = (int)(ceil($size / 512) * 512);

				if($flag === 'L' || $flag === 'K' || $flag === 'x' || $flag === 'g') {
					if($size > 1048576) throw new deploy_archive_error('tar-Erweiterungsheader zu groß');
					$data = substr($read_exact($padded), 0, $size);
					if($flag === 'L') $long_name = rtrim($data, "\0");
					elseif($flag === 'K') $long_link = rtrim($data, "\0");
					elseif($flag === 'x') {
						$pos = 0;
						while($pos < strlen($data)) {
							$sp = strpos($data, ' ', $pos);
							if($sp === false) break;
							$len = (int)substr($data, $pos, $sp - $pos);
							if($len <= 0) break;
							$rec = substr($data, $sp + 1, $len - ($sp - $pos) - 2);
							$eq = strpos($rec, '=');
							if($eq !== false) $pax[substr($rec, 0, $eq)] = substr($rec, $eq + 1);
							$pos += $len;
						}
					}
					continue;
				}
				if($long_name !== null) { $name = $long_name; $long_name = null; }
				if(isset($pax['path'])) $name = $pax['path'];
				if(isset($pax['size'])) {
					$size = (int)$pax['size'];
					$padded = (int)(ceil($size / 512) * 512);
				}
				$pax = array(); $long_link = null;

				switch($flag) {
					case '0': case "\0": case '7': $etype = 'file'; break;
					case '5': $etype = 'dir'; break;
					case '1': $etype = 'hardlink'; break;
					case '2': $etype = 'symlink'; break;
					case 'S': throw new deploy_archive_error('Sparse-Dateien im tar-Archiv werden nicht unterstützt');
					default: $etype = 'special';
				}
				if($etype === 'dir' && substr($name, -1) !== '/') $name .= '/';
				$entry = array('name' => $name, 'type' => $etype, 'size' => ($etype === 'file') ? $size : 0, 'csize' => 0, 'mtime' => $mtime);
				$unread = $padded; // bytes of data + padding still in the stream
				$reader = null;
				if($etype === 'file') {
					$reader = function() use ($fp, $size, &$unread) {
						$left = $size;
						while($left > 0) {
							$chunk = fread($fp, min(1048576, $left));
							if($chunk === false || $chunk === '') {
								if(feof($fp)) throw new deploy_archive_error('tar-Archiv ist abgeschnitten');
								continue;
							}
							$left -= strlen($chunk);
							$unread -= strlen($chunk);
							yield $chunk;
						}
					};
				}
				$ret = $callback($entry, $reader);
				// skip what the callback did not read (padding, or data of skipped entries)
				while($unread > 0) {
					$chunk = fread($fp, min(1048576, $unread));
					if($chunk === false || $chunk === '') throw new deploy_archive_error('tar-Archiv ist abgeschnitten');
					$unread -= strlen($chunk);
				}
				if($ret === false) break;
			}
		} finally {
			fclose($fp);
		}
	}

	/* ------------------------------------------------------------------ */
	/* scan: listing + checks + probes, no writes                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Read the whole archive and check it. Never throws for content problems: they
	 * are collected in 'errors' (the archive must not be unpacked then).
	 */
	public static function scan($path, $limits = null) {
		if($limits === null) $limits = self::default_limits();
		$result = array(
			'type' => false, 'packed_size' => @filesize($path), 'entries' => 0, 'files' => 0, 'dirs' => 0,
			'total_size' => 0, 'junk' => 0, 'top' => array(), 'root_files' => 0, 'has_php' => false,
			'paths' => array(), 'probes' => array(), 'sql' => array(), 'largest' => array(),
			'errors' => array(), 'warnings' => array(), 'sample' => array(),
		);
		$type = self::detect_type($path);
		$result['type'] = $type;
		if($type === false) {
			$result['errors'][] = 'Keine ZIP- oder tar.gz-Datei.';
			return $result;
		}
		$seen = array();
		$max_errors = 20;
		try {
			self::walk($path, $type, function($e, $read) use (&$result, &$seen, $limits, $max_errors) {
				$result['entries']++;
				if($result['entries'] > $limits['max_entries']) {
					$result['errors'][] = 'Mehr als '.$limits['max_entries'].' Einträge im Archiv.';
					return false;
				}
				try {
					list($p, $is_dir) = self::normalize_name($e['name'], $limits);
				} catch(deploy_archive_error $ex) {
					$result['errors'][] = $ex->getMessage();
					return count($result['errors']) < $max_errors;
				}
				if($p === '') return true;
				if(self::is_junk($p)) { $result['junk']++; return true; }
				if($e['type'] === 'symlink') { $result['errors'][] = 'Symlink im Archiv: '.$p; return count($result['errors']) < $max_errors; }
				if($e['type'] === 'hardlink') { $result['errors'][] = 'Hardlink im Archiv: '.$p; return count($result['errors']) < $max_errors; }
				if($e['type'] === 'special') { $result['errors'][] = 'Gerätedatei/FIFO im Archiv: '.$p; return count($result['errors']) < $max_errors; }
				$is_dir = $is_dir || $e['type'] === 'dir';
				$key = $p.($is_dir ? '/' : '');
				if(isset($seen[$p])) {
					if($is_dir && $seen[$p] === 'd') return true; // repeated dir entry is harmless
					$result['errors'][] = 'Doppelter Eintrag im Archiv: '.$p;
					return count($result['errors']) < $max_errors;
				}
				$seen[$p] = $is_dir ? 'd' : 'f';
				$parts = explode('/', $p);
				$result['top'][$parts[0]] = true;
				$depth = count($parts);
				if($is_dir) {
					$result['dirs']++;
				} else {
					$result['files']++;
					if($depth == 1) $result['root_files']++;
					$result['total_size'] += $e['size'];
					if($result['total_size'] > $limits['max_total_size']) {
						$result['errors'][] = 'Entpackt größer als '.self::human($limits['max_total_size']).'.';
						return false;
					}
					if(preg_match('/\.(php|phtml|php[0-9])$/i', $p)) $result['has_php'] = true;
					if(preg_match('/\.sql(\.gz)?$/i', $p) && $depth <= 2) $result['sql'][$p] = $e['size'];
					if(count($result['largest']) < 5 || $e['size'] > min($result['largest'])) {
						$result['largest'][$p] = $e['size'];
						arsort($result['largest']);
						$result['largest'] = array_slice($result['largest'], 0, 5, true);
					}
					if($depth <= self::PROBE_MAX_DEPTH && in_array(end($parts), self::PROBE_FILES, true) && $e['size'] <= self::PROBE_MAX_SIZE && $read) {
						$data = '';
						foreach($read() as $chunk) {
							$data .= $chunk;
							if(strlen($data) > self::PROBE_MAX_SIZE) break;
						}
						$result['probes'][$p] = substr($data, 0, self::PROBE_MAX_SIZE);
					}
				}
				if($depth <= self::PATH_MAX_DEPTH) $result['paths'][$key] = true;
				if(count($result['sample']) < 200) $result['sample'][] = $key;
				return true;
			});
		} catch(deploy_archive_error $ex) {
			$result['errors'][] = $ex->getMessage();
		} catch(Throwable $ex) {
			$result['errors'][] = 'Archiv kann nicht gelesen werden: '.$ex->getMessage();
		}
		$result['top'] = array_keys($result['top']);
		sort($result['top']);
		if($result['packed_size'] > 0 && $result['total_size'] / $result['packed_size'] > $limits['max_ratio'] && $result['total_size'] > 104857600) {
			$result['errors'][] = 'Kompressionsverhältnis über '.$limits['max_ratio'].':1 (Zip-Bombe?).';
		}
		if($result['files'] == 0 && empty($result['errors'])) $result['errors'][] = 'Das Archiv enthält keine Dateien.';
		// single top level directory without files next to it: offer to strip it
		$result['strip_candidate'] = (count($result['top']) == 1 && $result['root_files'] == 0 && $result['dirs'] > 0) ? $result['top'][0] : '';
		if($result['junk'] > 0) $result['warnings'][] = $result['junk'].' Systemdatei(en) (__MACOSX, .DS_Store, Thumbs.db) werden ausgelassen.';
		return $result;
	}

	/**
	 * Paths and probes relative to the root that will be deployed ('' or the
	 * stripped top level directory).
	 */
	public static function view($scan, $root) {
		$paths = array(); $probes = array(); $sql = array();
		$prefix = ($root === '') ? '' : $root.'/';
		$plen = strlen($prefix);
		foreach($scan['paths'] as $p => $x) {
			if($plen && strncmp($p, $prefix, $plen) !== 0) continue;
			$rel = substr($p, $plen);
			if($rel === '' || $rel === false) continue;
			$paths[$rel] = true;
		}
		foreach($scan['probes'] as $p => $c) {
			if($plen && strncmp($p, $prefix, $plen) !== 0) continue;
			$probes[substr($p, $plen)] = $c;
		}
		foreach($scan['sql'] as $p => $s) {
			if($plen && strncmp($p, $prefix, $plen) !== 0) continue;
			$rel = substr($p, $plen);
			if(strpos($rel, '/') === false) $sql[$rel] = $s;
		}
		return array('paths' => $paths, 'probes' => $probes, 'sql' => $sql);
	}

	/* ------------------------------------------------------------------ */
	/* extract                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Unpack into $dest (must exist and be empty). Only regular files and
	 * directories are created, files 0644, directories 0755.
	 * $opts: max_bytes (hard limit for the written bytes, e.g. free quota),
	 *        progress (callable(files, bytes))
	 * @return array files, dirs, bytes
	 */
	public static function extract($path, $dest, $limits = null, $opts = array()) {
		if($limits === null) $limits = self::default_limits();
		$type = self::detect_type($path);
		if($type === false) throw new deploy_archive_error('Keine ZIP- oder tar.gz-Datei.');
		if(!is_dir($dest) || is_link($dest)) throw new deploy_archive_error('Zielverzeichnis fehlt');
		$entries = @scandir($dest);
		if($entries === false || count($entries) > 2) throw new deploy_archive_error('Zielverzeichnis ist nicht leer');
		$dest = rtrim($dest, '/');
		$max_bytes = isset($opts['max_bytes']) && $opts['max_bytes'] > 0 ? min($opts['max_bytes'], $limits['max_total_size']) : $limits['max_total_size'];
		$progress = isset($opts['progress']) ? $opts['progress'] : null;
		$stats = array('files' => 0, 'dirs' => 0, 'bytes' => 0, 'entries' => 0, 'skipped' => 0);
		$seen = array();
		$last_progress = 0;
		$old_umask = umask(022);
		try {
			self::walk($path, $type, function($e, $read) use (&$stats, &$seen, $dest, $limits, $max_bytes, $progress, &$last_progress) {
				$stats['entries']++;
				if($stats['entries'] > $limits['max_entries']) throw new deploy_archive_error('Mehr als '.$limits['max_entries'].' Einträge im Archiv.');
				list($p, $is_dir) = self::normalize_name($e['name'], $limits);
				if($p === '') return true;
				if(self::is_junk($p)) { $stats['skipped']++; return true; }
				if($e['type'] === 'symlink') throw new deploy_archive_error('Symlink im Archiv: '.$p);
				if($e['type'] === 'hardlink') throw new deploy_archive_error('Hardlink im Archiv: '.$p);
				if($e['type'] === 'special') throw new deploy_archive_error('Gerätedatei/FIFO im Archiv: '.$p);
				$is_dir = $is_dir || $e['type'] === 'dir';
				if(isset($seen[$p])) {
					if($is_dir && $seen[$p] === 'd') return true;
					throw new deploy_archive_error('Doppelter Eintrag im Archiv: '.$p);
				}
				$seen[$p] = $is_dir ? 'd' : 'f';
				$target = $dest.'/'.$p;
				if($is_dir) {
					self::mkdir_inside($dest, $p, $seen);
					$stats['dirs']++;
					return true;
				}
				$parent = dirname($p);
				if($parent !== '.') self::mkdir_inside($dest, $parent, $seen);
				$fh = @fopen($target, 'xb');
				if(!$fh) {
					$err = error_get_last();
					if($err && stripos($err['message'], 'quota') !== false) throw new deploy_archive_error('Quota überschritten beim Schreiben von '.$p);
					throw new deploy_archive_error('Datei kann nicht angelegt werden: '.$p);
				}
				$written = 0;
				try {
					foreach($read() as $chunk) {
						$written += strlen($chunk);
						if($written > $e['size']) throw new deploy_archive_error('Eintrag größer als im Archiv angegeben: '.$p);
						if($stats['bytes'] + $written > $max_bytes) throw new deploy_archive_error('Entpackte Größe überschreitet das Limit von '.self::human($max_bytes).'.');
						$len = strlen($chunk);
						$res = @fwrite($fh, $chunk);
						if($res !== $len) {
							$err = error_get_last();
							$msg = ($err && stripos($err['message'], 'quota') !== false) ? 'Quota überschritten' : 'Schreibfehler (Platte voll oder Quota?)';
							throw new deploy_archive_error($msg.' bei '.$p);
						}
					}
					if($written != $e['size']) throw new deploy_archive_error('Eintrag kleiner als im Archiv angegeben: '.$p);
				} finally {
					fclose($fh);
				}
				@chmod($target, 0644);
				if($e['mtime'] > 0) @touch($target, $e['mtime']);
				$stats['files']++;
				$stats['bytes'] += $written;
				if($progress && (microtime(true) - $last_progress > 1)) {
					$last_progress = microtime(true);
					call_user_func($progress, $stats['files'], $stats['bytes']);
				}
				return true;
			});
		} finally {
			umask($old_umask);
		}
		if($progress) call_user_func($progress, $stats['files'], $stats['bytes']);
		return $stats;
	}

	private static function mkdir_inside($dest, $rel, &$seen) {
		$cur = $dest;
		foreach(explode('/', $rel) as $seg) {
			$cur .= '/'.$seg;
			if(is_link($cur)) throw new deploy_archive_error('Unerwarteter Symlink beim Entpacken: '.$rel);
			if(is_dir($cur)) continue;
			if(file_exists($cur)) throw new deploy_archive_error('Datei und Verzeichnis mit gleichem Namen: '.$rel);
			if(!@mkdir($cur, 0755)) throw new deploy_archive_error('Verzeichnis kann nicht angelegt werden: '.$rel);
			@chmod($cur, 0755);
		}
	}

	/* ------------------------------------------------------------------ */
	/* tree helpers (unpacked releases, git checkouts)                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Walk a directory tree without following links. Returns
	 * array(files, dirs, bytes, bad => list of non regular entries).
	 */
	public static function scan_tree($root, $collect_paths = false, $max_depth = self::PATH_MAX_DEPTH) {
		$res = array('files' => 0, 'dirs' => 0, 'bytes' => 0, 'bad' => array(), 'paths' => array(), 'probes' => array(), 'has_php' => false, 'sql' => array());
		$stack = array('');
		while($stack) {
			$rel = array_pop($stack);
			$dir = ($rel === '') ? $root : $root.'/'.$rel;
			$dh = @opendir($dir);
			if(!$dh) { $res['bad'][] = $rel.' (nicht lesbar)'; continue; }
			while(($n = readdir($dh)) !== false) {
				if($n === '.' || $n === '..') continue;
				$p = ($rel === '') ? $n : $rel.'/'.$n;
				$full = $root.'/'.$p;
				$st = @lstat($full);
				if($st === false) { $res['bad'][] = $p.' (nicht lesbar)'; continue; }
				$mode = $st['mode'] & 0170000;
				$depth = substr_count($p, '/') + 1;
				if($mode == 0040000) {
					$res['dirs']++;
					$stack[] = $p;
					if($collect_paths && $depth <= $max_depth) $res['paths'][$p.'/'] = true;
				} elseif($mode == 0100000) {
					$res['files']++;
					$res['bytes'] += $st['size'];
					if(preg_match('/\.(php|phtml|php[0-9])$/i', $n)) $res['has_php'] = true;
					if($collect_paths) {
						if($depth <= $max_depth) $res['paths'][$p] = true;
						if($depth <= self::PROBE_MAX_DEPTH && in_array($n, self::PROBE_FILES, true) && $st['size'] <= self::PROBE_MAX_SIZE) {
							$res['probes'][$p] = (string)@file_get_contents($full);
						}
						if($depth == 1 && preg_match('/\.sql(\.gz)?$/i', $n)) $res['sql'][$p] = $st['size'];
					}
				} else {
					$kind = ($mode == 0120000) ? 'Symlink' : 'Sonderdatei';
					$res['bad'][] = $p.' ('.$kind.')';
				}
			}
			closedir($dh);
		}
		return $res;
	}

	/** chmod 0755 / 0644 for a whole tree, never following links */
	public static function normalize_modes($root) {
		$stack = array($root);
		while($stack) {
			$dir = array_pop($stack);
			@chmod($dir, 0755);
			$dh = @opendir($dir);
			if(!$dh) continue;
			while(($n = readdir($dh)) !== false) {
				if($n === '.' || $n === '..') continue;
				$full = $dir.'/'.$n;
				if(is_link($full)) continue;
				if(is_dir($full)) $stack[] = $full;
				elseif(is_file($full)) @chmod($full, 0644);
			}
			closedir($dh);
		}
	}

	/**
	 * Replace files that are identical in the previous release by hardlinks, so
	 * that several releases cost little more than one. Only same size + same
	 * content, both regular files, never links.
	 * @return int bytes saved
	 */
	public static function dedupe($root, $prev_root) {
		if($prev_root === '' || !is_dir($prev_root)) return 0;
		$saved = 0;
		$stack = array('');
		while($stack) {
			$rel = array_pop($stack);
			$dir = ($rel === '') ? $root : $root.'/'.$rel;
			$dh = @opendir($dir);
			if(!$dh) continue;
			while(($n = readdir($dh)) !== false) {
				if($n === '.' || $n === '..') continue;
				$p = ($rel === '') ? $n : $rel.'/'.$n;
				$a = $root.'/'.$p;
				$b = $prev_root.'/'.$p;
				$sa = @lstat($a);
				if($sa === false) continue;
				$ma = $sa['mode'] & 0170000;
				if($ma == 0040000) { $stack[] = $p; continue; }
				if($ma != 0100000 || $sa['size'] == 0) continue;
				$sb = @lstat($b);
				if($sb === false || ($sb['mode'] & 0170000) != 0100000) continue;
				if($sb['size'] != $sa['size'] || ($sb['dev'] == $sa['dev'] && $sb['ino'] == $sa['ino'])) continue;
				if(!self::same_content($a, $b)) continue;
				$tmp = $a.'.dedupe-'.getmypid();
				if(@link($b, $tmp)) {
					if(@rename($tmp, $a)) $saved += $sa['size'];
					else @unlink($tmp);
				}
			}
			closedir($dh);
		}
		return $saved;
	}

	private static function same_content($a, $b) {
		$fa = @fopen($a, 'rb'); $fb = @fopen($b, 'rb');
		if(!$fa || !$fb) { if($fa) fclose($fa); if($fb) fclose($fb); return false; }
		$same = true;
		while(!feof($fa) || !feof($fb)) {
			if(fread($fa, 262144) !== fread($fb, 262144)) { $same = false; break; }
		}
		fclose($fa); fclose($fb);
		return $same;
	}

	public static function human($bytes) {
		$bytes = (float)$bytes;
		$units = array('B', 'KB', 'MB', 'GB', 'TB');
		$i = 0;
		while($bytes >= 1024 && $i < count($units) - 1) { $bytes /= 1024; $i++; }
		return ($i == 0 ? (int)$bytes : number_format($bytes, $bytes < 10 ? 1 : 0, ',', '.')).' '.$units[$i];
	}
}
