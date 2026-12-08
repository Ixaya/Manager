<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| HTTP protocol
|--------------------------------------------------------------------------
|
| Set to force the use of HTTPS for REST API calls
|
*/
$config['force_https'] = false;

/*
|--------------------------------------------------------------------------
| REST Output Format
|--------------------------------------------------------------------------
|
| The default format of the response
|
| 'array':	  Array data structure
| 'csv':		Comma separated file
| 'json':	   Uses json_encode(). Note: If a GET query string
|			   called 'callback' is passed, then jsonp will be returned
| 'html'		HTML using the table library in CodeIgniter
| 'php':		Uses var_export()
| 'serialized':  Uses serialize()
| 'xml':		Uses simplexml_load_string()
|
*/
$config['rest_default_format'] = 'json';

/*
|--------------------------------------------------------------------------
| REST Supported Output Formats
|--------------------------------------------------------------------------
|
| The following setting contains a list of the supported/allowed formats.
| You may remove those formats that you don't want to use.
| If the default format $config['rest_default_format'] is missing within
| $config['rest_supported_formats'], it will be added silently during
| REST_Controller initialization.
|
*/
$config['rest_supported_formats'] = [
	'json',
	'array',
	'csv',
	'html',
	'jsonp',
	'php',
	'serialized',
	'xml',
];

/*
|--------------------------------------------------------------------------
| REST Status Field Name
|--------------------------------------------------------------------------
|
| The field name for the status inside the response
|
*/
$config['rest_status_field_name'] = 'status';

/*
|--------------------------------------------------------------------------
| REST Message Field Name
|--------------------------------------------------------------------------
|
| The field name for the message inside the response
|
*/
$config['rest_message_field_name'] = 'error';

/*
|--------------------------------------------------------------------------
| Enable Emulate Request
|--------------------------------------------------------------------------
|
| Should we enable emulation of the request (e.g. used in Mootools request)
|
*/
$config['enable_emulate_request'] = false;

/*
|--------------------------------------------------------------------------
| REST Realm
|--------------------------------------------------------------------------
|
| Name of the password protected REST API displayed on login dialogs
|
| e.g: My Secret REST API
|
*/
$config['rest_realm'] = 'MANAGER_API';

/*
|--------------------------------------------------------------------------
| REST Login
|--------------------------------------------------------------------------
|
| Set to specify the REST API requires to be logged in
|
| FALSE	 No login required
| 'basic'   Unsecure login
| 'digest'  More secure login
| 'session' Check for a PHP session variable. See 'auth_source' to set the
|		   authorization key
|
*/
$config['rest_auth'] = false;

/*
|--------------------------------------------------------------------------
| REST Login Source
|--------------------------------------------------------------------------
|
| Is login required and if so, the user store to use
|
| ''		Use config based users or wildcard testing
| 'ldap'	Use LDAP authentication
| 'library' Use a authentication library
|
| Note: If 'rest_auth' is set to 'session' then change 'auth_source' to the name of the session variable
|
*/
$config['auth_source'] = 'ldap';

/*
|--------------------------------------------------------------------------
| Allow Authentication and API Keys
|--------------------------------------------------------------------------
|
| Where you wish to have Basic, Digest or Session login, but also want to use API Keys (for limiting
| requests etc), set to TRUE;
|
*/
$config['allow_auth_and_keys'] = false;

/*
|--------------------------------------------------------------------------
| REST Login Class and Function
|--------------------------------------------------------------------------
|
| If library authentication is used define the class and function name
|
| The function should accept two parameters: class->function($username, $password)
| In other cases override the function _perform_library_auth in your controller
|
| For digest authentication the library function should return already a stored
| md5(username:restrealm:password) for that username
|
| e.g: md5('admin:REST API:1234') = '1e957ebc35631ab22d5bd6526bd14ea2'
|
*/
$config['auth_library_class'] = '';
$config['auth_library_function'] = '';

/*
|--------------------------------------------------------------------------
| Override auth types for specific class/method
|--------------------------------------------------------------------------
|
| Set specific authentication types for methods within a class (controller)
|
| Set the following examples in each class above the parent __construct.
| Any methods not set will use the default 'rest_auth' config value.
|
| e.g:
|
|		   $this->methods['*']['auth_override'] = 'none';
|		   $this->methods['deals_get']['auth_override'] = 'digest';
|		   $this->methods['accounts_get']['auth_override'] = 'basic';
|		   $this->methods['index_get']['auth_override'] = 'allow';
|
| The key is the controller method that runs, '{segment}_{verb}', the same key group_methods uses; it follows the dispatch, so 'users.json' resolves to 'users_get' and '/123' to 'index_get'. An asterisk may also be used to specify an authentication method for an entire classes methods. The legacy shapes $this->methods['deals'] and $this->methods['accounts']['get'] still work but are deprecated; when both are set the resolved key wins.
| Acceptable values are; 'none', 'allow', 'digest' and 'basic'.
|
*/

