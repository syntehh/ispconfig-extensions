<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Menu entry in the "Sites" module, inside the "Databases" group. Included by
 * common.php::include_menu_dir_files() after the module's
 * own module.conf.php has built $module['nav'].
 */

// get_client_limit() returns -1 for the admin, 0 when the client has no Redis
if($app->auth->get_client_limit($app->auth->get_user_id(), 'redisinst') != 0) {

	$redisinst_item = array(
		'title'   => 'Redis',
		'target'  => 'content',
		'link'    => 'sites/redisinst_instance_list.php',
		'html_id' => 'redisinst_instance_list'
	);

	//* The core names the group 'Database' (translated to "Datenbanken" / "Databases")
	$redisinst_added = false;
	if(isset($module['nav']) && is_array($module['nav'])) {
		foreach($module['nav'] as $redisinst_key => $redisinst_group) {
			if(isset($redisinst_group['title']) && $redisinst_group['title'] == 'Database') {
				$module['nav'][$redisinst_key]['items'][] = $redisinst_item;
				$redisinst_added = true;
				break;
			}
		}
	}

	//* Client without MySQL databases but with Redis: create the group,
	//  right after "Websites" where the core would have put it.
	if(!$redisinst_added) {
		$redisinst_group = array('title' => 'Database', 'open' => 1, 'items' => array($redisinst_item));
		$redisinst_pos = 0;
		if(isset($module['nav']) && is_array($module['nav'])) {
			foreach(array_values($module['nav']) as $redisinst_i => $redisinst_g) {
				if(isset($redisinst_g['title']) && $redisinst_g['title'] == 'Websites') {
					$redisinst_pos = $redisinst_i + 1;
					break;
				}
			}
		} else {
			$module['nav'] = array();
		}
		array_splice($module['nav'], $redisinst_pos, 0, array($redisinst_group));
	}

	unset($redisinst_item, $redisinst_added, $redisinst_key, $redisinst_group, $redisinst_pos, $redisinst_i, $redisinst_g);
}
