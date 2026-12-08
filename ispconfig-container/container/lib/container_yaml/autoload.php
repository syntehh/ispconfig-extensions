<?php
// Minimal loader for the bundled symfony/yaml (MIT, see Yaml/LICENSE).
// Used instead of Composer so the extension has no external dependencies.
if(!class_exists('Symfony\\Component\\Yaml\\Yaml', false)) {
	if(!function_exists('trigger_deprecation')) require __DIR__.'/deprecation-contracts/function.php';
	spl_autoload_register(function($class) {
		$prefix = 'Symfony\\Component\\Yaml\\';
		if(strncmp($class, $prefix, strlen($prefix)) !== 0) return;
		$rel = str_replace('\\', '/', substr($class, strlen($prefix)));
		if(strpos($rel, '..') !== false) return;
		$file = __DIR__.'/Yaml/'.$rel.'.php';
		if(is_file($file)) require $file;
	});
}
