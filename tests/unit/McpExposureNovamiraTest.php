<?php
/**
 * audit_mcp_exposure — the `novamira` block and the Elementor enable-tool flag (2.27.0).
 *
 * Novamira 2.x vendors its own adapter, so it never shows up in `servers`; its
 * site-local approvals, read mode and its takeover of the adapter default-server
 * route are read through protected seams the fake below states as properties.
 *
 * @package Aura_Worker\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once SA_PLUGIN_DIR . '/includes/tools/class-tool-audit-mcp-exposure.php';

class SA_Novamira_Fake_Tool extends Aura_Tool_Audit_Mcp_Exposure {
	/** @var array */
	public $nm_env = array( 'active' => false, 'version' => '', 'pro_version' => '' );
	/** @var array|null what Novamira\Confirmations\settings() answers; null = module not loaded */
	public $nm_settings = null;
	/** @var bool */
	public $nm_history = false;
	/** @var array|null what Novamira\ReadMode\status() answers */
	public $nm_read_mode = null;
	/** @var bool */
	public $nm_reorders = false;
	/** @var array<string,mixed> what Novamira\Confirmations\ability_policy() answers, by ability */
	public $nm_policies = array();
	/** @var array */
	public $server_list = array();
	/** @var string[] seams that throw */
	public $throw_in = array();

	private function maybe_throw( $seam ) {
		if ( in_array( $seam, $this->throw_in, true ) ) {
			throw new RuntimeException( $seam . ' exploded' );
		}
	}
	protected function servers() {
		$this->maybe_throw( 'servers' );
		return $this->server_list;
	}
	protected function novamira_env() {
		$this->maybe_throw( 'env' );
		return $this->nm_env;
	}
	protected function novamira_settings() {
		$this->maybe_throw( 'settings' );
		return $this->nm_settings;
	}
	protected function novamira_history_on() {
		return $this->nm_history;
	}
	protected function novamira_read_mode_status() {
		$this->maybe_throw( 'read_mode' );
		return $this->nm_read_mode;
	}
	protected function novamira_reorders_default_route() {
		return $this->nm_reorders;
	}
	protected function novamira_ability_policy( $name ) {
		$this->maybe_throw( 'policy:' . $name );
		return $this->nm_policies[ $name ] ?? null;
	}
}

final class McpExposureNovamiraTest extends TestCase {

	private SA_Novamira_Fake_Tool $tool;

	protected function setUp(): void {
		sa_reset_state();
		$this->tool = new SA_Novamira_Fake_Tool();
	}

	private function novamira(): array {
		return $this->tool->execute( array() )['novamira'];
	}

	private function active( ?array $settings = null ): void {
		$this->tool->nm_env      = array( 'active' => true, 'version' => '2.0.0', 'pro_version' => '2.0.0' );
		$this->tool->nm_settings = $settings;
	}

	private function default_server( $names, bool $truncated = false ): array {
		return array(
			'id'                   => 'mcp-adapter-default-server',
			'route'                => '/mcp/mcp-adapter-default-server',
			'tool_count'           => is_array( $names ) ? count( $names ) : null,
			'tool_names'           => $names,
			'tool_names_truncated' => is_array( $names ) ? $truncated : null,
		);
	}

	// --- Novamira absent --------------------------------------------------------

	public function test_absent_novamira_is_inactive_with_nothing_read(): void {
		$this->assertSame(
			array(
				'active'                     => false,
				'version'                    => '',
				'pro_version'                => '',
				'approvals'                  => null,
				'read_mode'                  => array( 'enabled' => null ),
				'default_server_route_owner' => null,
				'readonly_conflicts'         => null,
			),
			$this->novamira()
		);
	}

	public function test_absent_novamira_with_a_stock_default_server_is_owned_by_the_adapter(): void {
		$this->tool->server_list = array( $this->default_server( array() ) );
		$this->assertSame( 'adapter', $this->novamira()['default_server_route_owner'] );
	}

	public function test_the_default_server_is_recognised_by_its_route_alone(): void {
		$this->tool->server_list = array( array( 'id' => 'renamed', 'route' => '/mcp/mcp-adapter-default-server', 'tool_count' => 0 ) );
		$this->assertSame( 'adapter', $this->novamira()['default_server_route_owner'] );
	}

	public function test_the_real_seams_on_a_site_without_novamira(): void {
		// No NOVAMIRA_VERSION, no Novamira functions, no rest_endpoints filter.
		$b = ( new Aura_Tool_Audit_Mcp_Exposure() )->execute( array() )['novamira'];
		$this->assertFalse( $b['active'] );
		$this->assertNull( $b['approvals'] );
		$this->assertNull( $b['default_server_route_owner'] );
	}

