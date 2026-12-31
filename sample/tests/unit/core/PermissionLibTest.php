<?php

defined('BASEPATH') or exit('No direct script access allowed');

// The class this project loads as permission_lib: its application/libraries override, else the
// package alias. To test a module-level override, require that module's Permission_lib.php instead.
require_once is_file(APPPATH . 'libraries/Permission_lib.php')
	? APPPATH . 'libraries/Permission_lib.php'
	: MGRPATH . 'package/libraries/Permission_lib.php';

/**
 * Permission_lib with its configured providers taken from the test instead of
 * lib_permission.php, so a project's own providers never reach this suite.
 */
class Permission_lib_test_double extends Permission_lib
{
	/** @var array<string, string> class => file; [] unless a test sets it. */
	public static array $configured = [];

	#[\Override]
	protected function configured_providers(): array
	{
		return self::$configured;
	}
}

/**
 * Answers with the decisions it was given, in order, and abstains once they run
 * out; records every caller id it was asked about.
 */
class Permission_lib_test_provider implements MGR_Permission_provider
{
	/** @var array<int, int|string|null> */
	public array $seen_user_ids = [];

	/** @var array<int, bool|null> */
	private array $answers;

	private int $calls = 0;

	/** @param bool|null ...$answers One decision per call, then null forever. */
	public function __construct(bool|null ...$answers)
	{
		$this->answers = $answers;
	}

	public function decide(int|string|null $user_id, string $slug, array $context = []): ?bool
	{
		$this->seen_user_ids[] = $user_id;

		return $this->answers[$this->calls++] ?? null;
	}
}

/** Always allows; built by the library from a configured class => file entry, so it counts its calls statically. */
class Permission_lib_allowing_provider implements MGR_Permission_provider
{
	public static int $calls = 0;

	public function decide(int|string|null $user_id, string $slug, array $context = []): ?bool
	{
		self::$calls++;

		return true;
	}
}

/** Throws on every call. */
class Permission_lib_throwing_provider implements MGR_Permission_provider
{
	public function decide(int|string|null $user_id, string $slug, array $context = []): ?bool
	{
		throw new RuntimeException('PermissionLibTest: provider unavailable');
	}
}

/** Declared in a configured file but implements nothing. */
class Permission_lib_not_a_provider
{
}

/**
 * permission_lib: a caller that uses no provider gets exactly what the REST
 * group/level gate answers, a deny from any provider wins over an allow from
 * another, a provider that throws or cannot be built never grants, and the
 * configured providers register on construction.
 */
class PermissionLibTest extends AuthTestCase
{
	private const GROUP_HIGH     = 'phpunit_permission_high';
	private const GROUP_LOW      = 'phpunit_permission_low';
	private const GROUP_NO_LEVEL = 'phpunit_permission_no_level';

	private const IDENTITY_HIGH  = 'phpunit_permission_high_user';
	private const IDENTITY_LOW   = 'phpunit_permission_low_user';
	private const IDENTITY_NONE  = 'phpunit_permission_none_user';
	private const IDENTITY_MIXED = 'phpunit_permission_mixed_user';

	private static int $high_user_id;
	private static int $low_user_id;
	private static int $no_group_user_id;
	private static int $mixed_user_id;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::delete_group_if_exists(self::GROUP_HIGH);
		self::delete_group_if_exists(self::GROUP_LOW);
		self::delete_group_if_exists(self::GROUP_NO_LEVEL);

		$high_group     = self::$auth->create_group(self::GROUP_HIGH, 'PHPUnit high level', ['level' => 20]);
		$low_group      = self::$auth->create_group(self::GROUP_LOW, 'PHPUnit low level', ['level' => 5]);
		$no_level_group = self::$auth->create_group(self::GROUP_NO_LEVEL, 'PHPUnit no level');

		self::assertNotFalse($high_group, 'fixture create_group(' . self::GROUP_HIGH . ') failed');
		self::assertNotFalse($low_group, 'fixture create_group(' . self::GROUP_LOW . ') failed');
		self::assertNotFalse($no_level_group, 'fixture create_group(' . self::GROUP_NO_LEVEL . ') failed');

		self::$high_user_id     = self::create_active_user(self::IDENTITY_HIGH);
		self::$low_user_id      = self::create_active_user(self::IDENTITY_LOW);
		self::$no_group_user_id = self::create_active_user(self::IDENTITY_NONE);
		self::$mixed_user_id    = self::create_active_user(self::IDENTITY_MIXED);

