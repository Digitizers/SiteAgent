<?php
/**
 * audit_mcp_exposure — `elementor.action_token` (#173).
 *
 * Elementor 4.4.6 can sign a request in with a token issued by
 * mcp.elementor.com. The state is Elementor's own toggle's answer.
 *
 * @package Aura_Worker\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once SA_PLUGIN_DIR . '/includes/tools/class-tool-audit-mcp-exposure.php';

class SA_Action_Token_Fake_Tool extends Aura_Tool_Audit_Mcp_Exposure {
	/** @var array|null what Elementor's toggle answers; null = no such class */
	public $state = null;
	/** @var bool */
	public $throws = false;

	protected function elementor_token_state() {
		if ( $this->throws ) {
			throw new RuntimeException( '/srv/secret/path exploded' );
		}
		return $this->state;
	}
}

final class McpExposureActionTokenTest extends TestCase {

	private SA_Action_Token_Fake_Tool $tool;

	protected function setUp(): void {
		sa_reset_state();
		$GLOBALS['_caps'] = array( 'manage_options' );
		$this->tool       = new SA_Action_Token_Fake_Tool();
	}

	private function token() {
		return $this->tool->execute( array() )['elementor']['action_token'];
	}

	public function test_an_elementor_without_the_sign_in_is_null_through_the_real_seam(): void {
		$tool = new Aura_Tool_Audit_Mcp_Exposure();
		$b    = $tool->execute( array() )['elementor'];
		$this->assertArrayHasKey( 'action_token', $b );
		$this->assertNull( $b['action_token'] );
	}

	public function test_off_with_no_option_row(): void {
		$this->tool->state = array( 'enabled' => false, 'forced_by' => null );
		$this->assertSame( array( 'option_present' => false, 'enabled' => false, 'forced_by' => null ), $this->token() );
	}

	public function test_elementors_answer_wins_over_the_option(): void {
		update_option( 'elementor_mcp_unified_enabled', '1' );
		$this->tool->state = array( 'enabled' => false, 'forced_by' => 'filter' );
		$this->assertSame( array( 'option_present' => true, 'enabled' => false, 'forced_by' => 'filter' ), $this->token() );
		delete_option( 'elementor_mcp_unified_enabled' );
		$this->tool->state = array( 'enabled' => true, 'forced_by' => 'constant' );
		$this->assertSame( array( 'option_present' => false, 'enabled' => true, 'forced_by' => 'constant' ), $this->token() );
	}

	public function test_an_unknown_forced_by_is_not_passed_on(): void {
		$this->tool->state = array( 'enabled' => true, 'forced_by' => 'something-new' );
		$this->assertSame( array( 'option_present' => false, 'enabled' => true, 'forced_by' => null ), $this->token() );
	}

	public function test_a_throw_is_a_fixed_error_here_only(): void {
		$this->tool->throws = true;
		$b                  = $this->tool->execute( array() )['elementor'];
		$this->assertSame( array( 'error' => 'action_token unreadable' ), $b['action_token'] );
		$this->assertArrayNotHasKey( 'error', $b['switch'] );
		$this->assertArrayNotHasKey( 'error', $b['composer'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_real_seam_asks_elementors_toggle(): void {
		eval( 'namespace Elementor\MCP\Composer\Auth; class Unified_Mcp_Toggle { public static function is_enabled(): bool { return true; } public static function get_forced_by(): ?string { return "constant"; } }' );
		$tool = new Aura_Tool_Audit_Mcp_Exposure();
		$this->assertSame(
			array( 'option_present' => false, 'enabled' => true, 'forced_by' => 'constant' ),
			$tool->execute( array() )['elementor']['action_token']
		);
	}

	public function test_it_is_documented(): void {
		$this->assertStringContainsString( 'action_token:', $this->tool->get_returns()['elementor'] );
	}
}