	// --- approvals --------------------------------------------------------------

	public function test_active_without_the_confirmations_module_has_null_approvals(): void {
		$this->active( null );
		$b = $this->novamira();
		$this->assertTrue( $b['active'] );
		$this->assertSame( '2.0.0', $b['version'] );
		$this->assertSame( '2.0.0', $b['pro_version'] );
		$this->assertNull( $b['approvals'] );
	}

	public function test_each_cutoff_maps_to_novamiras_level(): void {
		foreach ( array( 5 => 'most', 8 => 'big', 10 => 'almost_none', 7 => null ) as $cutoff => $level ) {
			$this->active( array( 'cutoff' => $cutoff, 'generation' => 'g', 'hold_emails' => true, 'skip_approvals' => false, 'level_chosen' => true ) );
			$a = $this->novamira()['approvals'];
			$this->assertSame( $cutoff, $a['cutoff'], (string) $cutoff );
			$this->assertSame( $level, $a['level'], (string) $cutoff );
		}
	}

	public function test_skip_approvals_and_history_are_reported(): void {
		$this->active( array( 'cutoff' => 8, 'hold_emails' => false, 'skip_approvals' => true ) );
		$this->tool->nm_history = true;
		$this->assertSame(
			array(
				'cutoff'         => 8,
				'level'          => 'big',
				'skip_approvals' => true,
				'hold_emails'    => false,
				'history_on'     => true,
			),
			$this->novamira()['approvals']
		);

		$this->tool->nm_history = false;
		$this->assertFalse( $this->novamira()['approvals']['history_on'] );
	}

	public function test_a_throwing_settings_read_is_a_fixed_error_in_approvals_only(): void {
		$this->active( array( 'cutoff' => 8 ) );
		$this->tool->throw_in = array( 'settings' );
		$b = $this->novamira();
		$this->assertSame( array( 'error' => 'approvals unreadable' ), $b['approvals'] );
		$this->assertTrue( $b['active'] );
	}

	// --- read mode --------------------------------------------------------------

	public function test_read_mode_maps_on_off_and_unreadable_conservatively(): void {
		$this->active();
		foreach ( array( 'on' => true, 'off' => false, 'unreadable' => null, 'weird' => null ) as $state => $want ) {
			$this->tool->nm_read_mode = array( 'state' => $state, 'active' => true );
			$this->assertSame( array( 'enabled' => $want ), $this->novamira()['read_mode'], $state );
		}
		$this->tool->nm_read_mode = null;
		$this->assertSame( array( 'enabled' => null ), $this->novamira()['read_mode'] );
	}

	public function test_a_throwing_read_mode_status_is_a_fixed_error(): void {
		$this->active();
		$this->tool->throw_in = array( 'read_mode' );
		$this->assertSame( array( 'error' => 'read_mode unreadable' ), $this->novamira()['read_mode'] );
	}

	// --- default_server_route_owner --------------------------------------------

	public function test_novamira_owns_the_route_when_active_and_its_reorder_is_hooked(): void {
		$this->active();
		$this->tool->nm_reorders = true;
		$this->tool->server_list = array( $this->default_server( array() ) );
		$this->assertSame( 'novamira', $this->novamira()['default_server_route_owner'] );
	}

	public function test_active_novamira_without_the_reorder_leaves_the_adapter_owner(): void {
		$this->active();
		$this->tool->server_list = array( $this->default_server( array() ) );
		$this->assertSame( 'adapter', $this->novamira()['default_server_route_owner'] );
	}

	public function test_a_hooked_reorder_without_novamira_active_is_not_novamiras(): void {
		$this->tool->nm_reorders = true;
		$this->assertNull( $this->novamira()['default_server_route_owner'] );
	}

	public function test_the_real_reorder_seam_reads_the_rest_endpoints_filter(): void {
		$probe = new class() extends Aura_Tool_Audit_Mcp_Exposure {
			public function reorders() {
				return $this->novamira_reorders_default_route();
			}
		};
		$this->assertFalse( $probe->reorders() );
		add_filter( 'rest_endpoints', 'novamira_prioritize_legacy_mcp_endpoint', PHP_INT_MAX );
		$this->assertTrue( $probe->reorders() );
	}

	// --- readonly_conflicts (#170) ----------------------------------------------

	private function ability( string $name, array $annotations, bool $throws = false ) {
		return new class( $name, $annotations, $throws ) {
			private $name;
			private $annotations;
			private $throws;
			public function __construct( $name, $annotations, $throws ) {
				$this->name        = $name;
				$this->annotations = $annotations;
				$this->throws      = $throws;
			}
			public function get_name() {
				return $this->name;
			}
			public function get_meta() {
				if ( $this->throws ) {
					throw new RuntimeException( '/srv/secret/path exploded' );
				}
				return array( 'annotations' => $this->annotations );
			}
		};
	}

