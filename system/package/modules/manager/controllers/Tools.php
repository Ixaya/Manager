<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once MGRPATH . 'core/MGR/Controller/Dispatch_guard.php';

/**
 * @property MGR_Module_lib $module_lib
 */
class Tools extends CI_Controller
{
	// Production CLI has display_errors off, so CI's own handler prints nothing; the
	// guard sends an uncaught exception to stderr with exit 1.
	use MGR_Controller_Dispatch_guard;

	/** @var MGR_Loader */
	public $load;

	public function __construct()
	{
		parent::__construct();

		// can only be called from the command line
		if (!is_cli()) {
			show_error('Direct access is not allowed. This is a command line tool, use the terminal', 403);
		}
	}

	public function message($to = 'World')
	{
		echo "Hello {$to}!" . PHP_EOL;
	}

	public function help()
	{
		$commands = [
			// [invocation, description] — <arg> required, [arg] optional (positional: skipping one skips the rest)
			['migrate [version=latest] [module_key=all] [confirm_downgrade]', 'Run pending migrations. module_key=all (default) runs every target forward; a specific module_key with version=latest (default) runs only that target, forward to its own latest — never down(). An exact version below that target\'s current one runs down() instead — refused unless confirm_downgrade=1.'],
			['migrate_database [connection] [module_key=all] [version=latest] [confirm_downgrade]', 'Run migrations on one database connection only. See migrate for module_key/version/confirm_downgrade.'],
			['plan', 'Per-module migration status: current/latest/pending per database, plus skipped when a project lists migrations to skip.'],
			['version_list [module_key=all] [database=default]', 'List recorded migration versions (or one module\'s migration files).'],
			['version_set <version> [module_key=app] [database]', 'Force the recorded migration version without running migrations.'],
			['migration_file <name> <module> [database] [force_modification]', 'Print a `cat > ... <<\'MGR_EOF\'` command that writes an auto-versioned migration file (_v{n} if the name already exists in that module) — paste it into a host shell. force_modification=1 starts a table with pre-tool history at _v2 instead of a fresh create.'],
			['migration_path <name> <module> [database] [force_modification]', 'Print the auto-versioned name + destination path for a migration, as JSON. See migration_file for force_modification.'],
			['model_file <name> <module> [table]', 'Print a `cat > ... <<\'MGR_EOF\'` command that writes a new MY_Model skeleton in the given module, optionally overriding $table_name — paste it into a host shell.'],
			['generate_enc_key [cipher|bytes]', 'Generate a random hex key: sized for the configured cipher (default), for a cipher name, or an explicit byte count.'],
			['claim_admin', 'One-shot: rotate the seeded admin\'s factory password and print the new one.'],
			['env_check [key]', 'Per-key env source report (values never printed). No key = framework must-haves.'],
			['log_check', 'Log destination report: path, ownership and whether appends actually succeed.'],
			['log_prune [streams=all] [dry_run=0]', 'Retention for the app\'s own logs: gzip aged app/ files, delete aged gz archives, copytruncate oversized cli/ job logs, delete aged api_log rows. streams: all (default) | app | cli | api. dry_run=1 prints the plan and changes nothing.'],
			['cli_exec <module> <library> <function> [identifier]', 'Run a library call in-process (async_exec_lib dispatch target).'],
			['modules [action=list] [module=all] [--lint]', 'Module registry: list every module with its version, contract and state, or verify the manifests against the contract (--lint adds the class-name isolation lint). Exits non-zero when a manifest fails.'],
			['message [name]', 'Smoke-test echo.'],
			['help', 'This list.'],
		];

		echo 'Available commands (php index.php manager/tools/<command>) — <arg> required, [arg] optional' . PHP_EOL . PHP_EOL;
		foreach ($commands as [$invocation, $description]) {
			echo sprintf("  %-62s %s" . PHP_EOL, $invocation, $description);
		}
		echo PHP_EOL;
	}

