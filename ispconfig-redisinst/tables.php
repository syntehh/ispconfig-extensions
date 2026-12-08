<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Read by the core extension_module (server/mods-available/extension_module.inc.php).
 * For every table listed here the server raises the events
 * <table>_insert, <table>_update and <table>_delete when the datalog is processed.
 */
$tables = array('redisinst_instance');