	public function test_only_an_explicit_contradiction_is_a_conflict_with_novamiras_own_answer(): void {
		$this->active();
		$GLOBALS['_abilities']   = array(
			$this->ability( 'shop/refund', array( 'readonly' => false, 'readOnlyHint' => true ) ),
			$this->ability( 'shop/asked', array( 'readonly' => false, 'readOnlyHint' => true ) ),
			$this->ability( 'shop/plain-write', array( 'readonly' => false ) ),
			$this->ability( 'shop/honest-write', array( 'readonly' => false, 'readOnlyHint' => false ) ),
			$this->ability( 'shop/read', array( 'readonly' => true, 'readOnlyHint' => true ) ),
			$this->ability( 'shop/hint-only', array( 'readOnlyHint' => true ) ),
			$this->ability( 'shop/loose', array( 'readonly' => 0, 'readOnlyHint' => 1 ) ),
		);
		$this->tool->nm_policies = array(
			'shop/refund' => array( 'confirm' => 'never' ),
			'shop/asked'  => array( 'confirm' => 'always' ),
		);
		$this->assertSame(
			array(
				'count'     => 2,
				'abilities' => array(
					array( 'name' => 'shop/refund', 'confirm' => 'never' ),
					array( 'name' => 'shop/asked', 'confirm' => 'always' ),
				),
				'truncated' => false,
			),
			$this->novamira()['readonly_conflicts']
		);
	}

	public function test_an_unreadable_policy_leaves_that_ability_unknown_not_the_list(): void {
		$this->active();
		$conflict                = array( 'readonly' => false, 'readOnlyHint' => true );
		$GLOBALS['_abilities']   = array( $this->ability( 'a/x', $conflict ), $this->ability( 'a/y', $conflict ), $this->ability( 'a/z', $conflict ) );
		$this->tool->throw_in    = array( 'policy:a/x' );
		$this->tool->nm_policies = array( 'a/y' => array( 'confirm' => 'something-new' ), 'a/z' => array( 'confirm' => 'above' ) );
		$this->assertSame( array( null, null, 'above' ), array_column( $this->novamira()['readonly_conflicts']['abilities'], 'confirm' ) );
	}

	public function test_conflicts_are_counted_past_the_name_cap(): void {
		$this->active();
		$over = Aura_Tool_Audit_Mcp_Exposure::MAX_NAMED + 5;
		for ( $i = 0; $i < $over; $i++ ) {
			$GLOBALS['_abilities'][] = $this->ability( 'a/n' . $i, array( 'readonly' => false, 'readOnlyHint' => true ) );
		}
		$c = $this->novamira()['readonly_conflicts'];
		$this->assertSame( $over, $c['count'] );
		$this->assertCount( Aura_Tool_Audit_Mcp_Exposure::MAX_NAMED, $c['abilities'] );
		$this->assertTrue( $c['truncated'] );
	}

	public function test_a_scan_that_stops_at_the_ability_cap_says_so(): void {
		$this->active();
		for ( $i = 0; $i <= Aura_Tool_Audit_Mcp_Exposure::MAX_ABILITIES; $i++ ) {
			$GLOBALS['_abilities'][] = $this->ability( 'a/n' . $i, array( 'readonly' => true ) );
		}
		$this->assertSame( array( 'count' => 0, 'abilities' => array(), 'truncated' => true ), $this->novamira()['readonly_conflicts'] );
	}

	public function test_a_throwing_ability_is_a_fixed_error_in_conflicts_only(): void {
		$this->active( array( 'cutoff' => 8 ) );
		$GLOBALS['_abilities'] = array( $this->ability( 'a/x', array(), true ) );
		$b = $this->novamira();
		$this->assertSame( array( 'error' => 'readonly_conflicts unreadable' ), $b['readonly_conflicts'] );
		$this->assertSame( 'big', $b['approvals']['level'] );
	}

	public function test_inactive_novamira_does_not_scan_for_conflicts(): void {
		$GLOBALS['_abilities'] = array( $this->ability( 'a/x', array( 'readonly' => false, 'readOnlyHint' => true ) ) );
		$this->assertNull( $this->novamira()['readonly_conflicts'] );
	}

	// --- isolation --------------------------------------------------------------