	/**
	 * Lists the module registry, or verifies every manifest.
	 *
	 * Exits non-zero when a manifest fails, so `modules verify` works as a CI
	 * gate: an invalid module breaks the build, not the deployment.
	 *
	 * @param string $action 'list' (modules and their state) or 'verify' (manifests and rules)
	 * @param string $module 'all' (the default) or one module name
	 * @param string $option '--lint' adds the class-name isolation lint to verify
	 */
	public function modules(string $action = 'list', string $module = 'all', string $option = ''): void
	{
		$this->load->library('module_lib');

		if ($action === 'list') {
			$this->_modules_list($module);

			return;
		}

		if ($action === 'verify') {
			$this->_modules_verify($module, $option === '--lint');

			return;
		}

		throw new InvalidArgumentException("Tools::modules: unknown action '{$action}', expected list or verify.");
	}

	protected function _modules_list(string $module): void
	{
		$modules = $this->_modules_scope($module);

		echo sprintf(
			'Module registry: %s (%d module(s) in the module locations)' . PHP_EOL . PHP_EOL,
			$this->module_lib->is_active() ? 'ON' : 'OFF — nothing is enforced',
			count($modules)
		);

		foreach ($modules as $name => $entry) {
			echo sprintf(
				'  %-16s %-8s contract %-3s %-10s %s' . PHP_EOL,
				$name,
				$entry['version'] ?? '-',
				$entry['contract'] ?? '-',
				$entry['status'],
				$entry['path']
			);
		}
	}

	protected function _modules_verify(string $module, bool $lint): void
	{
		$this->_modules_scope($module);

		$report = $this->module_lib->verify(lint: $lint, module: $module === 'all' ? null : $module);

		foreach ($report['errors'] as $error) {
			echo '[FAIL] ' . $error . PHP_EOL;
		}
		foreach ($report['warnings'] as $warning) {
			echo '[warn] ' . $warning . PHP_EOL;
		}

		echo sprintf(
			PHP_EOL . '%d error(s), %d warning(s) over %d module(s)%s' . PHP_EOL,
			count($report['errors']),
			count($report['warnings']),
			count($this->module_lib->all()),
			$lint ? ', lint included' : ''
		);

		if ($report['errors'] !== []) {
			exit(1);
		}
	}

	/**
	 * The modules to report on, failing when a named module does not exist.
	 *
	 * @return array<string,array{name:string,version:?string,contract:?int,path:string,status:string}>
	 */
	protected function _modules_scope(string $module): array
	{
		$modules = $this->module_lib->all();

		if ($module === 'all') {
			return $modules;
		}

		if (!isset($modules[$module])) {
			throw new InvalidArgumentException("Tools::modules: unknown module '{$module}'; see `manager/tools modules list`.");
		}

		return [$module => $modules[$module]];
	}

	/**
	 * Prints a random hex key sized for a cipher, or for an explicit byte count.
	 *
	 * @param string $cipher_or_bytes Empty = the configured cipher's bytes | a cipher name | a byte count (1-1024)
	 */
	public function generate_enc_key(string $cipher_or_bytes = '')
	{
		try {
			$bytes = $this->_enc_key_bytes($cipher_or_bytes);
		} catch (InvalidArgumentException $exception) {
			// an uncaught exception prints nothing on a CLI with display_errors off
			fwrite(STDERR, $exception->getMessage() . PHP_EOL);
			exit(1);
		}

		die(bin2hex(random_bytes($bytes)));
	}

	protected function _enc_key_bytes(string $cipher_or_bytes): int
	{
		if ($cipher_or_bytes !== '' && ctype_digit($cipher_or_bytes)) {
			$bytes = (int) $cipher_or_bytes;
			if ($bytes < 1 || $bytes > 1024) {
				throw new InvalidArgumentException("Tools::generate_enc_key: byte count must be 1-1024, got '{$cipher_or_bytes}'.");
			}

			return $bytes;
		}

		$settings = $this->config->read('encryption', fail_gracefully: false);
		$cipher = $cipher_or_bytes !== '' ? strtolower($cipher_or_bytes) : $settings['cipher'];

		return $settings['cipher_key_bytes'][$cipher]
			?? throw new InvalidArgumentException("Tools::generate_enc_key: unknown cipher '{$cipher}', expected a byte count or one of " . implode(', ', array_keys($settings['cipher_key_bytes'])) . '.');
	}

