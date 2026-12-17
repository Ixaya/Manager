<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Answers with the decisions it was given, in order, and abstains once they run
 * out — lets a test pin both the order the seam asks its providers in and how
 * many times it built one.
 */
class Auth_test_provider implements MGR_Auth_provider
{
	public static int $constructed = 0;

	/** @var array<int, bool|null> */
	private array $answers;

	private int $calls = 0;

	/** @param bool|null ...$answers One decision per call, then null forever. */
	public function __construct(bool|null ...$answers)
	{
		$this->answers = $answers;
		self::$constructed++;
	}

	public function decide(int|string|null $user_id, string $slug, array $context = []): ?bool
	{
		return $this->answers[$this->calls++] ?? null;
	}
}

/**
 * The MGR_Auth seam: a caller that uses no provider gets exactly what the
 * pre-RBAC group/level gate answered, a deny from any provider wins over an
 * allow from another, and the hook is what registers providers.
 */
class AuthTest extends AuthTestCase
{
	private const GROUP_HIGH = 'phpunit_auth_high';
	private const GROUP_LOW  = 'phpunit_auth_low';

	private const IDENTITY_HIGH = 'phpunit_auth_high_user';
	private const IDENTITY_LOW  = 'phpunit_auth_low_user';
	private const IDENTITY_NONE = 'phpunit_auth_none_user';

	private static int $high_user_id;
	private static int $low_user_id;
	private static int $no_group_user_id;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::delete_group_if_exists(self::GROUP_HIGH);
		self::delete_group_if_exists(self::GROUP_LOW);

		$high_group = self::$auth->create_group(self::GROUP_HIGH, 'PHPUnit high level', ['level' => 20]);
		$low_group  = self::$auth->create_group(self::GROUP_LOW, 'PHPUnit low level', ['level' => 5]);

		self::assertNotFalse($high_group, 'fixture create_group(' . self::GROUP_HIGH . ') failed');
		self::assertNotFalse($low_group, 'fixture create_group(' . self::GROUP_LOW . ') failed');

		self::$high_user_id     = self::create_active_user(self::IDENTITY_HIGH);
		self::$low_user_id      = self::create_active_user(self::IDENTITY_LOW);
		self::$no_group_user_id = self::create_active_user(self::IDENTITY_NONE);

		self::$auth->add_to_group((int) $high_group, self::$high_user_id);
		self::$auth->add_to_group((int) $low_group, self::$low_user_id);
		// register() puts a user in the default group; this one needs no group at all.
		self::$auth->remove_from_group(0, self::$no_group_user_id);
	}

	public static function tearDownAfterClass(): void
	{
		foreach ([self::IDENTITY_HIGH, self::IDENTITY_LOW, self::IDENTITY_NONE] as $identity) {
			self::delete_user_if_exists($identity);
		}

		self::delete_group_if_exists(self::GROUP_HIGH);
		self::delete_group_if_exists(self::GROUP_LOW);
	}

	protected function setUp(): void
	{
		$this->load->model('rest_user_group');
	}

	/** @return array<string, int> Fixture users by label, levels 20, 5 and none. */
	private static function fixture_users(): array
	{
		return [
			'level 20'  => self::$high_user_id,
			'level 5'   => self::$low_user_id,
			'no groups' => self::$no_group_user_id,
		];
	}

	/** @return MGR_Auth A seam with no providers: the legacy fallback alone. */
	private function seam(): MGR_Auth
	{
		return new MGR_Auth();
	}

	public function test_level_returns_the_get_highest_level_integer(): void
	{
		foreach (self::fixture_users() as $label => $user_id) {
			$this->assertSame(
				(int) $this->rest_user_group->get_highest_level($user_id),
				$this->seam()->level($user_id),
				"level() must return get_highest_level() for the {$label} user",
			);
		}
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
			$highest_level = (int) $this->rest_user_group->get_highest_level($user_id);

			foreach ([1, 5, 6, 19, 20, 21] as $required_level) {
				$this->assertSame(
					$highest_level >= $required_level,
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
			$highest_level = (int) $this->rest_user_group->get_highest_level($user_id);

			foreach ([1, 5, 10, 20] as $required_level) {
				foreach ($groups as $group) {
					// What _remap answers today with both axes configured: either one passing grants.
					$expected = $highest_level >= $required_level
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
		$allow_then_deny = new MGR_Auth();
		$allow_then_deny->register_provider(new Auth_test_provider(true));
		$allow_then_deny->register_provider(new Auth_test_provider(false));

		$deny_then_allow = new MGR_Auth();
		$deny_then_allow->register_provider(new Auth_test_provider(false));
		$deny_then_allow->register_provider(new Auth_test_provider(true));

		$this->assertFalse($allow_then_deny->can(self::$high_user_id, 'provider.slug'));
		$this->assertFalse($deny_then_allow->can(self::$high_user_id, 'provider.slug'));
	}

	public function test_an_allow_from_a_provider_grants_without_a_legacy_gate(): void
	{
		$seam = new MGR_Auth();
		$seam->register_provider(new Auth_test_provider(true));

		$this->assertTrue($seam->can(self::$no_group_user_id, 'provider.slug'));
	}

	public function test_abstaining_providers_leave_the_legacy_answer_untouched(): void
	{
		$seam = new MGR_Auth();
		$seam->register_provider(new Auth_test_provider(null, null));
		$seam->register_provider(new Auth_test_provider(null));

		$this->assertSame(
			(bool) $this->rest_user_group->validate_group(self::$high_user_id, self::GROUP_HIGH),
			$seam->can(self::$high_user_id, 'legacy.group_slug', ['group' => self::GROUP_HIGH]),
		);
	}

	public function test_a_slug_with_no_provider_and_no_declared_axis_is_denied(): void
	{
		$this->assertFalse($this->seam()->can(self::$high_user_id, 'undeclared.slug'));
	}

	public function test_the_auth_hook_registers_the_configured_providers_once(): void
	{
		Auth_test_provider::$constructed = 0;

		// The booted run already built its seam with the shipped (empty) config.
		$ci = get_instance();
		$ci->auth = new MGR_Auth();
		$ci->config->set_item('auth_providers', ['Auth_test_provider' => __FILE__]);

		(new MGR_Bootstrap())->auth();

		$this->assertTrue($ci->auth->has_providers(), 'the hook must register the configured provider');

		(new MGR_Bootstrap())->auth();

		$this->assertSame(1, Auth_test_provider::$constructed, 'a second hook run must not build another provider');
	}
}
