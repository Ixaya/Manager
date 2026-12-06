<?php

defined('BASEPATH') or exit('No direct script access allowed');

// ---------------------------------------------------------------------------
// MgrFieldType — all valid cross-engine column types.
// Backed enum (string) so IDEs autocomplete MgrFieldType::VarChar etc.
// and invalid types are impossible to construct.
// ---------------------------------------------------------------------------

enum MgrFieldType: string
{
	// ── Integers ─────────────────────────────────────────────────────────────
	/**
	 * 1-byte int. MySQL: TINYINT. PostgreSQL: SMALLINT (no native TINYINT).
	 * SQL Server: TINYINT is unsigned-only (0-255) — a negative value throws a range error on
	 * write, so avoid negative values if the column needs to stay portable to SQL Server.
	 */
	case TinyInt	 = 'TINYINT';
	/** 2-byte int. */
	case SmallInt	= 'SMALLINT';
	/** 4-byte int — most common. */
	case Int		  = 'INT';
	/**
	 * 8-byte int. With `unsigned: true`, PostgreSQL widens to NUMERIC(20,0) and SQL Server to
	 * DECIMAL(20,0), which hold the full unsigned range (a widened column still accepts negatives).
	 */
	case BigInt	  = 'BIGINT';

	// ── Decimals ─────────────────────────────────────────────────────────────
	/**
	 * Exact decimal. Use $precision + $scale params on field().
	 * No wider type exists on Postgres or SQL Server — `unsigned: true` has no effect on
	 * either engine (stays a signed-range DECIMAL).
	 */
	case Decimal	 = 'DECIMAL';
	/**
	 * 4-byte float. MySQL/MariaDB: FLOAT. PostgreSQL: REAL. SQL Server: FLOAT(24).
	 * `unsigned: true` only applies on MySQL/MariaDB; elsewhere the signed type already holds the range.
	 * SQLite has no 4-byte type — stores at its usual 8-byte REAL affinity regardless.
	 */
	case Float		= 'FLOAT';
	/** 8-byte float. MySQL: DOUBLE. PostgreSQL: DOUBLE PRECISION. */
	case Double	  = 'DOUBLE';

	// ── Strings ──────────────────────────────────────────────────────────────
	/** Fixed-length string. Requires $constraint. */
	case Char		 = 'CHAR';
	/** Variable-length string. Requires $constraint. Max 65,535 bytes MySQL; 1GB PgSQL. */
	case VarChar	 = 'VARCHAR';
	/** Unlimited text. */
	case Text		 = 'TEXT';
	/** MySQL: MEDIUMTEXT (~16MB). PostgreSQL/others: TEXT. */
	case MediumText = 'MEDIUMTEXT';
	/** MySQL: LONGTEXT (~4GB). PostgreSQL/others: TEXT. */
	case LongText	= 'LONGTEXT';

	// ── Binary ───────────────────────────────────────────────────────────────
	/**
	 * Binary blob.
	 * MySQL: BLOB. PostgreSQL: BYTEA. SQLite: BLOB. SQL Server: VARBINARY(MAX).
	 */
	case Blob		 = 'BLOB';
	/** MySQL: MEDIUMBLOB. PostgreSQL: BYTEA. Others: largest binary equivalent. */
	case MediumBlob = 'MEDIUMBLOB';
	/** MySQL: LONGBLOB. PostgreSQL: BYTEA. Others: largest binary equivalent. */
	case LongBlob	= 'LONGBLOB';

	// ── Boolean ───────────────────────────────────────────────────────────────
	/**
	 * Boolean.
	 * MySQL/MariaDB: TINYINT(1). PostgreSQL: BOOLEAN. SQLite: INTEGER. SQL Server: BIT.
	 */
	case Bool		 = 'BOOL';

	// ── Date / Time ───────────────────────────────────────────────────────────
	/** Date only (YYYY-MM-DD). */
	case Date		 = 'DATE';
	/** Time only (HH:MM:SS). */
	case Time		 = 'TIME';
	/** Date + time, no timezone. MySQL: DATETIME. PostgreSQL: TIMESTAMP. */
	case DateTime	= 'DATETIME';
	/** Timestamp. MySQL: TIMESTAMP. PostgreSQL: TIMESTAMPTZ. SQL Server: DATETIMEOFFSET. */
	case Timestamp  = 'TIMESTAMP';
	/** Year only. MySQL: YEAR. PostgreSQL/SQL Server: SMALLINT. SQLite: INTEGER. */
	case Year		 = 'YEAR';

	// ── JSON ──────────────────────────────────────────────────────────────────
	/**
	 * JSON document.
	 * MySQL 8+/MariaDB: JSON. PostgreSQL: JSONB (binary, indexed). Others: text fallback.
	 */
	case Json		 = 'JSON';

	// ── UUID ──────────────────────────────────────────────────────────────────
	/**
	 * UUID/GUID.
	 * MySQL/MariaDB: CHAR(36). PostgreSQL: UUID (native). SQL Server: UNIQUEIDENTIFIER. SQLite: TEXT.
	 * PostgreSQL lowercases on read (MySQL/MariaDB round-trips case); SQL Server sorts by
	 * mixed-endian byte order, not lexicographically. Neither has a schema-level fix — normalize
	 * at the caller if cross-engine-identical comparison or ordering is required.
	 */
	case Uuid		 = 'UUID';

	// ── Enum ──────────────────────────────────────────────────────────────────
	/**
	 * Enumerated values.
	 * MySQL/MariaDB: native ENUM('a','b',...). PostgreSQL/SQLite: VARCHAR(max_len). SQL Server: NVARCHAR(max_len).
	 * Requires $enum_values param on field().
	 */
	case Enum		 = 'ENUM';

	// ── Helpers ───────────────────────────────────────────────────────────────

	/** Types that support UNSIGNED (integers + decimals only). */
	public function supportsUnsigned(): bool
	{
		return match ($this) {
			self::TinyInt, self::SmallInt, self::Int, self::BigInt,
			self::Decimal, self::Float, self::Double => true,
			default => false,
		};
	}

	/** Types that support AUTO_INCREMENT. */
	public function supportsAutoIncrement(): bool
	{
		return match ($this) {
			self::TinyInt, self::SmallInt, self::Int, self::BigInt => true,
			default => false,
		};
	}

	/** Types that can be declared case-insensitive. */
	public function supportsCaseInsensitive(): bool
	{
		return match ($this) {
			self::Char, self::VarChar, self::Text, self::MediumText, self::LongText => true,
			default => false,
		};
	}
}

// ---------------------------------------------------------------------------
// MgrFieldDefault — sentinel values for the field() default parameter.
// NotSet means "no DEFAULT clause" — '' and null are both valid column defaults.
// ---------------------------------------------------------------------------

enum MgrFieldDefault
{
	case NotSet;
}


// ---------------------------------------------------------------------------
// MgrFieldBuilder — internal. Resolves a CI dbforge-compatible field array.
// Not used directly — instantiated by Mgr_Migration::field().
// ---------------------------------------------------------------------------

final class MgrFieldBuilder
{
	/**
	 * @param string		$name
	 * @param MgrFieldType  $type
	 * @param MgrDriver		$driver			 Injected from MGR_Migration_builder — computed once per migration
	 * @param int|null	 	$constraint
	 * @param bool			$unsigned		  Passed to dbforge; PostgreSQL and SQL Server widen integers instead of UNSIGNED
	 * @param bool			$nullable		  true=NULL, false=NOT NULL (the default)
	 * @param bool			$unique
	 * @param bool			$auto_increment
	 * @param mixed		  	$default			Scalar or null (DEFAULT NULL). Omit for no default.
	 * @param string|null  	$new_name		  For modify_column renames
	 * @param int|null	  	$precision		 DECIMAL total digits
	 * @param int			$scale			  DECIMAL digits after decimal point
	 * @param mixed[]	  	$enum_values	  Required for MgrFieldType::Enum
	 * @param string|null  	$collation		 Engine collation clause already resolved by the caller; folded into the column type
	 */
	public function __construct(
		protected readonly string		$name,
		protected readonly MgrFieldType $type,
		protected readonly MgrDriver	$driver,
		protected readonly ?int			$constraint		= null,
		protected readonly bool			$unsigned		= false,
		protected readonly bool			$nullable		= false,
		protected readonly bool			$unique			= false,
		protected readonly bool			$auto_increment = false,
		protected readonly mixed		$default		= MgrFieldDefault::NotSet,
		protected readonly ?string		$new_name		= null,
		protected readonly ?int			$precision		= null,
		protected readonly int			$scale			= 0,
		protected readonly array		$enum_values	= [],
		protected readonly ?string		$collation		= null,
	) {
		$this->_validate();
	}