	public function plan()
	{
		$this->load->library('migration_module_lib');
		$this->migration_module_lib->force_db_debug();

		$migration_databases = $this->config->item('migration_db') ?? ['default'];

		$errors = [];
		foreach ($migration_databases as $database) {
			$errors = [...$errors, ...$this->migration_module_lib->skip_list_errors($database)];
		}
		foreach (array_unique($errors) as $error) {
			echo $error . PHP_EOL;
		}

		foreach ($migration_databases as $database) {
			foreach ($this->migration_module_lib->plan($database) as $t) {
				$pending = count($t['pending']);
				$skipped = count($t['skipped']);
				echo sprintf(
					"%-24s current:%s latest:%s pending:%d%s" . PHP_EOL,
					$t['label'],
					$t['current'] ?: '-',
					$t['latest'] ?: '-',
					$pending,
					$skipped > 0 ? " skipped:{$skipped}" : ''
				);

				if ($pending > 0 && $t['current'] === 0) {
					$key_cli = $t['key'] !== null ? str_replace('/', ':', $t['key']) : 'app';
					$hint = "version_set {$t['latest']} {$key_cli} {$database}";
					echo sprintf("       hint: if already applied -> tools %s" . PHP_EOL, $hint);
					echo sprintf('       hint: to never run a file here -> list its name under "%s" in Migration_module_lib::$_skipped_migrations' . PHP_EOL, $t['label']);
				}
			}
		}
	}

	/**
	 * @param string $module_key CLI form (':' for '/'); 'all' (the default) lists
	 *   every discovered target's version_list command. 'app' scopes the
	 *   application's own migrations table.
	 */
	public function version_list(string $module_key = 'all', string $database = 'default')
	{
		$this->load->library('migration_module_lib');
		$this->migration_module_lib->force_db_debug();

		if ($module_key === 'all') {
			$databases = $this->config->item('migration_db') ?? ['default'];
			foreach ($databases as $db) {
				foreach ($this->migration_module_lib->version_list($db) as $line) {
					echo $line . PHP_EOL;
				}
			}
			return;
		}

		$key = $module_key === 'app' ? null : str_replace(':', '/', $module_key);
		foreach ($this->migration_module_lib->version_list_files($database, $key) as $line) {
			echo $line . PHP_EOL;
		}
	}

	/**
	 * @param string $module_key CLI form (':' for '/'); 'app' (the default)
	 *   scopes the application's own migrations table.
	 */
	public function version_set(?string $version = null, string $module_key = 'app', string $database = 'default')
	{
		if ($version === null) {
			echo "[FAIL] version required" . PHP_EOL;
			return;
		}

		$key = $module_key === 'app' ? null : str_replace(':', '/', $module_key);

		$this->load->library('migration_module_lib');
		$this->migration_module_lib->force_db_debug();
		echo $this->migration_module_lib->version_set($database, $key, $version) . PHP_EOL;
	}

	/**
	 * @param string $version Exact target version, or 'latest' (the default) for
	 *   "$module_key's own latest" — never runs down() on that path.
	 * @param string $module_key CLI form (':' for '/'); 'all' (the default) runs
	 *   every discovered target forward. 'app' scopes the application's own
	 *   migrations table.
	 * @param string $confirm_downgrade Truthy to allow $version below the target's
	 *   current version — that runs down() migrations, which can drop columns or
	 *   narrow types on data that already exists. Refused without this otherwise.
	 *   Irrelevant when $version is 'latest'.
	 */
	public function migrate(string $version = 'latest', string $module_key = 'all', string $confirm_downgrade = '0')
	{
		$migration_databases = $this->config->item('migration_db') ?? ['default'];
		foreach ($migration_databases as $database) {
			$this->migrate_database($database, $module_key, $version, $confirm_downgrade);
		}
	}

