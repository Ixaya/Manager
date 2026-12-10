<?php

defined('BASEPATH') or exit('No direct script access allowed');

// require_once: the bootstrap hook force-loads system/libraries/MGR_*.php
// before any controller runs, so a plain require would redeclare the class.
require_once dirname(__FILE__) . '/../../libraries/MGR_Module_lib.php';

class Module_lib extends MGR_Module_lib
{
}