	// ── Validation ───────────────────────────────────────────────────────────

	protected function _validate(): void
	{
		if (trim($this->name) === '') {
			throw new InvalidArgumentException("MgrFieldBuilder: field name cannot be empty.");
		}
		if ($this->unsigned && !$this->type->supportsUnsigned()) {
			throw new InvalidArgumentException(
				"MgrFieldBuilder: unsigned is not valid for type {$this->type->value}."
			);
		}
		if ($this->auto_increment && !$this->type->supportsAutoIncrement()) {
			throw new InvalidArgumentException(
				"MgrFieldBuilder: auto_increment is only valid on integer types, got {$this->type->value}."
			);
		}

		$valid_default = $this->default === MgrFieldDefault::NotSet
			|| $this->default === null
			|| is_scalar($this->default);

		if (!$valid_default) {
			throw new InvalidArgumentException("MgrFieldBuilder: default must be scalar or null.");
		}

		switch ($this->type) {

			case MgrFieldType::Enum:
				if (empty($this->enum_values)) {
					throw new InvalidArgumentException(
						"MgrFieldBuilder: MgrFieldType::Enum requires the enum_values parameter."
					);
				}
				foreach ($this->enum_values as $v) {
					if (!is_string($v)) {
						throw new InvalidArgumentException(
							"MgrFieldBuilder: all enum_values must be strings."
						);
					}
				}
				break;

			case MgrFieldType::Decimal:
				if ($this->precision === null && $this->constraint === null) {
					throw new InvalidArgumentException(
						"MgrFieldBuilder: MgrFieldType::Decimal requires the precision parameter."
					);
				}
				break;

			case MgrFieldType::Bool:
				if (
					$this->default !== MgrFieldDefault::NotSet
					&& $this->default !== null
					&& filter_var($this->default, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null
				) {
					throw new InvalidArgumentException(
						"MgrFieldBuilder: Bool default must be a boolean-like value (true/false/1/0), got '{$this->default}'."
					);
				}
				break;
		}
	}

	// ── Build ────────────────────────────────────────────────────────────────

	/** Produce the CI dbforge-compatible field array. */
	public function build(): array
	{
		['type' => $type, 'constraint' => $constraint, 'default' => $default, 'unsigned' => $unsigned] = $this->_resolveColumn();

		$field = ['type' => $type];

		if ($constraint !== '') {
			$field['constraint'] = $constraint;
		}
		if ($unsigned) {
			$field['unsigned'] = $unsigned;
		}
		// always emitted: an absent key resolves differently per operation and engine
		$field['null'] = $this->nullable;
		if ($this->unique) {
			$field['unique'] = true;
		}
		if ($default !== MgrFieldDefault::NotSet) {
			$field['default'] = $default;
		}
		if ($this->auto_increment) {
			$field['auto_increment'] = true;
		}
		if ($this->new_name !== null) {
			$field['name'] = $this->new_name;
		}

		return [$this->name => $field];
	}

	// ── Type resolution & cross-engine translation ───────────────────────────

	/**
	 *  Type			 │ MySQL/MariaDB		 │ PostgreSQL			  │ SQL Server			 │ SQLite
	 * ───────────────┼─────────────────────┼──────────────────────┼─────────────────────┼──────────
	 *  Bool			 │ TINYINT(1)			 │ BOOLEAN				  │ BIT					  │ INTEGER
	 *  TinyInt		 │ TINYINT				 │ SMALLINT				 │ TINYINT				 │ INTEGER
	 *  Blob*			│ BLOB/MED/LONG		 │ BYTEA					 │ VARBINARY(MAX)		│ BLOB
	 *  Json			 │ JSON					 │ JSONB					 │ NVARCHAR(MAX)		 │ TEXT
	 *  Date			 │ DATE					 │ DATE					  │ DATE					  │ TEXT
	 *  Time			 │ TIME					 │ TIME					  │ TIME					  │ TEXT
	 *  DateTime		│ DATETIME				│ TIMESTAMP				│ DATETIME2			  │ TEXT
	 *  Timestamp		│ TIMESTAMP		│ TIMESTAMPTZ		│ DATETIMEOFFSET	│ TEXT
	 *  Float			 │ FLOAT					 │ REAL					  │ FLOAT(24)			  │ FLOAT
	 *  Double		  │ DOUBLE				  │ DOUBLE PRECISION	  │ FLOAT					│ DOUBLE
	 *  Text			 │ TEXT					 │ TEXT					  │ NVARCHAR(MAX)		 │ TEXT
	 *  MediumText	 │ MEDIUMTEXT			 │ TEXT					  │ NVARCHAR(MAX)		 │ TEXT
	 *  LongText		│ LONGTEXT				│ TEXT					  │ NVARCHAR(MAX)		 │ TEXT
	 *  Year			 │ YEAR					 │ SMALLINT				 │ SMALLINT				│ INTEGER
	 *  Uuid			 │ CHAR(36)				│ UUID					  │ UNIQUEIDENTIFIER	 │ TEXT
	 *  Enum			 │ ENUM('a','b',…)	  │ VARCHAR(max_len)	  │ NVARCHAR(max_len)	│ TEXT
	 *  UNSIGNED		│ supported			  │ widens SmallInt/Int/BigInt, others as signed │ widens SmallInt/Int/BigInt, others as signed │ ignored
	 */

	/**
	 * Cross-engine column translation: type, constraint, and default.
	 *
	 * Defaults pass through untouched (including MgrFieldDefault::NotSet)
	 * unless the type needs per-driver translation — Bool defaults become
	 * real PHP bools so each CI driver escapes them natively:
	 * MySQL/SQLite → 1/0, PostgreSQL → TRUE/FALSE, SQL Server BIT → 1/0.
	 *
	 * With a collation, `type` carries the length and `COLLATE`.
	 *
	 * @return array{type: string, constraint: string, default: mixed, unsigned: bool}
	 */
	protected function _resolveColumn(): array
	{
		$type	  = $this->type;
		$unsigned = $this->unsigned;

		$type_value = $type->value;
		$constraint	= $this->constraint !== null ? (string) $this->constraint : '';
		$default  = $this->default;

		switch ($type) {

			case MgrFieldType::Bool:
				if ($default !== MgrFieldDefault::NotSet && $default !== null) {
					$default = filter_var($default, FILTER_VALIDATE_BOOLEAN);
				}
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['BOOLEAN', ''],
					MgrDriver::SQLServer			 => ['BIT',	  ''],
					MgrDriver::SQLite				 => ['INTEGER', ''],
					MgrDriver::MySQL,
					MgrDriver::MariaDB				  => ['TINYINT', '1'],
				};
				break;

			case MgrFieldType::TinyInt:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['SMALLINT', ''],
					MgrDriver::SQLite					 => ['INTEGER',  ''],
					default								  => ['TINYINT',  $constraint],
				};
				// This SMALLINT is not a SmallInt: sent with unsigned, the Forge would widen it to INTEGER.
				if ($this->driver === MgrDriver::Postgres) {
					$unsigned = false;
				}
				break;

			case MgrFieldType::Blob:
			case MgrFieldType::MediumBlob:
			case MgrFieldType::LongBlob:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['BYTEA',			 ''],
					MgrDriver::SQLServer				 => ['VARBINARY(MAX)', ''],
					MgrDriver::SQLite					 => ['BLOB',			  ''],
					MgrDriver::MySQL,
					MgrDriver::MariaDB					  => [$type_value, ''],
				};
				break;