	/**
	 * @param string $module_key CLI form (':' for '/'); 'all' (the default) runs
	 *   every discovered target forward. 'app' scopes the application's own
	 *   migrations table.
	 * @param string $version Exact target version, or 'latest' (the default) for
	 *   "$module_key's own latest" — never runs down() on that path.
	 * @param string $confirm_downgrade Truthy to allow $version below the target's
	 *   current version — that runs down() migrations, which can drop columns or
	 *   narrow types on data that already exists. Refused without this otherwise.
	 *   Irrelevant when $version is 'latest'.
	 */
	public function migrate_database(string $connection_name = 'default', string $module_key = 'all', string $version = 'latest', string $confirm_downgrade = '0')
	{
		$this->load->library('migration_module_lib');
		$this->migration_module_lib->force_db_debug();

		// 1. No filter — every target, forward to latest.
		if ($module_key === 'all') {
			$this->_print_migration_lines($this->migration_module_lib->run($connection_name));
			return;
		}

		// 2. One target: 'latest' becomes null, which migrate_target()
		// resolves to that target's own latest — it can never downgrade.
		$key            = $module_key === 'app' ? null : str_replace(':', '/', $module_key);
		$target_version = $version === 'latest' ? null : $version;

		$this->_print_migration_lines([
			$this->migration_module_lib->migrate_target($connection_name, $key, $target_version, (bool) $confirm_downgrade),
		]);
	}

	/**
	 * Prints result lines, `[FAIL]` ones to stderr; exits 1 after all are printed if any failed.
	 *
	 * @param array<int, string> $lines
	 */
	protected function _print_migration_lines(array $lines): void
	{
		$failed = false;

		foreach ($lines as $line) {
			if (!str_starts_with($line, '[FAIL]')) {
				echo $line . PHP_EOL;
				continue;
			}

			$failed = true;
			// fopen(), not STDERR: that constant is undefined under php-cgi
			fwrite(fopen('php://stderr', 'w'), $line . PHP_EOL);
		}

		if ($failed) {
			exit(1);
		}
	}

	/**
	 * Prints a `cat > ... <<'MGR_EOF'` command that writes the migration
	 * file when pasted into a host shell — nothing is written by this call
	 * itself. Auto-versions the name with `_v{n}` when it already exists
	 * in the module — see migration_path().
	 *
	 * @param string $force_modification Truthy to force the modification
	 *   branch (`_v2`) for a table whose history predates the
	 *   `{Module}_{name}` naming convention, instead of a duplicate
	 *   create-table migration for a table that already exists.
	 */
	public function migration_file(string $name, string $module, string $database = 'default', string $force_modification = '0')
	{
		[
			'name'            => $versioned_name,
			'table_name'      => $table_name,
			'path'            => $relative_path,
			'is_modification' => $is_modification,
			'legacy_cutover'  => $legacy_cutover,
		] = $this->_migration_path($name, $module, $database, (bool) $force_modification);

		$date      = new DateTime();
		$timestamp = $date->format('YmdHis');
		$path      = "application/{$relative_path}/{$timestamp}_{$versioned_name}.php";

		$migration_template = $is_modification
			? $this->_migration_modification_template($versioned_name, $table_name, $legacy_cutover)
			: $this->_migration_creation_template($versioned_name, $table_name);

		echo $this->_write_file_command($path, $migration_template) . PHP_EOL;
	}

	/**
	 * Prints the auto-versioned migration name and destination path as
	 * JSON, for wiring into a migration authored by hand instead of going
	 * through migration_file()'s template. See migration_file() for
	 * $force_modification.
	 */
	public function migration_path(string $name, string $module, string $database = 'default', string $force_modification = '0')
	{
		echo json_encode($this->_migration_path($name, $module, $database, (bool) $force_modification)) . PHP_EOL;
	}