	public function test_a_throwing_env_seam_is_an_error_block_and_the_rest_of_the_audit_stands(): void {
		$this->tool->throw_in    = array( 'env' );
		$this->tool->server_list = array( array( 'id' => 'angie', 'route' => '/mcp/angie', 'tool_count' => 4 ) );
		$result = $this->tool->execute( array() );
		$this->assertSame( array( 'error' => 'env exploded' ), $result['novamira'] );
		$this->assertSame( 'angie', $result['servers'][0]['id'] );
		$this->assertTrue( $result['angie']['mcp_server_present'] );
		$this->assertArrayHasKey( 'abilities', $result );
		$this->assertArrayHasKey( 'elementor', $result );
	}

	public function test_failed_server_discovery_leaves_the_owner_unknown(): void {
		$this->tool->throw_in = array( 'servers' );
		$b = $this->novamira();
		$this->assertFalse( $b['active'] );
		$this->assertNull( $b['default_server_route_owner'] );
	}

	// --- elementor.enable_tool_on_default_server --------------------------------

	public function test_enable_tool_listed_on_the_default_server_is_true(): void {
		$this->tool->server_list = array( $this->default_server( array( 'elementor-enable-elementor-abilities' ) ) );
		$this->assertTrue( $this->tool->execute( array() )['elementor']['enable_tool_on_default_server'] );

		$this->tool->server_list = array( $this->default_server( array( 'x', 'elementor/enable-elementor-abilities' ) ) );
		$this->assertTrue( $this->tool->execute( array() )['elementor']['enable_tool_on_default_server'] );
	}

	public function test_enable_tool_absent_from_a_full_list_is_false(): void {
		$this->tool->server_list = array( $this->default_server( array( 'core-get-site-info' ) ) );
		$this->assertFalse( $this->tool->execute( array() )['elementor']['enable_tool_on_default_server'] );
	}

	public function test_enable_tool_is_null_when_unknowable(): void {
		// No default server at all.
		$this->tool->server_list = array( array( 'id' => 'angie', 'route' => '/mcp/angie', 'tool_count' => 4 ) );
		$this->assertNull( $this->tool->execute( array() )['elementor']['enable_tool_on_default_server'] );
		// Its tool list could not be read.
		$this->tool->server_list = array( $this->default_server( null ) );
		$this->assertNull( $this->tool->execute( array() )['elementor']['enable_tool_on_default_server'] );
		// A capped list without a match proves nothing about the rest.
		$this->tool->server_list = array( $this->default_server( array( 'a' ), true ) );
		$this->assertNull( $this->tool->execute( array() )['elementor']['enable_tool_on_default_server'] );
		// Discovery failed.
		$this->tool->throw_in = array( 'servers' );
		$this->assertNull( $this->tool->execute( array() )['elementor']['enable_tool_on_default_server'] );
	}

	// --- tool_names on the stock default server ---------------------------------

	public function test_tool_names_read_keys_or_object_names_strings_only_and_capped(): void {
		$named = new class() {
			public function getName() {
				return 'from-object';
			}
		};
		$this->assertSame(
			array( 'keyed', 'from-object', 'from-array' ),
			Aura_Tool_Audit_Mcp_Exposure::tool_names_from( array( 'keyed' => 1, 0 => $named, 1 => array( 'name' => 'from-array' ), 2 => 42, 3 => array( 'name' => 7 ) ) )
		);

		$many = array();
		for ( $i = 0; $i < 80; $i++ ) {
			$many[ 't' . $i ] = true;
		}
		$this->assertCount( Aura_Tool_Audit_Mcp_Exposure::DEFAULT_SERVER_NAMES_CAP, Aura_Tool_Audit_Mcp_Exposure::tool_names_from( $many ) );
	}

	public function test_server_tools_uses_the_same_call_path_as_the_count(): void {
		$server = new class() {
			public function get_tools(): array {
				return array( 'elementor-enable-elementor-abilities' => new stdClass() );
			}
		};
		$this->assertSame( 1, Aura_Tool_Audit_Mcp_Exposure::server_tool_count( $server ) );
		$this->assertSame( array( 'elementor-enable-elementor-abilities' ), Aura_Tool_Audit_Mcp_Exposure::tool_names_from( Aura_Tool_Audit_Mcp_Exposure::server_tools( $server ) ) );
		$this->assertNull( Aura_Tool_Audit_Mcp_Exposure::server_tools( new stdClass() ) );
	}

	public function test_only_the_default_server_is_recognised_as_such(): void {
		$this->assertTrue( Aura_Tool_Audit_Mcp_Exposure::is_default_server( array( 'id' => 'mcp-adapter-default-server', 'route' => '' ) ) );
		$this->assertFalse( Aura_Tool_Audit_Mcp_Exposure::is_default_server( array( 'id' => 'angie', 'route' => '/mcp/angie' ) ) );
	}
}