		self::$auth->add_to_group((int) $high_group, self::$high_user_id);
		self::$auth->add_to_group((int) $low_group, self::$low_user_id);
		// register() puts a user in the default group; this one needs no group at all.
		self::$auth->remove_from_group(0, self::$no_group_user_id);
		// A NULL level beside a real one: PostgreSQL sorts NULL first under DESC.
		self::$auth->add_to_group((int) $high_group, self::$mixed_user_id);
		self::$auth->add_to_group((int) $no_level_group, self::$mixed_user_id);
	}

	public static function tearDownAfterClass(): void
	{
		foreach ([self::IDENTITY_HIGH, self::IDENTITY_LOW, self::IDENTITY_NONE, self::IDENTITY_MIXED] as $identity) {
			self::delete_user_if_exists($identity);
		}

		self::delete_group_if_exists(self::GROUP_HIGH);
		self::delete_group_if_exists(self::GROUP_LOW);
		self::delete_group_if_exists(self::GROUP_NO_LEVEL);
	}

	protected function setUp(): void
	{
		Permission_lib_test_double::$configured = [];
		Permission_lib_allowing_provider::$calls = 0;

		$this->load->model('rest_user_group');
	}

	/** @return array<string, int> Fixture users by label: levels 20, 5, none, and 20 beside a group without a level. */
	private static function fixture_users(): array
	{
		return [
			'level 20'                 => self::$high_user_id,
			'level 5'                  => self::$low_user_id,
			'no groups'                => self::$no_group_user_id,
			'level 20 plus a no-level' => self::$mixed_user_id,
		];
	}

	/**
	 * The caller's level as the REST gate computes logged_in_level: the max over
	 * get_users_groups(). Deliberately not get_highest_level(), which the library reads.
	 */
	private static function gate_level(int $user_id): int
	{
		$level = 0;
		foreach (self::$auth->get_users_groups($user_id)->result() as $group) {
			$level = max($level, (int) $group->level);
		}

		return $level;
	}

	/** @return Permission_lib_test_double Built with no configured provider unless the test set one: the fallback alone. */
	private function seam(): Permission_lib_test_double
	{
		return new Permission_lib_test_double();
	}

	public function test_legacy_fallback_matches_validate_group_for_a_matrix_of_cases(): void
	{
		$cases = [
			self::GROUP_HIGH,
			self::GROUP_LOW,
			[self::GROUP_HIGH, 'admin'],
			[self::GROUP_LOW, self::GROUP_HIGH],
			'admin',
			'members',
			'unknown_group',
		];

		foreach (self::fixture_users() as $label => $user_id) {
			foreach ($cases as $group) {
				$this->assertSame(
					(bool) $this->rest_user_group->validate_group($user_id, $group),
					$this->seam()->can($user_id, 'legacy.group_slug', ['group' => $group]),
					"fallback group case " . json_encode($group) . " for the {$label} user",
				);
			}
		}
	}

	public function test_legacy_fallback_matches_the_level_check_for_a_matrix_of_cases(): void
	{
		foreach (self::fixture_users() as $label => $user_id) {
			$gate_level = self::gate_level($user_id);

			foreach ([1, 5, 6, 19, 20, 21] as $required_level) {
				$this->assertSame(
					$gate_level >= $required_level,
					$this->seam()->can($user_id, 'legacy.level_slug', ['level' => $required_level]),
					"fallback level {$required_level} for the {$label} user",
				);
			}
		}
	}

	public function test_legacy_fallback_with_both_axes_matches_the_rest_gate(): void
	{
		$groups = [self::GROUP_HIGH, self::GROUP_LOW, 'admin', 'members', 'unknown_group'];

		foreach (self::fixture_users() as $label => $user_id) {
			$gate_level = self::gate_level($user_id);

			foreach ([1, 5, 10, 20] as $required_level) {
				foreach ($groups as $group) {
					// What _remap answers with both axes configured: either one passing grants.
					$expected = $gate_level >= $required_level
						|| (bool) $this->rest_user_group->validate_group($user_id, $group);

					$this->assertSame(
						$expected,
						$this->seam()->can($user_id, 'legacy.both_slug', ['level' => $required_level, 'group' => $group]),
						"combined case level {$required_level} / group {$group} for the {$label} user",
					);
				}
			}
		}
	}

	public function test_a_deny_from_any_provider_wins_over_an_allow_from_another(): void
	{
		$allow_then_deny = $this->seam();
		$allow_then_deny->register_provider(new Permission_lib_test_provider(true));
		$allow_then_deny->register_provider(new Permission_lib_test_provider(false));

		$deny_then_allow = $this->seam();
		$deny_then_allow->register_provider(new Permission_lib_test_provider(false));
		$deny_then_allow->register_provider(new Permission_lib_test_provider(true));

		$this->assertFalse($allow_then_deny->can(self::$high_user_id, 'provider.slug'));
		$this->assertFalse($deny_then_allow->can(self::$high_user_id, 'provider.slug'));
	}

	public function test_an_allow_from_a_provider_grants_without_a_legacy_gate(): void
	{
		$seam = $this->seam();
		$seam->register_provider(new Permission_lib_test_provider(true));

		$this->assertTrue($seam->can(self::$no_group_user_id, 'provider.slug'));
	}

	public function test_abstaining_providers_leave_the_legacy_answer_untouched(): void
	{
		$seam = $this->seam();
		$seam->register_provider(new Permission_lib_test_provider(null, null));
		$seam->register_provider(new Permission_lib_test_provider(null));

		$this->assertSame(
			(bool) $this->rest_user_group->validate_group(self::$high_user_id, self::GROUP_HIGH),
			$seam->can(self::$high_user_id, 'legacy.group_slug', ['group' => self::GROUP_HIGH]),
		);
	}

	public function test_a_slug_with_no_provider_and_no_declared_axis_is_denied(): void
	{
		$this->assertFalse($this->seam()->can(self::$high_user_id, 'undeclared.slug'));
	}

	public function test_a_throwing_provider_denies_even_when_another_allows_or_the_fallback_grants(): void
	{
		$context = ['group' => self::GROUP_HIGH];
		$this->assertTrue($this->seam()->can(self::$high_user_id, 'legacy.group_slug', $context), 'precondition: the fallback alone grants');

		$throwing = $this->seam();
		$throwing->register_provider(new Permission_lib_throwing_provider());

		$allow_then_throw = $this->seam();
		$allow_then_throw->register_provider(new Permission_lib_test_provider(true));
		$allow_then_throw->register_provider(new Permission_lib_throwing_provider());

		$this->assertFalse($throwing->can(self::$high_user_id, 'legacy.group_slug', $context));
		$this->assertFalse($allow_then_throw->can(self::$high_user_id, 'legacy.group_slug', $context));
	}

	public function test_a_configured_provider_decides_after_construction(): void
	{
		Permission_lib_test_double::$configured = ['Permission_lib_allowing_provider' => __FILE__];

		$seam = $this->seam();

		$this->assertTrue($seam->can(self::$no_group_user_id, 'provider.slug'), 'the configured provider must be registered');
		$this->assertSame(1, Permission_lib_allowing_provider::$calls);
	}

	public function test_a_configured_provider_whose_file_is_missing_throws(): void
	{
		Permission_lib_test_double::$configured = ['Permission_lib_allowing_provider' => __DIR__ . '/missing_permission_provider.php'];

		$this->expectException(InvalidArgumentException::class);

		$this->seam();
	}

	public function test_a_configured_class_that_is_not_a_provider_throws(): void
	{
		Permission_lib_test_double::$configured = ['Permission_lib_not_a_provider' => __FILE__];

		$this->expectException(InvalidArgumentException::class);

		$this->seam();
	}

	public function test_an_unidentified_caller_is_denied_without_a_query_while_providers_still_receive_null(): void
	{
		$db       = $this->load->database_cache();
		$context  = ['level' => 1, 'group' => self::GROUP_HIGH];
		$recorder = new Permission_lib_test_provider();
		$seam     = $this->seam();
		$seam->register_provider($recorder);

		// Positive control: the same call for an identified caller does reach the database.
		$before = $db->total_queries();
		$this->assertTrue($seam->can(self::$high_user_id, 'legacy.both_slug', $context));
		$this->assertGreaterThan($before, $db->total_queries(), 'control: an identified caller must query');

		$before = $db->total_queries();
		$this->assertFalse($seam->can(null, 'legacy.both_slug', $context));
		$this->assertSame($before, $db->total_queries(), 'an unidentified caller must not query');

		$this->assertSame([self::$high_user_id, null], $recorder->seen_user_ids);
	}

	public function test_register_provider_after_construction_keeps_the_configured_providers(): void
	{
		Permission_lib_test_double::$configured = ['Permission_lib_allowing_provider' => __FILE__];

		$recorder = new Permission_lib_test_provider();
		$seam     = $this->seam();
		$seam->register_provider($recorder);

		$this->assertTrue($seam->can(self::$no_group_user_id, 'provider.slug'));
		$this->assertSame(1, Permission_lib_allowing_provider::$calls, 'the configured provider must still be consulted');
		$this->assertSame([self::$no_group_user_id], $recorder->seen_user_ids, 'the code-registered provider must be consulted too');
	}
}