/*
|--------------------------------------------------------------------------
| REST Login Usernames
|--------------------------------------------------------------------------
|
| Array of usernames and passwords for login, if ldap is configured this is ignored
|
*/
// $config['rest_valid_logins'] = ['admin' => '1234'];

/*
|--------------------------------------------------------------------------
| Global IP Whitelisting
|--------------------------------------------------------------------------
|
| Limit connections to your REST server to whitelisted IP addresses
|
| Usage:
| 1. Set to TRUE and select an auth option for extreme security (client's IP
|	address must be in whitelist and they must also log in)
| 2. Set to TRUE with auth set to FALSE to allow whitelisted IPs access with no login
| 3. Set to FALSE but set '$this->methods' to 'whitelist' to
|	restrict certain methods to IPs in your whitelist
|
*/
$config['rest_ip_whitelist_enabled'] = false;

/*
|--------------------------------------------------------------------------
| REST IP Whitelist
|--------------------------------------------------------------------------
|
| Limit connections to your REST server with a comma separated
| list of IP addresses
|
| e.g: '123.456.789.0, 987.654.32.1'
|
| 127.0.0.1 and 0.0.0.0 are allowed by default
|
*/
$config['rest_ip_whitelist'] = '';

/*
|--------------------------------------------------------------------------
| Global IP Blacklisting
|--------------------------------------------------------------------------
|
| Prevent connections to the REST server from blacklisted IP addresses
|
| Usage:
| 1. Set to TRUE and add any IP address to 'rest_ip_blacklist'
|
*/
$config['rest_ip_blacklist_enabled'] = false;

/*
|--------------------------------------------------------------------------
| REST IP Blacklist
|--------------------------------------------------------------------------
|
| Prevent connections from the following IP addresses
|
| e.g: '123.456.789.0, 987.654.32.1'
|
*/
$config['rest_ip_blacklist'] = '';

/*
|--------------------------------------------------------------------------
| REST Database Group
|--------------------------------------------------------------------------
|
| Connect to a database group for keys, logging, etc. It will only connect
| if you have any of these features enabled
| '' is the main handle, shared with Models; a group name opens its own session.
|
*/
$config['rest_database_group'] = '';

/*
|--------------------------------------------------------------------------
| REST API Keys Table Name
|--------------------------------------------------------------------------
|
| The table name in your database that stores API keys
|
*/
$config['rest_keys_table'] = 'user_key';

/*
|--------------------------------------------------------------------------
| REST Enable Keys
|--------------------------------------------------------------------------
|
| When set to TRUE, the REST API will look for a column name called 'key'.
| If no key is provided, the request will result in an error. To override the
| column name see 'rest_key_column'
|
| Default table schema:
|   CREATE TABLE `keys` (
|	   `id` INT(11) NOT NULL AUTO_INCREMENT,
|	   `user_id` INT(11) NOT NULL,
|	   `key` VARCHAR(40) NOT NULL,
|	   `level` INT(2) NOT NULL,
|	   `ignore_limits` TINYINT(1) NOT NULL DEFAULT '0',
|	   `is_private_key` TINYINT(1)  NOT NULL DEFAULT '0',
|	   `ip_addresses` TEXT NULL DEFAULT NULL,
|	   `date_created` INT(11) NOT NULL,
|	   PRIMARY KEY (`id`)
|   ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
|
*/
$config['rest_enable_keys'] = true;

/*
|--------------------------------------------------------------------------
| REST Table Key Column Name
|--------------------------------------------------------------------------
|
| If not using the default table schema in 'rest_enable_keys', specify the
| column name to match e.g. my_key
|
*/
$config['rest_key_column'] = 'key';

/*
|--------------------------------------------------------------------------
| REST API Limits method
|--------------------------------------------------------------------------
|
| Specify the method used to limit the API calls
|
| Available methods are :
| $config['rest_limits_method'] = 'API_KEY'; // Put a limit per api key
| $config['rest_limits_method'] = 'METHOD_NAME'; // Put a limit on method calls
| $config['rest_limits_method'] = 'ROUTED_URL';  // Put a limit on the routed URL
|
*/
$config['rest_limits_method'] = 'ROUTED_URL';

/*
|--------------------------------------------------------------------------
| REST Key Length
|--------------------------------------------------------------------------
|
| Length of the created keys. Check your default database schema on the
| maximum length allowed
|
| Note: The maximum length is 40
|
*/
$config['rest_key_length'] = 40;

