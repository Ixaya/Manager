<?php

defined('BASEPATH') or exit('No direct script access allowed');

$hook = [];
if (file_exists(MGRPATH . 'config/hooks.php')) {
	include MGRPATH . 'config/hooks.php';
}

/*
| -----------------------------------------------------------------------
| Authorization providers (MGR_Auth seam)
| -----------------------------------------------------------------------
| Registers what application/config/auth.php lists under `auth_providers`
| (class => file) on the seam. Without an entry there, it does nothing and
| every route keeps deciding on its own group/level gate.
| -----------------------------------------------------------------------
*/
$hook['post_controller_constructor'][] = [
	'class'    => 'MGR_Bootstrap',
	'function' => 'auth',
	'filename' => 'MGR_Bootstrap.php',
	'filepath' => APPMGRPATH . 'hooks/',
];

/*
| -----------------------------------------------------------------------
| MGR Framework Bootstrap (optional)
| -----------------------------------------------------------------------
| Uncomment if you need to force-load MGR libraries into memory before
| any controller runs — for example if a library is used in a base
| controller constructor or another hook.
|
| By default MGR libraries are lazy-loaded via $this->load->library()
| which is preferred. Only use this if you have a specific early-load need.
| -----------------------------------------------------------------------
*/

// $hook['pre_controller'][] = [
// 	'class'    => 'MGR_Bootstrap',
// 	'function' => 'init',
// 	'filename' => 'MGR_Bootstrap.php',
// 	'filepath' => APPMGRPATH . 'hooks/',
// ];