			case MgrFieldType::Json:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['JSONB',			''],
					MgrDriver::SQLServer				 => ['NVARCHAR(MAX)', ''],
					MgrDriver::SQLite					 => ['TEXT',			 ''],
					MgrDriver::MySQL,
					MgrDriver::MariaDB					  => ['JSON',			 ''],
				};
				break;

			case MgrFieldType::Date:
			case MgrFieldType::Time:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::SQLite					 => ['TEXT',			 ''],
					default								  => [$type_value, ''],
				};
				break;

			case MgrFieldType::DateTime:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['TIMESTAMP', ''],
					MgrDriver::SQLServer				 => ['DATETIME2', ''],
					MgrDriver::SQLite					 => ['TEXT',		''],
					MgrDriver::MySQL,
					MgrDriver::MariaDB					  => ['DATETIME',  ''],
				};
				break;

			case MgrFieldType::Float:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['REAL',	 ''],
					MgrDriver::SQLServer				 => ['FLOAT',	 '24'],
					default								  => ['FLOAT',	 ''],
				};
				break;

			case MgrFieldType::Double:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['DOUBLE PRECISION', ''],
					MgrDriver::SQLServer				 => ['FLOAT',				''],
					default								  => ['DOUBLE',			  ''],
				};
				break;

			case MgrFieldType::Text:
			case MgrFieldType::MediumText:
			case MgrFieldType::LongText:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['TEXT',			 ''],
					MgrDriver::SQLServer				 => ['NVARCHAR(MAX)', ''],
					MgrDriver::SQLite					 => ['TEXT',			 ''],
					MgrDriver::MySQL,
					MgrDriver::MariaDB					  => [$type_value, ''],
				};
				break;

			case MgrFieldType::Year:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres, MgrDriver::SQLServer => ['SMALLINT', ''],
					MgrDriver::SQLite								 => ['INTEGER',  ''],
					MgrDriver::MySQL,
					MgrDriver::MariaDB							 => ['YEAR',	  ''],
				};
				break;

			case MgrFieldType::Uuid:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['UUID',				  ''],
					MgrDriver::SQLServer				 => ['UNIQUEIDENTIFIER',  ''],
					MgrDriver::SQLite					 => ['TEXT',				  ''],
					MgrDriver::MySQL,
					MgrDriver::MariaDB					  => ['CHAR',			 '36'],
				};
				break;

			case MgrFieldType::Decimal:
				$constraint = $this->precision !== null
					? "{$this->precision},{$this->scale}"
					: $constraint;
				break;

			case MgrFieldType::Timestamp:
				[$type_value, $constraint] = match ($this->driver) {
					MgrDriver::Postgres				  => ['TIMESTAMPTZ', ''],
					MgrDriver::SQLServer				 => ['DATETIMEOFFSET', ''],
					MgrDriver::SQLite					 => ['TEXT',		 ''],
					MgrDriver::MySQL,
					MgrDriver::MariaDB					  => [$type_value, ''],
				};
				break;

			case MgrFieldType::Enum:
				if ($this->driver->isMysqlFamily()) {
					$quoted = array_map(
						static fn (string $v): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $v) . "'",
						$this->enum_values
					);
					$type_value = 'ENUM(' . implode(',', $quoted) . ')';
					$constraint = '';
				} else {
					$max	 = max(array_map('strlen', $this->enum_values));
					$type_value = ($this->driver === MgrDriver::SQLServer) ? 'NVARCHAR' : 'VARCHAR';
					$constraint = (string) max($max, 1);
				}
				break;
		}

		// The forge appends the length right after the type, so COLLATE must travel inside the type string.
		if ($this->collation !== null) {
			$type_value .= ($constraint !== '' ? "({$constraint})" : '') . " COLLATE {$this->collation}";
			$constraint = '';
		}

		return [
			'type'		=> $type_value,
			'constraint' => $constraint,
			'default'	=> $default,
			'unsigned'	=> $unsigned,
		];
	}
}


// ---------------------------------------------------------------------------
// MGR_Migration_builder — base class. Extend this instead of CI_Migration.
// ---------------------------------------------------------------------------

class MGR_Migration_builder
{
	/** Detected once per migration instance — all field() calls reuse this. */
	protected MgrDriver $db_driver;

	/** Allowed FK referential actions — kept to the vocabulary every engine understands. */
	protected const FK_ACTIONS = ['RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT', 'NO ACTION'];

	/** Fixed name of the PostgreSQL case-insensitive collation; columns bind to it by OID, so it never changes. */
	protected const PG_CI_COLLATION = 'manager_case_insensitive';

	public function __construct()
	{
		$CI = &get_instance();
		$this->db_driver = MgrDriver::fromCI($CI->db->dbdriver ?? '', subdriver: $CI->db->subdriver ?? null);
	}

	// ── Field factory ────────────────────────────────────────────────────────

	/**
	 * Build a CI dbforge-compatible field array using named parameters.
	 *
	 * Examples:
	 *
	 *	// Basic string column
	 *	$this->field(name: 'email', type: MgrFieldType::VarChar, constraint: 191, nullable: false, unique: true)
	 *
	 *	// Unsigned integer with default
	 *	$this->field(name: 'score', type: MgrFieldType::Int, unsigned: true, default: 0)
	 *
	 *	// Exact decimal
	 *	$this->field(name: 'price', type: MgrFieldType::Decimal, precision: 10, scale: 2, nullable: false)
	 *
	 *	// Enum (MySQL: native ENUM, others: VARCHAR)
	 *	$this->field(name: 'status', type: MgrFieldType::Enum, enum_values: ['active', 'inactive'], default: 'active')
	 *
	 *	// JSON (PostgreSQL gets JSONB automatically)
	 *	$this->field(name: 'meta', type: MgrFieldType::Json, nullable: true)
	 *
	 *	// Case-insensitive text column (collation comes from the connection's dbcollatci / dblocaleci)
	 *	$this->field(name: 'username', type: MgrFieldType::VarChar, constraint: 191, case_insensitive: true)
	 *
	 *	// Rename column (use in modify_column)
	 *	$this->field(name: 'old_col', type: MgrFieldType::VarChar, constraint: 100, new_name: 'new_col')
	 *
	 * @param  string		 $name
	 * @param  MgrFieldType $type
	 * @param  int|null	  $constraint			 For CHAR, VARCHAR, etc.
	 * @param  bool			$unsigned		  Integers only. PostgreSQL and SQL Server widen the type instead of UNSIGNED.
	 * @param  bool		  $nullable		  true=NULL | false=NOT NULL (the default)
	 * @param  bool			$unique
	 * @param  bool			$auto_increment
	 * @param  mixed		  $default			Scalar or null (DEFAULT NULL). Omit for no default.
	 * @param  string|null  $new_name		  For modify_column renames only.
	 * @param  int|null	  $precision		 DECIMAL: total significant digits.
	 * @param  int			 $scale			  DECIMAL: digits after decimal point. Default 0.
	 * @param  string[]	  $enum_values	  Required when type is MgrFieldType::Enum.
	 * @param  bool			$case_insensitive	Char/VarChar/Text/MediumText/LongText only: the connection's CI
	 *         collation (dbcollatci / dblocaleci), SQLite NOCASE (ASCII only); throws on SQL Server.
	 * @return array
	 * @throws InvalidArgumentException if case_insensitive is set on a type that cannot carry a collation
	 * @throws RuntimeException if case_insensitive is set on SQL Server, or the engine's CI setting is empty
	 */
	protected function field(
		string		 $name,
		MgrFieldType $type,
		?int			$constraint			= null,
		bool			$unsigned		 = false,
		bool			$nullable		 = false,
		bool			$unique			= false,
		bool			$auto_increment = false,
		mixed		  $default		  = MgrFieldDefault::NotSet,
		?string		$new_name		 = null,
		?int			$precision		= null,
		int			 $scale			 = 0,
		array		  $enum_values	 = [],
		bool			$case_insensitive = false,
	): array {
		return (new MgrFieldBuilder(
			name: $name,
			type: $type,
			driver: $this->db_driver,
			constraint: $constraint,
			unsigned: $unsigned,
			nullable: $nullable,
			unique: $unique,
			auto_increment: $auto_increment,
			default: $default,
			new_name: $new_name,
			precision: $precision,
			scale: $scale,
			enum_values: $enum_values,
			collation: $case_insensitive ? $this->_resolve_ci_collation($name, $type) : null,
		))->build();
	}

	/**
	 * Checks that $type can carry a collation, then resolves the engine's clause.
	 *
	 * @throws InvalidArgumentException if $type cannot carry a collation
	 * @throws RuntimeException on SQL Server
	 */
	protected function _resolve_ci_collation(string $name, MgrFieldType $type): string
	{
		if (!$type->supportsCaseInsensitive()) {
			throw new InvalidArgumentException(
				"MGR_Migration_builder::field(): case_insensitive is not valid for type {$type->value} (field '{$name}')."
			);
		}

		return $this->_ci_collation_clause($name);
	}