/*
|--------------------------------------------------------------------------
| REST API Key Variable
|--------------------------------------------------------------------------
|
| Custom header to specify the API key

| Note: Custom headers with the X- prefix are deprecated as of
| 2012/06/12. See RFC 6648 specification for more details
|
*/
$config['rest_key_name'] = 'X-API-KEY';

/*
|--------------------------------------------------------------------------
| REST Enable Logging
|--------------------------------------------------------------------------
|
| When set to TRUE, the REST API will log actions based on the column names 'key', 'date',
| 'time' and 'ip_address'. This is a general rule that can be overridden in the
| $this->method array for each controller
|
| Default table schema:
|   CREATE TABLE `logs` (
|	   `id` INT(11) NOT NULL AUTO_INCREMENT,
|	   `uri` VARCHAR(255) NOT NULL,
|	   `method` VARCHAR(6) NOT NULL,
|	   `params` TEXT DEFAULT NULL,
|	   `api_key` VARCHAR(40) NOT NULL,
|	   `key_id` INT(10) UNSIGNED DEFAULT NULL,
|	   `ip_address` VARCHAR(45) NOT NULL,
|	   `time` INT(11) NOT NULL,
|	   `rtime` FLOAT DEFAULT NULL,
|	   `authorized` VARCHAR(1) NOT NULL,
|	   `response_code` smallint(3) DEFAULT '0',
|	   PRIMARY KEY (`id`)
|   ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
|
*/
$config['rest_enable_logging'] = true;

/*
|--------------------------------------------------------------------------
| REST API Logs Table Name
|--------------------------------------------------------------------------
|
| If not using the default table schema in 'rest_enable_logging', specify the
| table name to match e.g. my_logs
|
*/
$config['rest_logs_table'] = 'api_log';

/*
|--------------------------------------------------------------------------
| REST Method Access Control
|--------------------------------------------------------------------------
| When set to TRUE, the REST API will check the access table to see if
| the API key can access that controller. 'rest_enable_keys' must be enabled
| to use this
|
| Default table schema:
|   CREATE TABLE `access` (
|	   `id` INT(11) unsigned NOT NULL AUTO_INCREMENT,
|	   `key` VARCHAR(40) NOT NULL DEFAULT '',
|	   `all_access` TINYINT(1) NOT NULL DEFAULT '0',
|	   `controller` VARCHAR(50) NOT NULL DEFAULT '',
|	   `date_created` DATETIME DEFAULT NULL,
|	   `date_modified` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
|	   PRIMARY KEY (`id`)
|	) ENGINE=InnoDB DEFAULT CHARSET=utf8;
|
*/
$config['rest_enable_access'] = false;

/*
|--------------------------------------------------------------------------
| REST API Access Table Name
|--------------------------------------------------------------------------
|
| If not using the default table schema in 'rest_enable_access', specify the
| table name to match e.g. my_access
|
*/
$config['rest_access_table'] = 'access';

/*
|--------------------------------------------------------------------------
| REST API Param Log Methods
|--------------------------------------------------------------------------
|
| Define which request parameters to log in the database.
| Options:
| - []       : Log all request parameters.
| - ['none'] : Disable parameter logging.
| - ['get', 'post'] : Log only specific request methods.
| - ['head', 'get', 'post'] : 'head' adds the request headers, as [] does. Headers are
|   redacted like parameters.
|
*/

$config['rest_logs_params_mode'] = mgr_env_array('REST_LOGS_PARAMS_MODE', ['get', 'post']);
/*
|--------------------------------------------------------------------------
| REST API Protected Parameters Log
|--------------------------------------------------------------------------
|
| Define which request parameters should be protected and not logged.
| Add parameter names (case insensitive) to this list to replace their values with '***'.
| A name matches at any depth of a nested payload, and the whole value is replaced.
| Example: ['password', 'token', 'secret']
|
| This list is for names every endpoint shares. A name only some endpoints take goes in
| that controller's $this->methods['*']['log_protect'] or $this->methods['<method>_<verb>']['log_protect']
| (a string or a list), set before parent::__construct().
|
| Protection only adds: the API key header (rest_key_name), authorization and cookie are
| always redacted, and no controller can remove a name listed here.
|
*/

$config['rest_logs_params_protected'] = mgr_env_array('REST_LOGS_PARAMS_PROTECTED', ['password']);
/*
|--------------------------------------------------------------------------
| REST API Param Log Format
|--------------------------------------------------------------------------
|
| When set to TRUE, the REST API log parameters will be stored in the database as JSON
| Set to FALSE to log as serialized PHP
|
*/
$config['rest_logs_json_params'] = mgr_env_bool('REST_LOGS_JSON_PARAMS', true);