	/**
	 * Module-qualified migration name (`{Module}_{name}`, `_v{n}` appended
	 * if that name already exists anywhere under the module's own
	 * migrations, across every database connection it has), plus the
	 * destination directory and the unqualified table name.
	 *
	 * @param bool $force_modification Skip the existence check and always
	 *   return the modification branch — for a table whose migrations
	 *   predate the `{Module}_{name}` convention, where the on-disk glob
	 *   can never match the qualified name even though the table already
	 *   exists.
	 * @return array{name: string, table_name: string, path: string, is_modification: bool, legacy_cutover: bool}
	 */
	protected function _migration_path(string $name, string $module, string $database = 'default', bool $force_modification = false): array
	{
		$table_name         = strtolower($name);
		$qualified_base     = ucfirst(strtolower("{$module}_{$name}"));
		$qualified_base_key = strtolower($qualified_base);
		$existing           = $this->_module_migration_names($module);
		$path               = "modules/$module/migrations/$database";
		$has_history        = in_array($qualified_base_key, $existing, true)
			|| preg_grep('/^' . preg_quote($qualified_base_key, '/') . '_v\d+$/', $existing) !== [];

		if (!$force_modification && !$has_history) {
			return [
				'name'            => $qualified_base,
				'table_name'      => $table_name,
				'path'            => $path,
				'is_modification' => false,
				'legacy_cutover'  => false,
			];
		}

		for ($version = 2; in_array("{$qualified_base_key}_v{$version}", $existing, true); $version++) {
		}

		return [
			'name'            => "{$qualified_base}_v{$version}",
			'table_name'      => $table_name,
			'path'            => $path,
			'is_modification' => true,
			'legacy_cutover'  => $force_modification,
		];
	}

	/**
	 * Every migration name segment already used under a module's
	 * migrations directory, across every database connection it has,
	 * lowercased.
	 *
	 * @return string[]
	 */
	protected function _module_migration_names(string $module): array
	{
		$names = [];

		foreach (glob(APPPATH . "modules/$module/migrations/*", GLOB_ONLYDIR) ?: [] as $connection_dir) {
			foreach (glob("$connection_dir/*_*.php") ?: [] as $file) {
				if (preg_match('/^\d+_(.+)$/', basename($file, '.php'), $matches) === 1) {
					$names[] = strtolower($matches[1]);
				}
			}
		}

		return $names;
	}

