<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Module registry (this project's policy)
|--------------------------------------------------------------------------
|
| The registry is OFF by default. While it is off, a module is active because
| its folder exists — exactly the behaviour of a project that has never heard
| of this file. Turn it on to make the list below the only thing that decides
| what routes and what migrates.
|
| Every module needs a module.json at its root; `manager/tools modules verify`
| reports the ones that are missing or invalid.
|
*/

$config['modules_registry'] = false;

/*
|--------------------------------------------------------------------------
| Enabled modules
|--------------------------------------------------------------------------
|
| Only modules listed here with enabled => TRUE route and migrate once the
| registry is on. A module that ships a broken manifest never activates, no
| matter what this list says, and the reason is logged.
|
| The three modules of this scaffold plus the framework's own package module
| are listed so that flipping modules_registry above keeps the project whole.
|
*/
$config['modules'] = [
	'admin'   => ['enabled' => true],
	'auth'    => ['enabled' => true],
	'cron'    => ['enabled' => true],
	'manager' => ['enabled' => true],
];

/*
|--------------------------------------------------------------------------
| Strict mode
|--------------------------------------------------------------------------
|
| FALSE: a request for a module that is not enabled answers 404.
| TRUE:  it answers 503 instead, so a misconfigured install fails loudly
|        instead of looking like a missing page.
|
*/
$config['modules_strict'] = false;
