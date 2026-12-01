<?php
/**
 * Aura#788: each tool with a same-sounding sibling says when to use which.
 *
 * An agent picks a tool from its description alone. clear_caches vs Aura's
 * infra purge_cache, backup_plugins vs infra take_backup, get_site_context vs
 * Aura's fleet-wide find_plugin, and scan_security vs the audit_* family were
 * each mistaken for the other; the description must name the sibling.
 *
 * @package Aura_Worker\Tests
 */

use PHPUnit\Framework\TestCase;

final class ToolSiblingDescriptionsTest extends TestCase {

	private static function description( string $name ): string {
		sa_reset_state();
		$tool = ( new Aura_Worker_Tools() )->get_tool( $name );
		self::assertInstanceOf( Aura_Tool_Base::class, $tool, $name );
		return $tool->get_description();
	}

	public static function siblingProvider(): array {
		return array(
			'clear_caches'     => array( 'clear_caches', array( 'purge_cache' ) ),
			'backup_plugins'   => array( 'backup_plugins', array( 'take_backup' ) ),
			'get_site_context' => array( 'get_site_context', array( 'find_plugin' ) ),
			'scan_security'    => array(
				'scan_security',
				array( 'audit_admin_accounts', 'audit_agent_code', 'audit_cron', 'audit_mcp_exposure', 'audit_public_backups', 'audit_rules' ),
			),
		);
	}

	/**
	 * @dataProvider siblingProvider
	 */
	public function test_the_description_names_its_sibling( string $name, array $siblings ): void {
		$desc = self::description( $name );
		foreach ( $siblings as $sibling ) {
			$this->assertStringContainsString( $sibling, $desc, "$name must name $sibling" );
		}
	}

	public function test_scan_security_names_every_shipped_audit_tool(): void {
		// A new audit_* tool must be added to scan_security's map too.
		$desc  = self::description( 'scan_security' );
		$files = glob( SA_PLUGIN_DIR . '/includes/tools/class-tool-audit-*.php' );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$name = 'audit_' . str_replace( '-', '_', basename( $file, '.php' ) );
			$name = str_replace( 'audit_class_tool_audit_', 'audit_', $name );
			$this->assertStringContainsString( $name, $desc, basename( $file ) );
		}
	}
}