	/**
	 * Template for a migration's first version — a generic table with an
	 * id primary key and the standard timestamp pair, safe to run unedited.
	 */
	protected function _migration_creation_template(string $name, string $table_name): string
	{
		return "<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_$name extends MGR_Migration_builder {
	protected \$table_name = '$table_name';
	public function up() {
		\$this->dbforge->add_field([
			...\$this->field_id('id'),
			...\$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
			...\$this->field(name: 'last_update', type: MgrFieldType::Timestamp, nullable: true),
		]);

		\$this->dbforge->add_key('id', true);
		\$this->dbforge->create_table(\$this->table_name);

		\$this->modify_field_timestamp(table: \$this->table_name, column: 'last_update');
		\$this->modify_field_timestamp(table: \$this->table_name, column: 'create_date', on_update: false);
	}

	public function down() {
		\$this->dbforge->drop_table(\$this->table_name);
	}

}";
	}

	/**
	 * Template for a later version against an existing table — deliberately
	 * empty rather than a sample: a fabricated add_column()/drop_column()
	 * pair left un-edited would succeed silently against a real table.
	 *
	 * @param bool $legacy_cutover Table whose migrations predate the
	 *   `{Module}_{name}` naming convention — adds a pointer comment since
	 *   `_v{n}` restarts at `_v2` here with no `_v1`/bare version in this
	 *   module, which could otherwise misread as the table's first
	 *   migration.
	 */
	protected function _migration_modification_template(string $name, string $table_name, bool $legacy_cutover = false): string
	{
		$legacy_comment = $legacy_cutover
			? "\n// Continues pre-existing migration history for this table; earlier migrations predate the {Module}_{name} naming convention.\n"
			: '';

		return "<?php

defined('BASEPATH') or exit('No direct script access allowed');
{$legacy_comment}
class Migration_$name extends MGR_Migration_builder {
	protected \$table_name = '$table_name';
	public function up() {
	}

	public function down() {
	}

}";
	}

	/**
	 * Prints a ready-to-run `cat > ... <<'MGR_EOF'` shell command that
	 * writes the model file — see migration_file()'s docblock for why this
	 * prints instead of writing directly.
	 */
	public function model_file(string $name, string $module, ?string $table = null)
	{
		$path = "application/modules/$module/models/$name.php";

		$table_property = $table !== null
			? "\n\tprotected \$table_name = '{$table}';\n"
			: '';

		$model_template = "<?php

defined('BASEPATH') or exit('No direct script access allowed');

class $name extends MY_Model {
$table_property
	public function __construct() {
		parent::__construct();
	}
}
";

		echo $this->_write_file_command($path, $model_template) . PHP_EOL;
	}

	/**
	 * A `mkdir -p`-then-`cat > $path <<'MGR_EOF' ... MGR_EOF` command:
	 * pasted into a host shell (not run in-container), it creates $path's
	 * directory if needed and writes $content to $path verbatim — the
	 * quoted delimiter disables the shell's own `$`/backtick expansion,
	 * which would otherwise mangle the PHP inside.
	 */
	protected function _write_file_command(string $path, string $content): string
	{
		$dir = dirname($path);

		return "mkdir -p $dir && cat > $path <<'MGR_EOF'\n{$content}\nMGR_EOF";
	}

	public function cli_exec(string $module, string $library, string $function, string $identifier = '')
	{
		if (!is_cli()) {
			show_error('CLI only', 403);
		}

		$this->load->library('async_exec_lib');

		$this->async_exec_lib->run_library_call($module, $library, $function, $identifier);
	}

	/**
	 * One-shot bootstrap: rotate the seeded admin's factory password to a
	 * generated one, printed once. Refuses once the row no longer carries
	 * the exact factory hash. Takes no password argument on purpose —
	 * argv would leak it into shell history and process lists.
	 */
	public function claim_admin()
	{
		//Admin seed, copied verbatim from the Ion_Auth migration (which stays plain on purpose).
		$SEED_ADMIN_IDENTITY = 'admin@admin.com';
		$SEED_ADMIN_PASSWORD_HASH = '$2y$11$cXuqWNc/NGzL3.cpCGkAvOMn/Thyu6yWEgW1CTIHLADiPw7uwuBlK';

		$this->load->database();

		if (!$this->db->conn_id) {
			throw new RuntimeException('Tools::claim_admin: unable to connect to the database.');
		}

		$user = $this->db
			->select('id, password')
			->where('username', $SEED_ADMIN_IDENTITY)
			->get('user')
			->row();

		if ($user === null) {
			echo 'No seeded admin user (' . $SEED_ADMIN_IDENTITY . ') found — nothing to claim.' . PHP_EOL;
			return;
		}

		if (!hash_equals($SEED_ADMIN_PASSWORD_HASH, (string) $user->password)) {
			echo 'Admin account already claimed — use the normal password-reset flow.' . PHP_EOL;
			return;
		}

		$password = bin2hex(random_bytes(16));

		$this->load->library('ion_auth');

		if (!$this->ion_auth->reset_password($SEED_ADMIN_IDENTITY, $password)) {
			echo 'Password update failed: ' . strip_tags((string) $this->ion_auth->errors()) . PHP_EOL;
			return;
		}

		log_message('info', 'claim_admin: seeded admin account claimed, factory password rotated via CLI');

		echo 'Seeded admin claimed.' . PHP_EOL;
		echo 'Identity: ' . $SEED_ADMIN_IDENTITY . PHP_EOL;
		echo 'Password: ' . $password . PHP_EOL;
		echo '(shown once — store it now, it is not recoverable)' . PHP_EOL;
	}

	/**
	 * Per-key env resolution report: which layer answered (process env,
	 * $_ENV, .env.priv, .env) with set-state and length. Values are never
	 * printed — every key is treated as secret.
	 *
	 * With a key argument, checks that single key; with none, checks the
	 * keys the framework cannot run without.
	 */
	public function env_check(?string $key = null)
	{
		$keys = $key !== null ? [$key] : [
			'APP_ENV',
			'DB_HOST',
			'DB_PORT',
			'DB_NAME',
			'DB_USER',
			'DB_PASS',
			'CF_ENCRYPTION_KEY',
			'CF_SESS_SAVE_PATH',
			'LIB_REDIS_HOST',
			'LIB_REDIS_PASSWORD',
		];

		$missing = 0;
		$ci_env = $_SERVER['CI_ENV'] ?? null;
		foreach ($keys as $check_key) {
			$row = Env_lib::resolve_source($check_key, $ci_env);

			echo sprintf(
				"%-36s source=%-12s set=%-3s len=%d" . PHP_EOL,
				$check_key,
				$row['source'],
				$row['set'] ? 'yes' : 'NO',
				$row['length']
			);

			if (!$row['set']) {
				$missing++;
			}
		}

		if ($key === null && $missing > 0) {
			echo PHP_EOL . "[WARN] {$missing} framework key(s) missing — the app will misbehave without them." . PHP_EOL;
		}
	}

	/**
	 * Reports whether log writes can actually land: destination, ownership and
	 * append permission for the file the logger will use today.
	 *
	 * There is no runtime symptom to notice otherwise — CI opens the log with
	 * a silenced fopen() and log_message() discards the result, so a
	 * destination the web-server user cannot append to loses every entry with
	 * no error anywhere.
	 */
	public function log_check()
	{
		$log_path = (string) config_item('log_path');
		if ($log_path === '') {
			$log_path = APPPATH . 'logs/';
		}

		$log_path  = rtrim($log_path, '/\\') . DIRECTORY_SEPARATOR;
		$extension = (string) config_item('log_file_extension');
		$log_file  = $log_path . 'log-' . date('Y-m-d') . '.' . ($extension === '' ? 'php' : $extension);

		echo 'running as       ' . $this->describe_user() . PHP_EOL;
		echo 'directory        ' . $log_path . PHP_EOL;
		echo 'threshold        ' . var_export(config_item('log_threshold'), true) . PHP_EOL;

		$problems = [];

		if (!is_dir($log_path)) {
			echo 'directory state  MISSING' . PHP_EOL;
			$problems[] = 'the log directory does not exist';
		} else {
			echo 'directory state  ' . $this->describe_path($log_path) . PHP_EOL;
			if (!is_writable($log_path)) {
				$problems[] = 'the log directory is not writable by this user';
			}
		}

		echo 'today\'s file     ' . $log_file . PHP_EOL;

		if (!file_exists($log_file)) {
			// Deliberately not created here: a file this command makes belongs to
			// whoever ran it, which is the very mismatch it exists to detect.
			echo 'file state       not created yet' . PHP_EOL;
		} else {
			echo 'file state       ' . $this->describe_path($log_file) . PHP_EOL;

			$handle = @fopen($log_file, 'ab');
			if ($handle === false) {
				echo 'append test      FAILED' . PHP_EOL;
				$problems[] = 'the current log file cannot be appended to — every entry is being dropped';
			} else {
				fclose($handle);
				echo 'append test      ok' . PHP_EOL;
			}
		}

		echo PHP_EOL;

		// Root passes every permission test and creates root-owned files the
		// web-server user then cannot append to — the failure this command exists
		// to catch is the one a root run is blind to.
		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			echo '[WARN] running as root: appends succeed regardless of ownership, so this'
				. ' says nothing about the web-server user. Re-run as that user.' . PHP_EOL;
		}

		if ($problems === []) {
			echo '[ ok ] log writes land for this user.' . PHP_EOL;

			return;
		}

		foreach ($problems as $problem) {
			echo '[WARN] ' . $problem . '.' . PHP_EOL;
		}
		echo 'Logging fails silently, so nothing else will report this.' . PHP_EOL;
	}

	/**
	 * Retention for the app's own logs: gzips/deletes aged `app/` files, copytruncates
	 * oversized `cli/` job logs and deletes aged `api_log` rows. Never touches `cron/`
	 * or logrotate output.
	 *
	 * @param string $streams 'all' | 'app' | 'cli' | 'api' — 'app' leaves cli/ to logrotate.
	 * @param string $dry_run Truthy to print the plan without changing anything.
	 */
	public function log_prune(string $streams = 'all', string $dry_run = '0')
	{
		if (!in_array($streams, ['all', 'app', 'cli', 'api'], true)) {
			throw new InvalidArgumentException("Tools::log_prune: unknown streams '{$streams}' — expected all, app, cli, or api.");
		}

		$dry = (bool) $dry_run;

		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			echo '[WARN] running as root: an archive or truncated file this creates would be'
				. ' owned by root, not the app identity — re-run as that user.' . PHP_EOL;
		}

		$this->load->library('log_prune_lib');

		if ($streams === 'all' || $streams === 'app') {
			$this->_log_prune_app($dry);
		}

		if ($streams === 'all' || $streams === 'cli') {
			$this->_log_prune_cli($dry);
		}

		if ($streams === 'all' || $streams === 'api') {
			$this->_log_prune_api($dry);
		}
	}

	protected function _log_prune_app(bool $dry_run): void
	{
		$log_path = (string) config_item('log_path');
		if ($log_path === '') {
			$log_path = APPPATH . 'logs/';
		}
		$log_path = rtrim($log_path, '/\\') . DIRECTORY_SEPARATOR;

		$extension = (string) config_item('log_file_extension');
		$extension = $extension === '' ? 'php' : $extension;

		$result = $this->log_prune_lib->prune_app(log_dir: $log_path, extension: $extension, dry_run: $dry_run);

		echo sprintf(
			'app/    compressed=%-4d (%-8s) deleted=%-4d (%-8s)%s' . PHP_EOL,
			count($result['compressed']),
			$this->_format_bytes($result['compressed_bytes']),
			count($result['deleted']),
			$this->_format_bytes($result['deleted_bytes']),
			$dry_run ? '  [dry-run]' : ''
		);
	}

	protected function _log_prune_cli(bool $dry_run): void
	{
		$result = $this->log_prune_lib->prune_cli(log_dir: mgr_log_path('cli'), dry_run: $dry_run);

		echo sprintf(
			'cli/    truncated=%-4d (%-8s) archives deleted=%-4d (%-8s)%s' . PHP_EOL,
			count($result['truncated']),
			$this->_format_bytes($result['truncated_bytes']),
			count($result['deleted']),
			$this->_format_bytes($result['deleted_bytes']),
			$dry_run ? '  [dry-run]' : ''
		);
	}

	protected function _log_prune_api(bool $dry_run): void
	{
		if ($this->log_prune_lib->api_delete_after_days <= 0) {
			echo 'api/    off (MGR_LOG_PRUNE_API_DELETE_AFTER_DAYS=0)' . PHP_EOL;

			return;
		}

		$rest = $this->config->read('rest', fail_gracefully: false) ?? [];
		$db   = $this->load->database_cache((string) ($rest['rest_database_group'] ?? ''));

		$result = $this->log_prune_lib->prune_api(
			db: $db,
			table: (string) ($rest['rest_logs_table'] ?? 'api_log'),
			dry_run: $dry_run
		);

		echo sprintf('api/    deleted=%-8d rows%s' . PHP_EOL, $result['deleted'], $dry_run ? '  [dry-run]' : '');
	}

	protected function _format_bytes(int $bytes): string
	{
		if ($bytes < 1024) {
			return $bytes . 'B';
		}
		if ($bytes < 1024 * 1024) {
			return round($bytes / 1024, 1) . 'KB';
		}

		return round($bytes / 1024 / 1024, 1) . 'MB';
	}

	/**
	 * Owner, group and mode of a path, for comparing against the web-server user.
	 */
	protected function describe_path(string $path): string
	{
		$owner = function_exists('posix_getpwuid') ? posix_getpwuid((int) fileowner($path)) : null;
		$group = function_exists('posix_getgrgid') ? posix_getgrgid((int) filegroup($path)) : null;

		return sprintf(
			'owner=%s group=%s mode=%s writable=%s',
			$owner['name'] ?? (string) fileowner($path),
			$group['name'] ?? (string) filegroup($path),
			substr(sprintf('%o', fileperms($path)), -4),
			is_writable($path) ? 'yes' : 'NO'
		);
	}

	/**
	 * The effective user of this process.
	 */
	protected function describe_user(): string
	{
		// get_current_user() is the script file's owner, not this process.
		if (!function_exists('posix_geteuid')) {
			return 'unknown (no posix extension)';
		}

		$uid = posix_geteuid();
		$user = posix_getpwuid($uid);

		return ($user['name'] ?? 'no passwd entry') . ' (uid ' . $uid . ')';
	}
}