	/**
	 * Collation clause the current engine uses for a case-insensitive column.
	 *
	 * @throws RuntimeException on SQL Server, or when the engine's CI setting is empty
	 */
	protected function _ci_collation_clause(string $name): string
	{
		return match ($this->db_driver) {
			MgrDriver::Postgres  => $this->_ensure_pg_ci_collation(
				locale: $this->_require_ci_setting($name, 'dblocaleci')
			),
			MgrDriver::SQLite    => 'NOCASE',
			MgrDriver::SQLServer => throw new RuntimeException(
				"MGR_Migration_builder: case_insensitive is not supported on SQL Server (column '{$name}')."
			),
			MgrDriver::MySQL,
			MgrDriver::MariaDB   => $this->_require_ci_setting($name, 'dbcollatci'),
		};
	}

	/**
	 * Reads a CI database setting from the current connection's config.
	 *
	 * @throws RuntimeException if the setting is empty
	 */
	protected function _require_ci_setting(string $field_name, string $key): string
	{
		$value = trim((string) ($this->db->{$key} ?? ''));
		if ($value === '') {
			throw new RuntimeException(
				"MGR_Migration_builder: case_insensitive column '{$field_name}' needs the '{$key}' setting on the "
					. "connection to database '{$this->db->database}'; set it in that connection's config group in database.php."
			);
		}

		return $value;
	}

	/**
	 * Creates the PostgreSQL case-insensitive collation from `$locale` if absent, checks that
	 * the stored definition matches, and returns the quoted collation name.
	 *
	 * @throws RuntimeException if the locale is invalid or the existing collation differs
	 */
	protected function _ensure_pg_ci_collation(string $locale): string
	{
		$collation		= self::PG_CI_COLLATION;
		$collation_ident = $this->db->escape_identifiers($collation);

		// A failed CREATE outside a transaction leaves the SET in place, hence the finally.
		$this->db->query('SET icu_validation_level = error');
		try {
			$created = $this->db->query(
				"CREATE COLLATION IF NOT EXISTS {$collation_ident} "
					. '(provider = icu, locale = ' . $this->db->escape($locale) . ', deterministic = false)'
			);
			// Read before the RESET: inside an aborted transaction the RESET fails too and replaces it.
			$create_error = $created === false ? ($this->db->error()['message'] ?? 'unknown error') : '';
		} finally {
			$this->db->query('RESET icu_validation_level');
		}

		if ($created === false) {
			throw new RuntimeException(
				"MGR_Migration_builder::_ensure_pg_ci_collation(): could not create collation {$collation} "
					. "from locale '{$locale}': {$create_error}"
			);
		}

		// IF NOT EXISTS keeps an older collation of the same name, so compare its stored definition.
		$existing = $this->db->query(
			'SELECT collprovider, colllocale, collisdeterministic::int AS is_deterministic FROM pg_collation '
				. 'WHERE collname = ? AND collnamespace = current_schema()::regnamespace',
			[$collation]
		)->row();

		if (
			$existing === null
			|| $existing->collprovider !== 'i'
			|| $existing->colllocale !== $locale
			|| (int) $existing->is_deterministic !== 0
		) {
			$found = $existing === null
				? 'none found'
				: "provider '{$existing->collprovider}', locale '{$existing->colllocale}', deterministic {$existing->is_deterministic}";
			throw new RuntimeException(
				"MGR_Migration_builder::_ensure_pg_ci_collation(): collation {$collation} exists with a different "
					. "definition than locale '{$locale}' ({$found})."
			);
		}

		return $collation_ident;
	}

	// ── Shorthands ───────────────────────────────────────────────────────────

	/**
	 * Standard integer primary key with auto-increment.
	 * CI/dbforge translates AUTO_INCREMENT → IDENTITY/AUTO_INCREMENT per driver.
	 *
	 * @param string $name Default 'id'
	 */
	protected function field_id(string $name = 'id'): array
	{
		return $this->field(
			name: $name,
			type: MgrFieldType::Int,
			unsigned: true,
			nullable: false,
			auto_increment: true,
		);
	}

	/**
	 * Standard create_date + last_update timestamp columns.
	 *
	 * Frozen — every call site is an already-applied migration, so changing these
	 * specs would silently change what it produces on a fresh install. Declare both
	 * fields explicitly in new migrations instead of calling this.
	 *
	 * @return array[]  Two field arrays — spread into add_field() calls or loop them.
	 */
	protected function field_timestamps(): array
	{
		return [
			...$this->field(
				name: 'create_date',
				type: MgrFieldType::Timestamp,
				nullable: false
			),
			...$this->field(
				name: 'last_update',
				type: MgrFieldType::Timestamp,
				nullable: true
			),
		];
	}

