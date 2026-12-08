<?php

/**
 * phpversions - Interface-Plugin.
 *
 * Hängt sich in den Template-Hook vor dem Feld "PHP-Version" des Website-Formulars
 * (Webseite, Subdomain/Aliasdomain als Vhost) und gibt die erkannten Versionen plus
 * ein kleines Skript aus. Das Skript
 *  - beschriftet die Optionen als "PHP 8.4 (8.4.27)",
 *  - sortiert sie nach Version, System-PHP ans Ende (einstellbar),
 *  - wendet dasselbe auf die Liste an, die ISPConfig beim Wechsel von Server oder
 *    PHP-Modus per AJAX nachlädt (jQuery.ajaxPrefilter / dataFilter),
 *  - erhält dabei die Vorauswahl von ISPConfig (neue Website: wie bisher der erste
 *    Eintrag in ISPConfig-Reihenfolge, bestehende Website: die gespeicherte Version).
 * Am gespeicherten Wert (server_php_id) ändert sich nichts.
 */
class phpversions_interface_plugin {

	var $plugin_name = 'phpversions_interface_plugin';
	var $class_name = 'phpversions_interface_plugin';

	function onLoad() {
		global $app;
		$app->plugin->registerEvent('sites:web_vhost_domain:field_server_php_id', $this->plugin_name, 'field_server_php_id');
	}

	function field_server_php_id($event_name, $data) {
		global $app;


		$app->uses('phpversions');
		$form_data = $app->phpversions->get_form_data();

		// JSON_HEX_* : keine spitzen Klammern, Quotes oder & im Ausgabetext. Die Hook-Ausgabe
		// wird vom Template-Parser verarbeitet und darf weder Template-Tags noch PHP-Tags enthalten.
		$json = json_encode($form_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
		if($json === false) return '';

		$js = file_get_contents(dirname(__FILE__).'/phpversions_interface.js');
		if($js === false || strpos($js, '<?') !== false || stripos($js, 'tmpl_') !== false || stripos($js, '</script') !== false) return '';

		return '<script type="text/javascript">(function(){var PHPVERSIONS_DATA='.$json.";\n".$js."\n})();</script>\n";
	}
}
