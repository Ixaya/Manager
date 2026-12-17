<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
| -------------------------------------------------------------------------
| Authorization providers
| -------------------------------------------------------------------------
| class => file. Each class implements MGR_Auth_provider, and the bootstrap
| registers it on every request (MGR_Bootstrap::auth). Empty by default:
| without an entry, each route keeps deciding on its own group/level gate.
|
| $config['auth_providers'] = [
| 	'Rbac_auth_provider' => APPPATH . 'modules/rbac/libraries/Rbac_auth_provider.php',
| ];
*/

$config['auth_providers'] = [];
