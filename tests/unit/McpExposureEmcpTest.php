<?php
/**
 * audit_mcp_exposure — the `emcp` block (#170).
 *
 * EMCP Tools 3.23.1 can put other plugins' MCP-public abilities on its own
 * server. The names come from EMCP's own answer, read through seams.
 *
 * @package Aura_Worker\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once SA_PLUGIN_DIR . '/includes/tools/class-tool-audit-mcp-exposure.php';

class SA_Emcp_Fake_Tool extends Aura_Tool_Audit_Mcp_Exposure {
	/** @var string|null */
	public $version = '3.23.1';
	/** @var bool */
	public $has = true;
	/** @var array */
	public $names = array();
	/** @var int */
	public $asked = 0;
	/** @var string|null the seam that throws */
	public $throw_in = null;

	protected function emcp_version() {
		if ( 'version' === $this->throw_in ) {
			throw new RuntimeException( 'version exploded' );
		}
		return $this->version;
	}
	protected function emcp_has_passthrough() {
		return $this->has;
	}
	protected function emcp_passthrough_names() {
		$this->asked++;
		if ( 'names' === $this->throw_in ) {
			throw new RuntimeException( '/srv/secret/path exploded' );
		}
		return $this->names;
	}
}

final class McpExposureEmcpTest extends TestCase {

	private SA_Emcp_Fake_Tool $tool;

	protected function setUp(): void {
		sa_reset_state();
		$this->tool = new SA_Emcp_Fake_Tool();
	}

	private function emcp(): array {
		return $this->tool->execute( array() )['emcp'];
	}

	public function test_the_real_seams_on_a_site_without_emcp(): void {
		$tool = new Aura_Tool_Audit_Mcp_Exposure();
		$this->assertSame( array( 'active' => false, 'version' => '', 'passthrough' => null ), $tool->execute( array() )['emcp'] );
	}

	public function test_an_emcp_without_the_setting_has_null_passthrough(): void {
		$this->tool->version = '3.22.0';
		$this->tool->has     = false;
		$this->assertSame( array( 'active' => true, 'version' => '3.22.0', 'passthrough' => null ), $this->emcp() );
	}

	public function test_off_by_default_and_the_names_are_not_asked_for(): void {
		$this->tool->names = array( 'shop/refund' );
		$this->assertSame( array( 'enabled' => false, 'count' => 0, 'abilities' => array(), 'truncated' => false ), $this->emcp()['passthrough'] );
		$this->assertSame( 0, $this->tool->asked );
	}

	public function test_on_lists_the_names_emcp_answers(): void {
		update_option( 'emcp_tools_mcp_passthrough', '1' );
		$this->tool->names = array( 'shop/refund', 'aura-worker/list-users' );
		$this->assertSame(
			array( 'enabled' => true, 'count' => 2, 'abilities' => array( 'shop/refund', 'aura-worker/list-users' ), 'truncated' => false ),
			$this->emcp()['passthrough']
		);
	}

	public function test_the_list_is_capped_and_the_count_is_not(): void {
		update_option( 'emcp_tools_mcp_passthrough', '1' );
		$this->tool->names = array_map( static function ( $i ) {
			return 'a/n' . $i;
		}, range( 1, Aura_Tool_Audit_Mcp_Exposure::MAX_NAMED + 1 ) );
		$p = $this->emcp()['passthrough'];
		$this->assertSame( Aura_Tool_Audit_Mcp_Exposure::MAX_NAMED + 1, $p['count'] );
		$this->assertCount( Aura_Tool_Audit_Mcp_Exposure::MAX_NAMED, $p['abilities'] );
		$this->assertTrue( $p['truncated'] );
	}

	public function test_a_throwing_name_read_is_a_fixed_error_in_passthrough_only(): void {
		update_option( 'emcp_tools_mcp_passthrough', '1' );
		$this->tool->throw_in = 'names';
		$this->assertSame( array( 'active' => true, 'version' => '3.23.1', 'passthrough' => array( 'error' => 'passthrough unreadable' ) ), $this->emcp() );
	}

	public function test_a_throwing_version_seam_is_an_error_block_and_the_rest_stands(): void {
		$this->tool->throw_in = 'version';
		$result = $this->tool->execute( array() );
		$this->assertSame( array( 'error' => 'version exploded' ), $result['emcp'] );
		$this->assertFalse( $result['novamira']['active'] );
		$this->assertArrayHasKey( 'abilities', $result );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_real_names_seam_asks_emcp_with_the_core_context_as_taken(): void {
		eval( 'class EMCP_Tools_Plugin { public static $taken; public static function passthrough_names( array $taken ): array { self::$taken = $taken; return array( "shop/refund", 7 ); } }' );
		update_option( 'emcp_tools_mcp_passthrough', '1' );
		$tool = new class() extends Aura_Tool_Audit_Mcp_Exposure {
			protected function emcp_version() {
				return '3.23.1';
			}
		};
		$this->assertSame( array( 'shop/refund' ), $tool->execute( array() )['emcp']['passthrough']['abilities'] );
		$this->assertSame( array( 'core/get-site-info', 'core/get-user-info', 'core/get-environment-info' ), EMCP_Tools_Plugin::$taken );
	}
}
