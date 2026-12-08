<?php
/**
 * localca - download the CA certificate (PEM .crt or DER .cer).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/localca_panel.inc.php';

localca_panel::require_admin();
$ca = localca_lib::active_ca($app->db);
if(!$ca) { header('HTTP/1.1 404 Not Found'); die('No CA.'); }
$file = preg_replace('/[^a-z0-9]+/', '-', strtolower($ca['name']));
$file = trim($file, '-');
if($file === '') $file = 'ispconfig-localca';
$pem = trim($ca['cert'])."\n";
if(isset($_GET['fmt']) && $_GET['fmt'] == 'der') {
	$b64 = preg_replace('/-----[^-]+-----|\s+/', '', $pem);
	$data = base64_decode($b64);
	header('Content-Type: application/pkix-cert');
	header('Content-Disposition: attachment; filename="'.$file.'.cer"');
} else {
	$data = $pem;
	header('Content-Type: application/x-x509-ca-cert');
	header('Content-Disposition: attachment; filename="'.$file.'.crt"');
}
header('Content-Length: '.strlen($data));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo $data;