	/**
	 * Declaratively sets a timestamp column's default and on-update trigger/modifier —
	 * each flag independently reflects the column's end state, not a delta from
	 * whatever an earlier call left behind.
	 *
	 * @param  string $table	 Table name
	 * @param  string $column	 Column name. Default: 'last_update'
	 * @param  bool $on_update	 Auto-set the column to the current timestamp on every UPDATE
	 * @param  bool $default	 Default the column to the current timestamp on INSERT
	 * @return void
	 * @throws RuntimeException if $default is true on SQLite — it has no ALTER COLUMN;
	 *   setting a default on an existing column needs the recreate-table procedure,
	 *   which this builder does not implement.
	 */
	protected function modify_field_timestamp(string $table, string $column = 'last_update', bool $on_update = true, bool $default = true): void
	{
		$table_ident  = $this->db->escape_identifiers($table);
		$column_ident = $this->db->escape_identifiers($column);

		match ($this->db_driver) {
			MgrDriver::Postgres => (function () use ($table_ident, $column_ident, $table, $column, $on_update, $default) {
				$this->_ddl($default
					? "ALTER TABLE {$table_ident} ALTER COLUMN {$column_ident} SET DEFAULT CURRENT_TIMESTAMP;"
					: "ALTER TABLE {$table_ident} ALTER COLUMN {$column_ident} DROP DEFAULT;");

				// One statement per query(): a PDO connection in extended mode rejects multi-command SQL.
				$this->db->query("DROP TRIGGER IF EXISTS trg_{$table}_{$column} ON {$table_ident};");

				if (!$on_update) {
					$this->db->query("DROP FUNCTION IF EXISTS set_{$table}_{$column}();");
					return;
				}

				$this->_ddl("CREATE OR REPLACE FUNCTION set_{$table}_{$column}()
                RETURNS TRIGGER AS $$
                BEGIN
                     NEW.{$column} := NOW();
                     RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;");

				$this->_ddl("CREATE TRIGGER trg_{$table}_{$column}
                BEFORE UPDATE ON {$table_ident}
                FOR EACH ROW
                EXECUTE FUNCTION set_{$table}_{$column}();");
			})(),

			MgrDriver::MySQL,
			MgrDriver::MariaDB => (function () use ($table, $column, $on_update, $default) {
				$clause = ($default ? ' DEFAULT CURRENT_TIMESTAMP' : '') . ($on_update ? ' ON UPDATE CURRENT_TIMESTAMP' : '');
				$this->_ddl("ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` TIMESTAMP{$clause}");
			})(),

			MgrDriver::SQLServer => (function () use ($table_ident, $column_ident, $table, $column, $default) {
				$constraint_ident = $this->db->escape_identifiers("df_{$table}_{$column}");

				$this->db->query("IF EXISTS (SELECT 1 FROM sys.default_constraints WHERE name = 'df_{$table}_{$column}')
                ALTER TABLE {$table_ident} DROP CONSTRAINT {$constraint_ident};");

				if ($default) {
					$this->_ddl("ALTER TABLE {$table_ident} ADD CONSTRAINT {$constraint_ident} DEFAULT (SYSDATETIMEOFFSET()) FOR {$column_ident};");
				}
			})(),

			// SQLite has no ALTER COLUMN. The on-update trigger stays unimplemented;
			MgrDriver::SQLite => (function () use ($default) {
				if ($default) {
					throw new RuntimeException(
						'MGR_Migration_builder::modify_field_timestamp(): SQLite has no ALTER COLUMN — '
							. 'setting a default on an existing column needs the recreate-table procedure, '
							. 'which this builder does not implement.'
					);
				}
			})(),
		};
	}

	/**
	 * Changes one column's type, the same as `$this->dbforge->modify_column()`, with the
	 * `USING` cast PostgreSQL needs across type families (the forge's `cast` attribute).
	 * Every other attribute on the column (null, default, rename) is applied by the same call.
	 * A `case_insensitive` field keeps its collation.
	 *
	 * @param  array<string, array<string, mixed>> $field  One `field()` call's return value, passed directly (no spread)
	 * @return void
	 * @throws InvalidArgumentException if $field isn't exactly one column
	 */
	protected function modify_column_cast(string $table, array $field): void
	{
		if (count($field) !== 1) {
			throw new InvalidArgumentException(
				'MGR_Migration_builder::modify_column_cast(): expects exactly one column — call this once per '
					. 'casted column and $this->dbforge->modify_column() separately for the ones that do not need one.'
			);
		}

		$field[array_key_first($field)]['cast'] = true;

		if ($this->dbforge->modify_column($table, $field) === false) {
			$this->_ddl_failed((string)$this->db->last_query());
		}
	}

	/**
	 * Adds an index to an existing table.
	 *
	 * @param  string $table   Table name
	 * @param  array|string $columns  Column(s) to index
	 * @param  bool $unique   Whether the index is unique
	 * @param  array<string,mixed> $prefix_lengths  Column => key-prefix length (MySQL/MariaDB's InnoDB
	 *         key-size limit). PostgreSQL: `left()` expression index. SQLite: ignored. SQL Server: throws.
	 * @param  string|null $name  Exact index name to use, bypassing the derived name — needed to
	 *         line up with an index created outside this method (hand-run DDL)
	 * @return bool  true if the index was created, false if a matching one already existed (no-op)
	 * @throws InvalidArgumentException if a $prefix_lengths key isn't in $columns, or a value isn't a positive int
	 * @throws RuntimeException if $prefix_lengths is non-empty on SQL Server, or a unique index is
	 *         asked for where a plain one already holds the name
	 */
	protected function add_index(
		string $table,
		array|string $columns,
		bool $unique = false,
		array $prefix_lengths = [],
		?string $name = null,
	): bool {
		$columns     = (array)$columns;
		$index_name  = $name ?? $this->_index_name(table: $table, columns: $columns, unique: $unique);
		$unique_sql  = $unique ? 'UNIQUE ' : '';

		foreach ($prefix_lengths as $column => $length) {
			if (!in_array($column, $columns, true)) {
				throw new InvalidArgumentException(
					"MGR_Migration_builder::add_index(): prefix_lengths key '{$column}' is not one of the indexed columns."
				);
			}
			if (!is_int($length) || $length < 1) {
				throw new InvalidArgumentException(
					"MGR_Migration_builder::add_index(): prefix_lengths['{$column}'] must be a positive int, got "
						. var_export($length, true) . '.'
				);
			}
		}

		if (!empty($prefix_lengths) && $this->db_driver === MgrDriver::SQLServer) {
			throw new RuntimeException(
				"MGR_Migration_builder::add_index(): SQL Server cannot index by key prefix — "
					. "index '{$index_name}' on '{$table}'."
			);
		}

		$existing_unique = $this->dbforge->index_uniqueness(table: $table, name: $index_name);

		if ($unique && $existing_unique === false) {
			throw new RuntimeException(
				"MGR_Migration_builder::add_index(): '{$index_name}' on '{$table}' is a plain index; "
					. 'drop it with drop_index() before adding a unique one.'
			);
		}

		if ($existing_unique !== null) {
			return false;
		}

		// Where plain and unique names differ, a unique over the same columns already serves a plain request.
		if (!$unique && $name === null) {
			$unique_name = $this->_index_name(table: $table, columns: $columns, unique: true);

			if ($unique_name !== $index_name && $this->dbforge->index_uniqueness(table: $table, name: $unique_name) === true) {
				return false;
			}
		}

		match ($this->db_driver) {
			MgrDriver::Postgres => (function () use ($table, $columns, $index_name, $unique_sql, $prefix_lengths) {
				$table_ident   = $this->db->escape_identifiers($table);
				$columns_ident = implode(', ', array_map(
					fn ($c) => isset($prefix_lengths[$c])
						? "left({$this->db->escape_identifiers($c)}, {$prefix_lengths[$c]})"
						: $this->db->escape_identifiers($c),
					$columns
				));
				$this->_ddl("CREATE {$unique_sql}INDEX IF NOT EXISTS {$this->db->escape_identifiers($index_name)} ON {$table_ident} ({$columns_ident});");
			})(),
			MgrDriver::SQLite => (function () use ($table, $columns, $index_name, $unique_sql) {
				$table_ident   = $this->db->escape_identifiers($table);
				$columns_ident = implode(', ', array_map([$this->db, 'escape_identifiers'], $columns));
				$this->db->query("CREATE {$unique_sql}INDEX IF NOT EXISTS {$index_name} ON {$table_ident} ({$columns_ident});");
			})(),
			MgrDriver::SQLServer => (function () use ($table, $columns, $index_name, $unique_sql) {
				$table_ident   = $this->db->escape_identifiers($table);
				$columns_ident = implode(', ', array_map([$this->db, 'escape_identifiers'], $columns));
				$this->_ddl("CREATE {$unique_sql}INDEX {$index_name} ON {$table_ident} ({$columns_ident});");
			})(),
			MgrDriver::MySQL,
			MgrDriver::MariaDB => (function () use ($table, $columns, $index_name, $unique_sql, $prefix_lengths) {
				$table_ident   = '`' . $table . '`';
				$columns_ident = implode(', ', array_map(
					fn ($c) => isset($prefix_lengths[$c]) ? "`{$c}`({$prefix_lengths[$c]})" : "`{$c}`",
					$columns
				));
				$this->_ddl("ALTER TABLE {$table_ident} ADD {$unique_sql}INDEX `{$index_name}` ({$columns_ident});");
			})()
		};

		return true;
	}

	/**
	 * Drops an index from an existing table, if a matching one exists. On PostgreSQL a unique
	 * constraint (a field's `unique`) is dropped as a constraint.
	 *
	 * @param  string $table   Table name
	 * @param  array|string $columns  Column(s) the index was created on — ignored when $name is
	 *         given, still required so a call site can name the intent either way
	 * @param  string|null $name  Exact index name to look for, bypassing the derived name — needed
	 *         for an index created outside this builder (hand-run DDL, a name that differs per
	 *         environment)
	 * @param  bool $unique  The `unique` the index was created with; it picks the derived name.
	 *         Ignored when $name is given
	 * @return bool  true if a matching index existed and was dropped, false if none did
	 * @throws RuntimeException on PostgreSQL if the index backs a primary-key or exclusion constraint
	 */
	protected function drop_index(string $table, array|string $columns, ?string $name = null, bool $unique = false): bool
	{
		$index_name = $name ?? $this->_index_name(table: $table, columns: (array)$columns, unique: $unique);

		if (!$this->_index_exists($table, $index_name)) {
			return false;
		}

		match ($this->db_driver) {
			MgrDriver::Postgres => (function () use ($table, $index_name) {
				$constraint_type = $this->_pg_index_constraint_type(table: $table, index_name: $index_name);

				if ($constraint_type === null) {
					$this->_ddl('DROP INDEX ' . $this->db->escape_identifiers($index_name) . ';');

					return;
				}

				if ($constraint_type !== 'u') {
					throw new RuntimeException(
						"MGR_Migration_builder::drop_index(): '{$index_name}' on '{$table}' backs a primary-key or "
							. 'exclusion constraint; drop_index() drops indexes and unique constraints only '
							. '(a primary key: use drop_primary_key()).'
					);
				}

				// DROP INDEX refuses an index that backs a constraint.
				$this->_ddl(
					'ALTER TABLE ' . $this->db->escape_identifiers($table)
						. ' DROP CONSTRAINT ' . $this->db->escape_identifiers($index_name) . ';'
				);
			})(),
			MgrDriver::SQLite => $this->_ddl("DROP INDEX {$index_name};"),
			MgrDriver::SQLServer => (function () use ($table, $index_name) {
				$table_ident = $this->db->escape_identifiers($table);
				$this->_ddl("DROP INDEX {$index_name} ON {$table_ident};");
			})(),
			MgrDriver::MySQL,
			MgrDriver::MariaDB => (function () use ($table, $index_name) {
				$table_ident = '`' . $table . '`';
				$this->_ddl("DROP INDEX `{$index_name}` ON {$table_ident};");
			})(),
		};

		return true;
	}

	/**
	 * Adds a foreign key to an existing table.
	 *
	 * @param  string $table        Table getting the FK column
	 * @param  string $column       Column on $table holding the reference
	 * @param  string $ref_table    Referenced table
	 * @param  string $ref_column   Referenced column. Default 'id'
	 * @param  string $on_delete    One of self::FK_ACTIONS. Default 'RESTRICT'
	 * @param  string $on_update    One of self::FK_ACTIONS. Default 'RESTRICT'
	 * @param  string|null $name    Exact constraint name to use, bypassing the derived name
	 * @return bool  true if the foreign key was created, false if a matching one already existed (no-op)
	 * @throws RuntimeException on SQLite
	 * @throws InvalidArgumentException if $on_delete/$on_update isn't in self::FK_ACTIONS
	 */
	protected function add_foreign_key(
		string $table,
		string $column,
		string $ref_table,
		string $ref_column = 'id',
		string $on_delete = 'RESTRICT',
		string $on_update = 'RESTRICT',
		?string $name = null,
	): bool {
		if ($this->db_driver === MgrDriver::SQLite) {
			throw new RuntimeException(
				"MGR_Migration_builder::add_foreign_key(): SQLite cannot add a foreign key to the "
					. "existing table '{$table}'."
			);
		}
		if (!in_array($on_delete, self::FK_ACTIONS, true)) {
			throw new InvalidArgumentException("add_foreign_key(): invalid on_delete '{$on_delete}'.");
		}
		if (!in_array($on_update, self::FK_ACTIONS, true)) {
			throw new InvalidArgumentException("add_foreign_key(): invalid on_update '{$on_update}'.");
		}

		$fk_name = $name ?? $this->_fk_name($table, $column);

		if ($this->_fk_exists($table, $fk_name)) {
			return false;
		}

		$fk_ident = $this->db->escape_identifiers($fk_name);
		// SQL Server has no RESTRICT keyword — same behavior as NO ACTION there.
		$on_delete_sql = ($this->db_driver === MgrDriver::SQLServer && $on_delete === 'RESTRICT') ? 'NO ACTION' : $on_delete;
		$on_update_sql = ($this->db_driver === MgrDriver::SQLServer && $on_update === 'RESTRICT') ? 'NO ACTION' : $on_update;

		$table_ident     = $this->db->escape_identifiers($table);
		$column_ident    = $this->db->escape_identifiers($column);
		$ref_table_ident = $this->db->escape_identifiers($ref_table);
		$ref_column_ident = $this->db->escape_identifiers($ref_column);

		$this->_ddl(
			"ALTER TABLE {$table_ident} ADD CONSTRAINT {$fk_ident} FOREIGN KEY ({$column_ident}) "
				. "REFERENCES {$ref_table_ident} ({$ref_column_ident}) "
				. "ON DELETE {$on_delete_sql} ON UPDATE {$on_update_sql};"
		);

		return true;
	}

	/**
	 * Drops a foreign key from an existing table, if a matching one exists.
	 *
	 * @param  string $table   Table the FK lives on
	 * @param  string $column  Column the FK was created on — ignored when $name is given, still
	 *         required so a call site can name the intent either way
	 * @param  string|null $name  Exact constraint name to look for, bypassing the derived name —
	 *         needed for a constraint created outside this builder or named differently per environment
	 * @return bool  true if a matching foreign key existed and was dropped, false if none did
	 * @throws RuntimeException on SQLite
	 */
	protected function drop_foreign_key(string $table, string $column, ?string $name = null): bool
	{
		if ($this->db_driver === MgrDriver::SQLite) {
			throw new RuntimeException(
				"MGR_Migration_builder::drop_foreign_key(): SQLite cannot drop the foreign key on "
					. "'{$table}.{$column}'."
			);
		}

		$fk_name = $name ?? $this->_fk_name($table, $column);

		if (!$this->_fk_exists($table, $fk_name)) {
			return false;
		}

		$fk_ident    = $this->db->escape_identifiers($fk_name);
		$table_ident = $this->db->escape_identifiers($table);

		match ($this->db_driver) {
			MgrDriver::MySQL,
			MgrDriver::MariaDB => $this->_ddl("ALTER TABLE {$table_ident} DROP FOREIGN KEY {$fk_ident};"),
			MgrDriver::Postgres,
			MgrDriver::SQLServer => $this->_ddl("ALTER TABLE {$table_ident} DROP CONSTRAINT {$fk_ident};"),
		};

		return true;
	}

	/**
	 * Adds a primary key to an existing table.
	 *
	 * @throws RuntimeException on SQLite, or if the table already has a primary key — unlike
	 *   add_index()/add_foreign_key(), which no-op on a name match, a table has only one primary
	 *   key slot: one already existing on different columns means the caller's intent (drop the
	 *   old key first) wasn't met, not that this call is a harmless retry.
	 */
	protected function add_primary_key(string $table, array|string $columns): void
	{
		if ($this->db_driver === MgrDriver::SQLite) {
			throw new RuntimeException(
				"MGR_Migration_builder::add_primary_key(): SQLite cannot add a primary key to the existing table '{$table}'."
			);
		}

		if ($this->_existing_pk_name($table) !== null) {
			throw new RuntimeException(
				"MGR_Migration_builder::add_primary_key(): table '{$table}' already has a primary key — drop it first."
			);
		}

		$table_ident   = $this->db->escape_identifiers($table);
		$columns_ident = implode(', ', array_map([$this->db, 'escape_identifiers'], (array)$columns));

		match ($this->db_driver) {
			// MySQL/MariaDB rename every primary key to the literal PRIMARY — naming it there is pointless.
			MgrDriver::MySQL,
			MgrDriver::MariaDB => $this->_ddl("ALTER TABLE {$table_ident} ADD PRIMARY KEY ({$columns_ident});"),
			MgrDriver::Postgres,
			MgrDriver::SQLServer => $this->_ddl(
				"ALTER TABLE {$table_ident} ADD CONSTRAINT {$this->db->escape_identifiers($this->_pk_name($table))} "
					. "PRIMARY KEY ({$columns_ident});"
			),
		};
	}

	/**
	 * Drops the primary key from an existing table.
	 *
	 * MySQL/MariaDB reject this while it would leave an AUTO_INCREMENT column
	 * unkeyed — index that column first, and drop the index once the new key
	 * is in place.
	 *
	 * @return bool  true if the table had a primary key and it was dropped, false if it didn't
	 * @throws RuntimeException on SQLite
	 */
	protected function drop_primary_key(string $table): bool
	{
		if ($this->db_driver === MgrDriver::SQLite) {
			throw new RuntimeException(
				"MGR_Migration_builder::drop_primary_key(): SQLite cannot drop the primary key of the existing table '{$table}'."
			);
		}

		// Read the live name rather than _pk_name(): a table the framework did not create
		// carries the engine's own ({table}_pkey, PK__table__<hash>) — MySQL/MariaDB report
		// it back as the literal 'PRIMARY' regardless.
		$pk_name = $this->_existing_pk_name($table);

		if ($pk_name === null) {
			return false;
		}

		$table_ident = $this->db->escape_identifiers($table);

		match ($this->db_driver) {
			MgrDriver::MySQL,
			MgrDriver::MariaDB => $this->_ddl("ALTER TABLE {$table_ident} DROP PRIMARY KEY;"),
			MgrDriver::Postgres,
			MgrDriver::SQLServer => $this->_ddl(
				"ALTER TABLE {$table_ident} DROP CONSTRAINT {$this->db->escape_identifiers($pk_name)};"
			),
		};

		return true;
	}

	/**
	 * Adds AUTO_INCREMENT to an existing column, numbering the rows that hold
	 * no value yet (0 or NULL) and continuing past the highest existing one.
	 * The column must already be keyed — MySQL/MariaDB reject an unkeyed
	 * AUTO_INCREMENT column. Any COMMENT on the column is lost.
	 *
	 * @throws RuntimeException on SQL Server/SQLite, or when the column is not found
	 */
	protected function add_auto_increment(string $table, string $column): void
	{
		if ($this->db_driver === MgrDriver::SQLServer || $this->db_driver === MgrDriver::SQLite) {
			throw new RuntimeException(
				"MGR_Migration_builder::add_auto_increment(): {$this->db_driver->name} cannot add an "
					. "auto-increment attribute to the existing column '{$table}.{$column}'."
			);
		}

		$table_ident  = $this->db->escape_identifiers($table);
		$column_ident = $this->db->escape_identifiers($column);

		match ($this->db_driver) {
			MgrDriver::MySQL,
			MgrDriver::MariaDB => (function () use ($table, $column, $table_ident, $column_ident) {
				// MODIFY COLUMN redeclares the whole column, so the current type has to be
				// read back rather than assumed.
				$row = $this->db->query(
					"SHOW COLUMNS FROM {$table_ident} WHERE Field = " . $this->db->escape($column) . ';'
				)->row();

				if ($row === null) {
					throw new RuntimeException(
						"MGR_Migration_builder::add_auto_increment(): column '{$table}.{$column}' not found."
					);
				}

				// MODIFY numbers 0/NULL rows in scan order from a running counter, so a 0 ahead of a real
				// id can take its value; number them past the highest first.
				$this->_ddl(
					"SET @mgr_auto_increment = (SELECT COALESCE(MAX({$column_ident}), 0) FROM {$table_ident});"
				);
				$this->_ddl(
					"UPDATE {$table_ident} SET {$column_ident} = (@mgr_auto_increment := @mgr_auto_increment + 1) "
						. "WHERE {$column_ident} = 0 OR {$column_ident} IS NULL;"
				);

				$this->_ddl(
					"ALTER TABLE {$table_ident} MODIFY COLUMN {$column_ident} {$row->Type} NOT NULL AUTO_INCREMENT;"
				);
			})(),
			MgrDriver::Postgres => (function () use ($table, $column, $table_ident, $column_ident) {
				$sequence = $this->_pg_sequence_name($table, $column);
				// regclass input folds an unquoted name, so the literal carries the quoted identifier.
				$sequence_regclass = $this->db->escape($this->db->escape_identifiers($sequence)) . '::regclass';

				// Identity needs NOT NULL and no default; a nextval() default stays, so SERIAL is refused.
				$this->_ddl("UPDATE {$table_ident} SET {$column_ident} = 0 WHERE {$column_ident} IS NULL;");
				$this->_ddl("ALTER TABLE {$table_ident} ALTER COLUMN {$column_ident} SET NOT NULL;");

				$default = $this->db->query(
					'SELECT column_default FROM information_schema.columns WHERE table_name = ' . $this->db->escape($table)
						. " AND table_schema = {$this->_schema_expr()} AND column_name = " . $this->db->escape($column) . ';'
				)->row()->column_default ?? null;

				if ($default !== null && !str_starts_with($default, 'nextval(')) {
					$this->_ddl("ALTER TABLE {$table_ident} ALTER COLUMN {$column_ident} DROP DEFAULT;");
				}

				$this->_ddl(
					"ALTER TABLE {$table_ident} ALTER COLUMN {$column_ident} "
						. 'ADD GENERATED BY DEFAULT AS IDENTITY;'
				);
				// Position first, so the rows numbered next continue past the highest real value.
				$this->_ddl(
					"SELECT setval({$sequence_regclass}, "
						. "COALESCE(NULLIF((SELECT MAX({$column_ident}) FROM {$table_ident}), 0), 1), "
						. "COALESCE((SELECT MAX({$column_ident}) FROM {$table_ident}), 0) > 0);"
				);
				$this->_ddl(
					"UPDATE {$table_ident} SET {$column_ident} = nextval({$sequence_regclass}) "
						. "WHERE {$column_ident} = 0;"
				);
			})(),
		};
	}

	/**
	 * Positions a PostgreSQL column's sequence past MAX(column) (1 on an empty table) after
	 * explicit-id inserts, which never advance it. A no-op on every other engine and on a column
	 * that owns no sequence; the table name is used as given, without the connection's dbprefix.
	 */
	protected function reset_sequence(string $table, string $column = 'id'): void
	{
		if ($this->db_driver !== MgrDriver::Postgres) {
			return;
		}

		$table_ident  = $this->db->escape_identifiers($table);
		$column_ident = $this->db->escape_identifiers($column);

		// pg_get_serial_sequence() is NULL for a column with no owned sequence, and setval(NULL, ...)
		// returns NULL without error; is_called = false leaves the value for the next nextval().
		$this->_ddl(
			'SELECT setval(pg_get_serial_sequence(' . $this->db->escape($table_ident) . ', '
				. $this->db->escape($column) . "), COALESCE(MAX({$column_ident}), 0) + 1, false) FROM {$table_ident}"
		);
	}

	// ── DDL execution ────────────────────────────────────────────────────────

	/**
	 * Runs one load-bearing statement like `query()`, returning its result, and throws when the
	 * engine rejects it with `db_debug` off, where a bare `query()` returns `false` and carries on.
	 *
	 * @return object|true the result object of a read, `true` for a write
	 * @throws RuntimeException with the engine's error and the start of the statement
	 */
	protected function _ddl(string $sql): object|true
	{
		$result = $this->db->query($sql);

		if ($result === false) {
			$this->_ddl_failed($sql);
		}

		return $result;
	}

	/**
	 * Throws for a statement that failed, with the engine's last error. Public dbforge calls
	 * that return `false` pass `$this->db->last_query()`.
	 *
	 * @throws RuntimeException always
	 */
	protected function _ddl_failed(string $sql): never
	{
		$error = $this->db->error()['message'] ?? 'unknown error';

		// Inside a PostgreSQL DDL transaction this propagates past end_ddl_transaction() on purpose:
		// the runner rolls back a migration that throws.
		throw new RuntimeException(
			"MGR_Migration_builder: statement failed: {$error} — "
				. substr((string)preg_replace('/\s+/', ' ', $sql), 0, 120)
		);
	}

	// ── DDL transaction ──────────────────────────────────────────────────────

	/**
	 * Opens a transaction on PostgreSQL, the one engine whose DDL rolls back; a no-op elsewhere.
	 * Pair with end_ddl_transaction() in up() and down().
	 */
	protected function start_ddl_transaction(): void
	{
		if ($this->db_driver === MgrDriver::Postgres) {
			$this->db->trans_begin();
		}
	}

	/**
	 * Commits what start_ddl_transaction() opened, or rolls it back and throws if a statement
	 * failed meanwhile. Does nothing outside PostgreSQL.
	 *
	 * @throws RuntimeException if a statement in the transaction failed
	 */
	protected function end_ddl_transaction(): void
	{
		if ($this->db_driver !== MgrDriver::Postgres) {
			return;
		}

		if ($this->db->trans_status() === false) {
			$this->db->trans_rollback();

			throw new RuntimeException(
				'MGR_Migration_builder::end_ddl_transaction(): a statement failed; the transaction was rolled back.'
			);
		}

		$this->db->trans_commit();
	}

	// ── Destructive down() guard ─────────────────────────────────────────────

	/**
	 * Whether $table holds more rows than $min. A `down()` that drops columns or
	 * narrows a load-bearing table calls this first and throws when true — remove
	 * the check only once a destructive downgrade against real data is intentional.
	 *
	 * @param  int $min  Row count to exceed before this reports true. Raise it above 0
	 *         for a table a fresh install always seeds — e.g. 1 for a table with one
	 *         seeded row — so the guard only fires once real usage exists.
	 */
	protected function has_data(string $table, int $min = 0): bool
	{
		return $this->db->count_all($table) > $min;
	}

	/**
	 * Throws if $table holds values a unique key on $column (or on the combination of several) would reject, under the
	 * column's collation, or its CI collation when $case_insensitive is true (applied to every listed column). Run before
	 * modify_column()/add_index(unique: true) on a populated table. A row with NULL in any listed column is ignored (a
	 * unique key accepts several).
	 *
	 * @param  string|string[] $column One column, or the columns of a composite key
	 * @throws RuntimeException naming table.column(s), the group count and up to 20 groups of ids
	 */
	protected function assert_no_duplicates(string $table, string|array $column, bool $case_insensitive, string $id_column = 'id'): void
	{
		$report_limit = 20;
		$columns      = (array) $column;
		$table_ident  = $this->db->escape_identifiers($table);
		$id_ident     = $this->db->escape_identifiers($id_column);

		$compared = [];
		$not_null = [];
		$joined   = [];
		foreach ($columns as $name) {
			$name_ident = $this->db->escape_identifiers($name);
			$collate    = $case_insensitive ? " COLLATE {$this->_ci_collation_clause($name)}" : '';
			$compared[] = $name_ident . $collate;
			$not_null[] = "{$name_ident} IS NOT NULL";
			$joined[]   = $this->db->escape_identifiers("dup_member.{$name}") . $collate . ' = ' . $this->db->escape_identifiers("dup_first.{$name}") . $collate;
		}

		$groups = $this->db->query(
			"SELECT MIN({$id_ident}) AS first_id, COUNT(*) AS row_count FROM {$table_ident} "
				. 'WHERE ' . implode(' AND ', $not_null) . ' GROUP BY ' . implode(', ', $compared) . ' HAVING COUNT(*) > 1 ORDER BY first_id;'
		)->result_array();

		if ($groups === []) {
			return;
		}

		$id_lists = [];
		foreach (array_slice($groups, 0, $report_limit) as $group) {
			$rows = $this->db->query(
				'SELECT ' . $this->db->escape_identifiers("dup_member.{$id_column}") . " AS id FROM {$table_ident} AS dup_member "
					. "JOIN {$table_ident} AS dup_first ON " . $this->db->escape_identifiers("dup_first.{$id_column}") . ' = ? AND ' . implode(' AND ', $joined)
					. ' ORDER BY ' . $this->db->escape_identifiers("dup_member.{$id_column}") . ';',
				[$group['first_id']]
			)->result_array();
			$id_lists[] = '[' . implode(', ', array_column($rows, 'id')) . ']';
		}

		$group_count = count($groups);
		$label       = count($columns) === 1 ? "{$table}.{$columns[0]}" : "{$table}.(" . implode(', ', $columns) . ')';
		$semantics   = $case_insensitive ? 'under its case-insensitive collation' : "under the column's collation";

		throw new RuntimeException(
			"MGR_Migration_builder::assert_no_duplicates(): {$label} has {$group_count} duplicate group(s) "
				. "{$semantics}; fix them before migrating. Ids (first {$report_limit} groups): "
				. implode(', ', $id_lists) . '.'
		);
	}

	/**
	 * Throws if a row of $table names, in $column, no row of $ref_table: run before add_foreign_key() on a
	 * populated table. A NULL in $column is ignored, as a foreign key ignores it.
	 *
	 * @throws RuntimeException naming table.column, ref_table.ref_column, the row count and up to 20 ids
	 */
	protected function assert_no_orphans(string $table, string $column, string $ref_table, string $ref_column = 'id', string $id_column = 'id'): void
	{
		$report_limit  = 20;
		$child_id      = $this->db->escape_identifiers("child.{$id_column}");
		$child_column  = $this->db->escape_identifiers("child.{$column}");
		$parent_column = $this->db->escape_identifiers("parent.{$ref_column}");

		$rows = $this->db->query(
			"SELECT {$child_id} AS id FROM {$this->db->escape_identifiers($table)} AS child "
				. "LEFT JOIN {$this->db->escape_identifiers($ref_table)} AS parent ON {$parent_column} = {$child_column} "
				. "WHERE {$parent_column} IS NULL AND {$child_column} IS NOT NULL ORDER BY {$child_id};"
		)->result_array();

		if ($rows === []) {
			return;
		}

		throw new RuntimeException(
			"MGR_Migration_builder::assert_no_orphans(): {$table}.{$column} has " . count($rows)
				. " row(s) naming no {$ref_table}.{$ref_column}; fix them before migrating. Ids (first {$report_limit}): ["
				. implode(', ', array_slice(array_column($rows, 'id'), 0, $report_limit)) . '].'
		);
	}

	/**
	 * Throws if any of $columns holds NULL — run before a modify_column() that makes them NOT NULL,
	 * which MySQL/MariaDB with strict mode off would otherwise satisfy by rewriting the NULLs to ''/0.
	 *
	 * @param  string[] $columns
	 * @throws RuntimeException naming each table.column, its NULL row count and up to 20 ids
	 */
	protected function assert_no_nulls(string $table, array $columns, string $id_column = 'id'): void
	{
		$report_limit = 20;
		$found        = [];

		foreach ($columns as $column) {
			$null_rows = $this->db->where($column, null)->count_all_results($table);
			if ($null_rows === 0) {
				continue;
			}

			$rows    = $this->db->select($id_column)->where($column, null)->order_by($id_column)->limit($report_limit)->get($table)->result_array();
			$found[] = "{$table}.{$column}: {$null_rows} row(s), ids (first {$report_limit}): [" . implode(', ', array_column($rows, $id_column)) . ']';
		}

		if ($found !== []) {
			throw new RuntimeException(
				'MGR_Migration_builder::assert_no_nulls(): ' . implode('; ', $found) . '; fix them before migrating.'
			);
		}
	}

	/**
	 * The index name the forge derives, so `dbforge->add_key()` and these helpers agree.
	 */
	protected function _index_name(string $table, array $columns, bool $unique = false): string
	{
		return $this->dbforge->index_name(table: $table, columns: $columns, unique: $unique);
	}

	/**
	 * Whether an index by this exact name exists on the table, per the engine's own catalog.
	 */
	protected function _index_exists(string $table, string $index_name): bool
	{
		return $this->dbforge->index_uniqueness(table: $table, name: $index_name) !== null;
	}

	/**
	 * The kind of constraint behind a PostgreSQL index of this name: `p` primary key, `u` unique,
	 * `x` exclusion. Null when no constraint backs it.
	 */
	protected function _pg_index_constraint_type(string $table, string $index_name): ?string
	{
		// A foreign key or check constraint can share a plain index's name; only index-backing kinds count.
		$row = $this->db->query(
			'SELECT c.contype FROM pg_constraint c '
				. 'JOIN pg_class t ON t.oid = c.conrelid '
				. 'JOIN pg_namespace n ON n.oid = t.relnamespace '
				. "WHERE n.nspname = current_schema() AND t.relname = ? AND c.conname = ? AND c.contype IN ('p', 'u', 'x')",
			[$table, $index_name]
		)->row();

		return $row === null ? null : (string)$row->contype;
	}

	/**
	 * Generates a consistent foreign key constraint name.
	 */
	protected function _fk_name(string $table, string $column): string
	{
		return $this->_truncate_identifier("fk_{$table}_{$column}");
	}

	/**
	 * The engine's own schema-qualifying expression for an `information_schema` lookup —
	 * shared by every catalog query below. Not reachable on SQLite, which has no such catalog;
	 * every caller already throws before reaching one of these queries there.
	 */
	protected function _schema_expr(): string
	{
		return match ($this->db_driver) {
			MgrDriver::Postgres  => 'current_schema()',
			MgrDriver::SQLServer => 'SCHEMA_NAME()',
			MgrDriver::MySQL,
			MgrDriver::MariaDB   => 'DATABASE()',
			MgrDriver::SQLite    => throw new RuntimeException(
				'MGR_Migration_builder::_schema_expr(): SQLite has no schema-qualified information_schema catalog to query.'
			),
		};
	}

	/**
	 * Whether a foreign key by this exact name exists on the table, per
	 * `information_schema.table_constraints`.
	 */
	protected function _fk_exists(string $table, string $fk_name): bool
	{
		$row = $this->db->query(
			'SELECT 1 FROM information_schema.table_constraints WHERE table_name = '
				. $this->db->escape($table) . " AND table_schema = {$this->_schema_expr()} "
				. 'AND constraint_name = ' . $this->db->escape($fk_name)
				. " AND constraint_type = 'FOREIGN KEY';"
		)->row();

		return $row !== null;
	}

	/**
	 * Generates a consistent primary key constraint name.
	 */
	protected function _pk_name(string $table): string
	{
		return $this->_truncate_identifier("pk_{$table}");
	}

	/**
	 * The live name of the table's primary key constraint, per
	 * `information_schema.table_constraints` — not `_pk_name()`, since a table this builder
	 * did not create carries the engine's own name instead. MySQL/MariaDB always report it
	 * back as the literal `'PRIMARY'`. Null if the table has no primary key.
	 */
	protected function _existing_pk_name(string $table): ?string
	{
		$row = $this->db->query(
			'SELECT constraint_name AS pk_name FROM information_schema.table_constraints WHERE table_name = '
				. $this->db->escape($table) . " AND table_schema = {$this->_schema_expr()} AND constraint_type = 'PRIMARY KEY';"
		)->row();

		return $row->pk_name ?? null;
	}

	/**
	 * The sequence name Postgres gives an identity or SERIAL column.
	 */
	protected function _pg_sequence_name(string $table, string $column): string
	{
		return $this->dbforge->pg_object_name(table_part: $table, column_part: $column, label: 'seq');
	}

	/**
	 * Ensures an identifier never exceeds the engine's name limit.
	 * Pass $constraint only to override that limit.
	 */
	protected function _truncate_identifier(string $identifier, ?int $constraint = null): string
	{
		return $this->dbforge->truncate_identifier(identifier: $identifier, limit: $constraint);
	}

	/**
	 * Enable the use of CI super-global
	 *
	 * @param	string	$var
	 * @return	mixed
	 */
	public function __get($var)
	{
		return get_instance()->$var;
	}
}
