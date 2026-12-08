<?php
/**
 * ISPConfig extension "deploy": download of an exported release (admin only).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/deploy_panel.inc.php';

if(!isset($_SESSION['s']['user']) || !$app->auth->is_admin()) { http_response_code(403); die('Nur für Administratoren.'); }
$t = isset($_GET['t']) ? (string)$_GET['t'] : '';
if(empty($_SESSION['deploy_token']) || !hash_equals($_SESSION['deploy_token'], $t)) { http_response_code(403); die('Sitzung abgelaufen.'); }
session_write_close();

$job_id = isset($_GET['job']) ? (int)$_GET['job'] : 0;
$job = $app->db->queryOneRecord("SELECT job_id, type, status, result FROM deploy_job WHERE job_id = ?", $job_id);
if(!$job || $job['type'] !== 'export' || $job['status'] !== 'success') { http_response_code(404); die('Export nicht gefunden.'); }
$res = json_decode((string)$job['result'], true);
$file = deploy_common::SPOOL.'/exports/'.(int)$job['job_id'].'.zip';
if(!is_file($file) || is_link($file)) { http_response_code(410); die('Die ZIP-Datei ist nicht mehr vorhanden (wird nach 2 Stunden gelöscht).'); }
$name = preg_replace('/[^A-Za-z0-9._\-]/', '_', isset($res['name']) ? $res['name'] : 'release.zip');
while(ob_get_level()) ob_end_clean();
header_remove('Pragma');
header('Content-Type: application/zip');
header('Content-Length: '.filesize($file));
header('Content-Disposition: attachment; filename="'.$name.'"');
header('Cache-Control: private, no-store');
readfile($file);
