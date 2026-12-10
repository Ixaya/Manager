<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Module registry
|--------------------------------------------------------------------------
|
| $config['modules_registry'] turns the registry on. While it is FALSE — the
| default — modules behave exactly as they did before it existed: a module is
| active because its folder is there. With it TRUE, only the modules listed in
| $config['modules'] route and migrate.
|
| $config['modules'] lists the enabled modules, keyed by module name:
|
|	$config['modules'] = [
|		'verify' => ['enabled' => true],
|	];
|
| $config['modules_strict'] decides what a refused module answers: FALSE (the
| default) is a 404, TRUE is a 503. Either way every refusal is logged with the
| module and the reason, and the rest of the application keeps serving.
|
| A project overrides these values in its own application/config/modules.php.
|
*/
$config['modules_registry'] = false;
$config['modules_strict']   = false;
$config['modules']          = [];
