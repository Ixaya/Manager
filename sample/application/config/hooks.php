<?php

defined('BASEPATH') or exit('No direct script access allowed');

$hook = [];
if (file_exists(MGRPATH . 'config/hooks.php')) {
	include MGRPATH . 'config/hooks.php';
}

/*
| -----------------------------------------------------------------------
| MGR Framework Bootstrap (optional)
| -----------------------------------------------------------------------
| Three registrations, three jobs — enable any combination.

| locations() runs on pre_system and registers the repository's modules/
| directory as a module location, so first-party modules route. It has to
| run before the router is built: MX resolves the request in the router's
| constructor, which is earlier than pre_controller.

| init() runs on pre_controller and force-loads the MGR libraries before
| any controller is built, for the case where a base controller's
| constructor needs one before lazy loading could reach it. By default MGR
| libraries are lazy-loaded via $this->load->library(), which is
| preferred; only use this if you have a specific early-load need.

| modules() runs on post_controller_constructor and carries the module
| registry: it activates the modules listed in application/config/modules.php
| and answers 404 for a module that is not enabled. It needs the controller
| to exist, which pre_controller does not have. It does nothing while
| modules_registry is off, so registering it on its own changes nothing.
| -----------------------------------------------------------------------
*/

// $hook['pre_system'][] = [
// 	'class'    => 'MGR_Bootstrap',
// 	'function' => 'locations',
// 	'filename' => 'MGR_Bootstrap.php',
// 	'filepath' => APPMGRPATH . 'hooks/',
// ];

// $hook['pre_controller'][] = [
// 	'class'    => 'MGR_Bootstrap',
// 	'function' => 'init',
// 	'filename' => 'MGR_Bootstrap.php',
// 	'filepath' => APPMGRPATH . 'hooks/',
// ];

// $hook['post_controller_constructor'][] = [
// 	'class'    => 'MGR_Bootstrap',
// 	'function' => 'modules',
// 	'filename' => 'MGR_Bootstrap.php',
// 	'filepath' => APPMGRPATH . 'hooks/',
// ];