/*
|--------------------------------------------------------------------------
| REST Enable Limits
|--------------------------------------------------------------------------
|
| When set to TRUE, the REST API will count the number of uses of each method
| by an API key each hour. This is a general rule that can be overridden in the
| $this->method array in each controller
|
| Default table schema:
|   CREATE TABLE `limits` (
|	   `id` INT(11) NOT NULL AUTO_INCREMENT,
|	   `uri` VARCHAR(255) NOT NULL,
|	   `count` INT(10) NOT NULL,
|	   `hour_started` INT(11) NOT NULL,
|	   `api_key` VARCHAR(40) NOT NULL,
|	   PRIMARY KEY (`id`)
|   ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
|
| To specify the limits within the controller's __construct() method, add per-method
| limits with:
|
|	   $this->method['METHOD_NAME']['limit'] = [NUM_REQUESTS_PER_HOUR];
|
*/
$config['rest_enable_limits'] = false;

/*
|--------------------------------------------------------------------------
| REST API Limits Table Name
|--------------------------------------------------------------------------
|
| If not using the default table schema in 'rest_enable_limits', specify the
| table name to match e.g. my_limits
|
*/
$config['rest_limits_table'] = 'limits';

/*
|--------------------------------------------------------------------------
| REST Ignore HTTP Accept
|--------------------------------------------------------------------------
|
| Set to TRUE to ignore the HTTP Accept and speed up each request a little.
| Only do this if you are using the $this->rest_format or /format/xml in URLs
|
*/
$config['rest_ignore_http_accept'] = false;

/*
|--------------------------------------------------------------------------
| REST AJAX Only
|--------------------------------------------------------------------------
|
| Set to TRUE to allow AJAX requests only. Set to FALSE to accept HTTP requests
|
| Note: If set to TRUE and the request is not AJAX, a 505 response with the
| error message 'Only AJAX requests are accepted.' will be returned.
|
| Hint: This is good for production environments
|
*/
$config['rest_ajax_only'] = false;

/*
|--------------------------------------------------------------------------
| REST Language File
|--------------------------------------------------------------------------
|
| Language of the REST controller's own messages. Unset follows the request
| language (config 'language')
|
*/
$config['rest_language'] = mgr_env_strict('REST_LANGUAGE');
/*
|--------------------------------------------------------------------------
| CORS Check
|--------------------------------------------------------------------------
|
| Set to TRUE to enable Cross-Origin Resource Sharing (CORS). Useful if you
| are hosting your API on a different domain from the application that
| will access it through a browser
|
*/
$config['check_cors'] = mgr_env_bool('REST_CHECK_CORS', true);
/*
|--------------------------------------------------------------------------
| CORS Allowable Headers
|--------------------------------------------------------------------------
|
| If using CORS checks, set the allowable headers here
|
*/
// Defaults mirrored in MGR_Exceptions::_add_cors(); keep in sync.
$config['allowed_cors_headers'] = mgr_env_array('REST_ALLOWED_CORS_HEADERS', [
	'X-Requested-With',
	'Content-Type',
	'Accept',
	'X-API-Key',
	'X-Language',
]);

/*
|--------------------------------------------------------------------------
| CORS Allowable Methods
|--------------------------------------------------------------------------
|
| If using CORS checks, you can set the methods you want to be allowed
|
*/
// Defaults mirrored in MGR_Exceptions::_add_cors(); keep in sync.
$config['allowed_cors_methods'] = mgr_env_array('REST_ALLOWED_CORS_METHODS', [
	'GET',
	'POST',
	'OPTIONS',
	'PUT',
	'PATCH',
	'DELETE',
]);

/*
|--------------------------------------------------------------------------
| CORS Allow Any Domain
|--------------------------------------------------------------------------
|
| Set to TRUE to enable Cross-Origin Resource Sharing (CORS) from any
| source domain
|
*/
$config['allow_any_cors_domain'] = mgr_env_bool('REST_ALLOW_ANY_CORS_DOMAIN', false);

/*
|--------------------------------------------------------------------------
| CORS Allowable Domains
|--------------------------------------------------------------------------
|
| Used if $config['check_cors'] is set to TRUE and $config['allow_any_cors_domain']
| is set to FALSE. Set all the allowable domains within the array
|
| e.g. $config['allowed_origins'] = ['http://www.example.com', 'https://spa.example.com']
|
*/
$config['allowed_cors_origins'] = mgr_env_array('REST_ALLOWED_CORS', []); // 'https://example.com,https://example.net'

/*
|--------------------------------------------------------------------------
| CORS Preflight Cache Duration
|--------------------------------------------------------------------------
|
| How long (in seconds) browsers may cache successful preflight (OPTIONS)
| responses. Set to 0 to disable caching.
|
*/
$config['cors_max_age'] = mgr_env_int('REST_CORS_MAX_AGE', 86400);
