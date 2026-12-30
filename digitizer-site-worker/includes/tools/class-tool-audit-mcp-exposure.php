<?php
/**
 * MCP Tool: audit_mcp_exposure
 *
 * Read-only inventory of the site's *other* agent doors.
 *
 * WordPress's Abilities API is a site-wide registry: `wp_register_ability()`
 * publishes to the site, not to a server. Any MCP server installed alongside
 * SiteAgent can therefore enumerate that registry and serve whatever it finds,
 * over a transport the Aura gateway never sees — no approval queue, no audit,
 * no fleet visibility. Elementor's Angie 1.1.12 ships exactly such a server at
 * `/mcp/angie`, and its `execute-ability` proxy runs any third-party ability by
 * name.
 *
 * An operator cannot learn this from anywhere else: the other server registers
 * its own routes and reads the shared registry silently. This tool reports what
 * is there so the fleet rollup can flag the sites that have a second door and
 * how much is behind it.
 *
 * Facts, not verdicts — the same contract as the other audit tools. "A second
 * MCP server exists" and "N mutating abilities are exposed by the type rule"
 * are checkable statements. "This site is compromised" is not, and a plugin's
 * abilities being reachable may be exactly what its author intended.
 *
 * @package Aura_Worker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aura_Tool_Audit_Mcp_Exposure extends Aura_Tool_Base {

	/** Hard cap on inventoried abilities. */
	const MAX_ABILITIES = 500;

	/** Hard cap on named exposed-mutating abilities in the response. */
	const MAX_NAMED = 100;

	/**
	 * Where the adapter version lives, most authoritative first. The official
	 * WordPress MCP Adapter publishes the first; the second is the name a
	 * bundled copy may use.
	 *
	 * @var string[]
	 */
	const VERSION_CONSTANTS = array( 'WP_MCP_ADAPTER_VERSION', 'WP_MCP_VERSION' );

	/** Every list the `elementor` block returns is capped at this many rows (spec §3). */
	const ELEMENTOR_LIST_CAP = 50;

	/** `edit_posts` users inspected for the app-password context, at most. */
	const ELEMENTOR_CONTEXT_CAP = 200;

	/** Page size of the context enumeration. */
	const ELEMENTOR_CONTEXT_PAGE = 50;

	/** Every string the block returns is clipped to this many characters. */
	const ELEMENTOR_STRING_MAX = 200;

	/** "Used recently" horizon for the context counts, in days. */
	const ELEMENTOR_RECENT_DAYS = 30;

	/**
	 * Raw serialized usermeta length considered parse-safe. MUST equal
	 * Aura_Tool_Audit_Admin_Accounts::MAX_APP_PASSWORD_BYTES (a test pins it):
	 * one bound for one kind of row, whichever tool reads it.
	 */
	const MAX_APP_PASSWORD_BYTES = 262144; // 256 KB.

	const ELEMENTOR_PASSWORD_PREFIX = 'Elementor MCP';
	const ELEMENTOR_SERVER_ID       = 'elementor-mcp-server';
	const ELEMENTOR_CONSENT_META    = 'elementor_mcp_consent';
	const ELEMENTOR_MODULE_CLASS    = '\\Elementor\\Modules\\Mcp\\Module';

	/**
	 * The kill switch Elementor 4.3.0-beta3 put in front of the
	 * `/elementor/mcp` token door. `Server_Bootstrap::register_server()`
	 * returns early unless `McpSettingsController::is_enabled()`, which is
	 * FALSE when this option is absent — a 4.3 upgrade no longer opens a token
	 * door by itself. The option is read, never the class: the class may not
	 * be loaded on this request, and on an older Elementor there is no such
	 * option and no such door, where "absent ⇒ off" is honest too.
	 */
	const ELEMENTOR_SWITCH_OPTION = 'elementor_mcp_enabled';

	/**
	 * Elementor 4.4.6 (elementor-mcp-composer 1.0.25): whether a bearer "action
	 * token" issued by mcp.elementor.com signs a request in on the adapter's
	 * default server, as the WordPress user who connected that Elementor account.
	 */
	const ELEMENTOR_TOKEN_CLASS  = '\\Elementor\\MCP\\Composer\\Auth\\Unified_Mcp_Toggle';
	const ELEMENTOR_TOKEN_OPTION = 'elementor_mcp_unified_enabled';

	/**
	 * The WP MCP adapter. WHICH vendored copy answers this name is autoload
	 * order, not version: Elementor declares `WP\MCP\` through the Jetpack
	 * autoloader and a co-installed plugin may prepend its own resolver for
	 * the same namespace. The copy that resolves here is the one this site
	 * runs.
	 */
	const ELEMENTOR_ADAPTER_CLASS = '\\WP\\MCP\\Core\\McpAdapter';

	/** The elementor-mcp-composer package that owns `/elementor/mcp`. */
	const ELEMENTOR_COMPOSER_CLASS = '\\Elementor\\MCP\\Composer\\Mcp\\Server_Bootstrap';

	/** The WP MCP adapter's stock default server: its id, and the route it registers. */
	const DEFAULT_SERVER_ID    = 'mcp-adapter-default-server';
	const DEFAULT_SERVER_ROUTE = '/mcp/mcp-adapter-default-server';

	/** Tool names reported for the default server, at most. */
	const DEFAULT_SERVER_NAMES_CAP = 50;

	/**
	 * The one tool Elementor 4.4 (elementor-mcp-composer) / Angie 1.1.20 list on
	 * the default server while the `elementor_mcp_enabled` switch is off: the
	 * ability name, and the MCP tool name the adapter sanitises it to.
	 */
	const ELEMENTOR_ENABLE_TOOL_NAMES = array( 'elementor/enable-elementor-abilities', 'elementor-enable-elementor-abilities' );

	/**
	 * Novamira 2.x's approval levels (includes/confirmations/bootstrap.php
	 * `LEVELS`), used only when its own level_of() is not callable. A cutoff
	 * that is none of these is a number saved before levels existed: level null.
	 */
	const NOVAMIRA_LEVELS = array(
		'most'        => 5,
		'big'         => 8,
		'almost_none' => 10,
	);

	/** Novamira's `rest_endpoints` callback that moves its legacy alias in front of the adapter's default-server route. */
	const NOVAMIRA_ROUTE_FILTER = 'novamira_prioritize_legacy_mcp_endpoint';

	/** EMCP Tools' option: '1' puts other plugins' MCP-public abilities on its own server (3.23.1). */
	const EMCP_PASSTHROUGH_OPTION = 'emcp_tools_mcp_passthrough';

	/** Core abilities EMCP's server always lists, so it never counts them as passed through (its CORE_CONTEXT). */
	const EMCP_CORE_CONTEXT = array( 'core/get-site-info', 'core/get-user-info', 'core/get-environment-info' );

	/** The answers Novamira's ability_policy() gives for `confirm`. */
	const NOVAMIRA_CONFIRMS = array( 'never', 'unchecked', 'above', 'always' );

	/** The composer.json this tool will decode, at most. Bigger is not read. */
	const ELEMENTOR_COMPOSER_JSON_MAX = 65536;

	/**
	 * What a manifest read that RAISED is reported as. Never the raised
	 * message: a site that converts warnings to exceptions (Whoops, which
	 * Bedrock ships; any hardening plugin calling set_error_handler) turns an
	 * open_basedir or permission warning into a Throwable whose message
	 * carries the ABSOLUTE path, and subtree_error() would publish it —
	 * defeating abspath_relative() on the one subtree that touches the
	 * filesystem.
	 */
	const MANIFEST_UNREADABLE = 'composer.json unreadable';

	public function get_name() {
		return 'audit_mcp_exposure';
	}

	public function get_description() {
		return 'Read-only audit of OTHER agent doors on this site: whether the WordPress Abilities API and an MCP adapter are active, which MCP servers besides SiteAgent are registered (id and route), and how many registered abilities a co-installed server would be able to reach — split by whether they mutate — plus Elementor\'s, Novamira 2.x\'s and EMCP Tools\' own doors (Novamira: its site-local AI approvals level, read mode, whether it takes over the adapter default-server route, and which abilities it treats as reads although they declare readonly: false; EMCP: which other plugins\' abilities it passes through its own server). Reports facts (server present, ability counts, exposure rule outcome), never a verdict. Makes no changes.';
	}

	public function get_parameters() {
		return array();
	}

	public function get_returns() {
		return array(
			'abilities_api_active' => 'bool — whether wp_get_abilities() exists on this site',
			'mcp_adapter'          => 'object — { active, version }; version is read from WP_MCP_ADAPTER_VERSION (the official adapter) with WP_MCP_VERSION as a fallback for bundled copies',
			'servers'              => 'array — { id, route, tool_count } for every MCP server registered on this site. The stock adapter default server (id mcp-adapter-default-server or route /mcp/mcp-adapter-default-server) also carries tool_names (2.27.0: its first 50 tool names, strings only, null when its tool list could not be read) and tool_names_truncated (bool, null when unreadable)',
			'angie'                => 'object — { active, version, mcp_server_present } (the known second door; absence of Angie does not mean absence of a second server)',
			'abilities'            => 'object — { total, discoverable_by_type_rule, discoverable_and_mutating, discoverable_mutating_names }. These count abilities that PASS the discovery rule co-installed servers apply (no meta.mcp.type, or "tool") — a property of the abilities, NOT proof that anything currently serves them. Reachability additionally requires a server that resolves targets from the site-wide registry; a server with an explicit tool list reaches only what it lists. Read together with `servers`: with none registered, these counts describe a door that does not exist yet.',
			'coverage'             => 'object — { total_seen, returned, truncated, cap } bounded-coverage contract',
			'elementor'            => 'object — Elementor >= 4.3\'s official MCP door (2.15.0; switch/adapter/composer: 2.19.0). { installed, version, mcp_module: { class_present, active, abilities_registered, server_id }, consent: [{ user_id, login, allowed, timestamp }], consent_unproven: [user_id], consent_truncated, app_passwords: { elementor: [{ user_id, login, name, created, last_used, last_ip }], elementor_entries_truncated, elementor_unproven: [user_id], candidates_read, elementor_truncated, other: { users_checked, count, recently_used, unproven: [user_id] } }, coverage: { users_total, users_checked, truncated, cap }, governor: { active } when the 2.16.0 door governor did not initialise (no Elementor MCP module on this site), else { active: true, epoch, seam: ok|unavailable|unchecked, door: open|closed, held_count, log_unacked, log_ungoverned_30d, unobserved_30d, hook_missed_30d, unknown_ability_30d, proxy_refused_30d, queue_full, log_full: { since, refused } | null } — the door log and hold queue this site\'s own governor is keeping, so the fleet rollup can flag a full log, a full hold queue, or a seam that never verified without polling /status. The `_30d` fields are rolling 24h×30 hourly-bucket sums, int, or null when that count could not be read; `log_ungoverned_30d` counts refusals the door log itself could not record; `proxy_refused_30d` (2.19.1) counts AUTHENTICATED non-browser callers (an Application Password or any bearer identity — an agent) refused at Elementor\'s cookie proxy (elementor/v1/mcp-proxy) — both methods, reads included. Anonymous requests are refused with the same 403 but are NOT counted (no write for unauthenticated traffic), so this is a count of agents turned away, never the total number of refusals. }, switch: { option_present, enabled } — the kill switch Elementor 4.3.0-beta3 put in front of the `/elementor/mcp` token door: the `elementor_mcp_enabled` OPTION (never the class, which may not be loaded on this request), ABSENT ⇒ enabled:false, which is how McpSettingsController::is_enabled() answers at composer 1.0.13; a value that IS there is reported by its PHP truthiness, so a hypothetical upstream that read a stored "no"/"off" as off would make this over-report an open door, never under-report one — so a 4.3 upgrade no longer opens a token door by itself and an older Elementor with no such option reads as off, which it is; `option_present` tells those two sites apart, and the switch closes THAT door only (the 27 abilities stay registered, the adapter default server stands up, and elementor/v1/mcp-proxy never consults it), adapter: { class_present, version, path } — the WP MCP adapter copy that actually RESOLVES here (0.6.1 at beta3): which copy that is is autoload order, not version, since a co-installed plugin may prepend its own resolver for `WP\\MCP\\`; version is the class constant VERSION, null when absent or not a string, composer: { class_present, version, path } — the elementor-mcp-composer copy that owns /elementor/mcp, its version read from the package\'s own composer.json two directories above the class file (the only file this tool reads directly, bounded: one file, at most 64 KB; missing, oversized, non-JSON or a non-string version ⇒ version:null with the copy still reported). Both `path`s are the class file relative to ABSPATH — the basename alone when it lies outside it — so no absolute server path leaves the audit, in a `path` or in an { error }. Nothing is instantiated and nothing is written, though letting the autoloader answer can load a vendored class FILE on a request that otherwise would not have. }. consent rows and Elementor-named Application Passwords are found across ALL users (two bounded usermeta queries, 50 rows each); every other Application Password of edit_posts users is counted (200 users). No usermeta value over 256 KB is decoded — such a row is listed in the subtree\'s *_unproven. A scan that failed is { error } in its place (mcp_module / consent / app_passwords.elementor / app_passwords.other / coverage / governor / switch / action_token / adapter / composer), never an empty list. Requires manage_options; every subtree is { error: \'manage_options required\' } otherwise. enable_tool_on_default_server (2.27.0): true when the stock adapter default server lists elementor/enable-elementor-abilities (either spelling: the ability name or the adapter-sanitised elementor-enable-elementor-abilities) — the one tool Elementor 4.4 / Angie 1.1.20 put there while the switch is off, which lets an agent turn the switch on after asking the user; false when that server\'s full tool list lacks it; null when there is no default server, its tool list was unreadable or truncated without a match, or the caller lacks manage_options. action_token: null when this Elementor has no such sign-in (added in 4.4.6), else { option_present, enabled: bool, forced_by: constant | filter | null } — whether a short-lived token issued by mcp.elementor.com signs a request in on the adapter default server as the WordPress user who connected that Elementor account; no Application Password is involved, so app_passwords does not show it. enabled is Elementor\'s own answer (constant, then the elementor_mcp_unified_enabled option, then a filter; off when none is set), and forced_by says what overrides the option; { error } when that read threw. Shape: Digitizers/Aura docs/superpowers/specs/2026-09-02-elementor-mcp-door-detection-design.md §3; the governor block: docs/superpowers/specs/2026-09-02-elementor-door-governance-design.md.',
			'novamira'             => 'object (2.27.0) — Novamira 2.x, which vendors its own MCP adapter (so its servers never appear in `servers`). { active (NOVAMIRA_VERSION defined), version (string, \'\' when absent), pro_version (NOVAMIRA_PRO_VERSION, \'\' when absent), approvals: null when Novamira is inactive or its confirmations module is not loaded, else { cutoff: int (attention level 0–10 from which a call waits for a person; Novamira\'s default 8), level: most (5) | big (8) | almost_none (10) | null for a cutoff saved before levels existed, skip_approvals: bool, hold_emails: bool, history_on: bool (the AI change journal) } — read through Novamira\'s own settings()/level_of()/history_is_on(), never its option directly; { error } when those threw, read_mode: { enabled: true|false|null } from Novamira\'s read-mode status() — null when inactive, the module is absent, or the state is unreadable (which Novamira itself enforces as on); { error } when it threw, default_server_route_owner: novamira when Novamira is active and its rest_endpoints reorder (novamira_prioritize_legacy_mcp_endpoint) is hooked, so a client of /mcp/mcp-adapter-default-server talks to Novamira; adapter when the stock default server is registered and Novamira does not reorder; else null, readonly_conflicts: { count, abilities: [{ name, confirm }], truncated } — abilities that declare readonly:false AND readOnlyHint:true; Novamira lets readOnlyHint win, so unless something else decides, it runs them with no rating and no approval. confirm is what Novamira\'s own ability_policy() answers for that ability: never | unchecked (both run at once) | above (asks from the approval level) | always, null when it cannot be read. count is every conflict among the first 500 abilities, at most 100 are listed, truncated says either cap was hit. null when Novamira is inactive or there is no Abilities API; { error } when the scan threw }. Not gated on manage_options (site configuration, no user data). Any other throw makes the whole block { error }; the rest of the audit is unaffected.',
			'emcp'                 => 'object — EMCP Tools. { active (EMCP_TOOLS_VERSION defined), version (string, \'\' when absent), passthrough: null when EMCP is inactive or has no such setting (added in 3.23.1), else { enabled: bool, count, abilities: [name], truncated } — the setting that puts OTHER plugins\' MCP-public abilities on EMCP\'s own server, and the names EMCP itself answers for it (its disabled list already removed), at most 100 listed; { error } when that read threw }. With enabled:false the list is empty: nothing is passed through. Not gated on manage_options. Any other throw makes the whole block { error }.',
		);
	}

	/**
	 * Read-only: never mutates the site.
	 */
	public function get_annotations() {
		return array(
			'read_only'         => true,
			'destructive'       => false,
			'requires_approval' => false,
			'supports_preview'  => false,
		);
	}

	public function execute( $params ) {
		$abilities_active = function_exists( 'wp_get_abilities' );

		// Server discovery is read ONCE, here, and a throw in it never leaves
		// execute(): the adapter's get_servers() (or one server's accessor)
		// exploding used to fail the whole tool before `elementor` was even
		// built, so the isolation elementor_state() promises for its module
		// subtree was unreachable exactly when it was needed (Codex round-8
		// P2). Every reader of the list gets the same answer in its own place:
		// `servers` and `angie` become { error }, and elementor_state() turns
		// the same throw into its `mcp_module` error while keeping the
		// installed/version facts it read on its own.
		try {
			$servers = $this->servers();
		} catch ( \Throwable $e ) {
			$servers = $e;
		}
		$discovery_failed = $servers instanceof \Throwable;

		// The ability scan is the other registry read outside the block, and it
		// ran AFTER the block was built: a third-party ability whose get_meta()
		// or get_name() throws discarded the whole audit — installation facts,
		// per-subtree errors and all (Codex round-9 P2, same class as round 8).
		// Every top-level key execute() returns is now isolated: nothing a
		// single plugin does can suppress what the rest of the audit read.
		try {
			$exposure = $this->ability_exposure( $abilities_active );
		} catch ( \Throwable $e ) {
			$exposure = array(
				'abilities' => $this->subtree_error( $e ),
				'coverage'  => $this->subtree_error( $e ),
			);
		}

		return array(
			'abilities_api_active' => $abilities_active,
			'mcp_adapter'          => $this->adapter_state(),
			'servers'              => $discovery_failed ? $this->subtree_error( $servers ) : $servers,
			'angie'                => $discovery_failed ? $this->subtree_error( $servers ) : $this->angie_state( $servers ),
			'elementor'            => $this->elementor_state( $servers ),
			'novamira'             => $this->novamira_block( $servers ),
			'emcp'                 => $this->emcp_block(),
		) + $exposure;
	}

	/**
	 * The `emcp` block, isolated like every other top-level key.
	 *
	 * @return array
	 */
	protected function emcp_block() {
		try {
			return $this->emcp_state();
		} catch ( \Throwable $e ) {
			return $this->subtree_error( $e );
		}
	}

	/**
	 * EMCP Tools: whether it is here, and which other plugins' abilities its
	 * "Include other plugins' MCP tools" setting puts on its own server. Without
	 * this the only trace of the setting is that server's `tool_count` growing.
	 *
	 * @return array { active, version, passthrough }
	 */
	protected function emcp_state() {
		$version = $this->emcp_version();

		$passthrough = null;
		if ( null !== $version ) {
			try {
				$passthrough = $this->emcp_passthrough();
			} catch ( \Throwable $e ) {
				// A fixed literal: a third-party throw's text is not ours to publish.
				$passthrough = array( 'error' => 'passthrough unreadable' );
			}
		}

		return array(
			'active'      => null !== $version,
			'version'     => null === $version ? '' : $this->clip( $version ),
			'passthrough' => $passthrough,
		);
	}

	/**
	 * EMCP Tools' version, or null when it is not active. A seam: a suite cannot
	 * define and then undefine EMCP_TOOLS_VERSION.
	 *
	 * @return string|null
	 */
	protected function emcp_version() {
		return defined( 'EMCP_TOOLS_VERSION' ) ? (string) constant( 'EMCP_TOOLS_VERSION' ) : null;
	}

	/**
	 * The pass-through subtree, or null on an EMCP without the setting.
	 *
	 * @return array|null { enabled, count, abilities, truncated }
	 */
	protected function emcp_passthrough() {
		if ( ! $this->emcp_has_passthrough() ) {
			return null;
		}
		$enabled = '1' === (string) get_option( static::EMCP_PASSTHROUGH_OPTION, '0' );
		$names   = $enabled ? $this->emcp_passthrough_names() : array();
		return array(
			'enabled'   => $enabled,
			'count'     => count( $names ),
			'abilities' => array_map( array( $this, 'clip' ), array_slice( $names, 0, static::MAX_NAMED ) ),
			'truncated' => count( $names ) > static::MAX_NAMED,
		);
	}

	/**
	 * Whether this EMCP has the pass-through setting. A seam.
	 *
	 * Asked of EMCP_Tools_Plugin, which loads its pass-through class on demand:
	 * that class is not loaded on a request that never built EMCP's server.
	 *
	 * @return bool
	 */
	protected function emcp_has_passthrough() {
		return is_callable( array( 'EMCP_Tools_Plugin', 'passthrough_names' ) );
	}

	/**
	 * The names EMCP itself answers, so its own rules (public marking, excluded
	 * namespaces, disabled list) are never re-implemented here. The core context
	 * abilities are passed as already listed, as EMCP's own Tools screen does.
	 * A seam.
	 *
	 * @return string[]
	 */
	protected function emcp_passthrough_names() {
		$names = call_user_func( array( 'EMCP_Tools_Plugin', 'passthrough_names' ), static::EMCP_CORE_CONTEXT );
		if ( ! is_array( $names ) ) {
			throw new \UnexpectedValueException( 'passthrough_names() did not return a list' );
		}
		return array_values( array_filter( $names, 'is_string' ) );
	}

	/**
	 * The `novamira` block, isolated like every other top-level key: a throw
	 * anywhere in it is `{ error }` in its place, never a failed audit.
	 *
	 * @param array|\Throwable $servers From servers(), read once by execute().
	 * @return array
	 */
	protected function novamira_block( $servers ) {
		try {
			return $this->novamira_state( $servers );
		} catch ( \Throwable $e ) {
			return $this->subtree_error( $e );
		}
	}

	/**
	 * Novamira 2.x (and Pro): whether it is here, what its site-local AI
	 * approvals are set to, whether read mode is on, and who answers the
	 * adapter's default-server route. Read-only, every read behind a seam.
	 *
	 * Novamira vendors its own adapter under `Novamira\Vendor\WP\MCP`, so its
	 * servers never appear in `servers` (which reads the stock adapter) — this
	 * block is where it shows up. Its `rest_endpoints` filter
	 * (includes/mcp-mirror-server.php) moves Novamira's own handler to the front
	 * of `/mcp/mcp-adapter-default-server`, so a client of that URL talks to
	 * Novamira, not to the stock server listed in `servers`.
	 *
	 * @param array|\Throwable $servers From servers().
	 * @return array { active, version, pro_version, approvals, read_mode, default_server_route_owner, readonly_conflicts }
	 */
	protected function novamira_state( $servers ) {
		$env    = $this->novamira_env();
		$active = ! empty( $env['active'] );

		$approvals = null;
		$read_mode = array( 'enabled' => null );
		$conflicts = null;
		if ( $active ) {
			try {
				$conflicts = $this->novamira_readonly_conflicts();
			} catch ( \Throwable $e ) {
				$conflicts = array( 'error' => 'readonly_conflicts unreadable' );
			}
			try {
				$approvals = $this->novamira_approvals();
			} catch ( \Throwable $e ) {
				// A fixed literal: a third-party throw's text is not ours to publish.
				$approvals = array( 'error' => 'approvals unreadable' );
			}
			try {
				$read_mode = array( 'enabled' => static::read_mode_enabled( $this->novamira_read_mode_status() ) );
			} catch ( \Throwable $e ) {
				$read_mode = array( 'error' => 'read_mode unreadable' );
			}
		}

		$owner = null;
		if ( $active && $this->novamira_reorders_default_route() ) {
			$owner = 'novamira';
		} elseif ( is_array( $servers ) ) {
			foreach ( $servers as $entry ) {
				if ( is_array( $entry ) && self::is_default_server( $entry ) ) {
					$owner = 'adapter';
					break;
				}
			}
		}

		return array(
			'active'                     => $active,
			'version'                    => isset( $env['version'] ) ? $this->clip( $env['version'] ) : '',
			'pro_version'                => isset( $env['pro_version'] ) ? $this->clip( $env['pro_version'] ) : '',
			'approvals'                  => $approvals,
			'read_mode'                  => $read_mode,
			'default_server_route_owner' => $owner,
			'readonly_conflicts'         => $conflicts,
		);
	}

	/**
	 * Abilities that declare `readonly: false` and `readOnlyHint: true`.
	 *
	 * Novamira's ability_is_readonly() lets readOnlyHint win
	 * (includes/confirmations/policies.php), so such an ability runs with no
	 * rating and no approval although it declares itself mutating. A choice in
	 * its Abilities Hub, or a policy of its own, can still make it ask, which is
	 * why each one carries what Novamira itself answers for it.
	 *
	 * @return array|null { count, abilities: [{ name, confirm }], truncated }, null without an Abilities API.
	 */
	protected function novamira_readonly_conflicts() {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return null;
		}
		$count     = 0;
		$inspected = 0;
		$listed    = array();
		$truncated = false;
		foreach ( (array) wp_get_abilities() as $ability ) {
			if ( $inspected >= static::MAX_ABILITIES ) {
				$truncated = true;
				break;
			}
			$inspected++;
			if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_meta' ) || ! method_exists( $ability, 'get_name' ) ) {
				continue;
			}
			$meta        = $ability->get_meta();
			$annotations = is_array( $meta ) && isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
			// Both explicit: an ability that never declared `readonly` contradicts nothing.
			if ( ! isset( $annotations['readonly'], $annotations['readOnlyHint'] )
				|| false !== $annotations['readonly'] || true !== $annotations['readOnlyHint'] ) {
				continue;
			}
			$count++;
			if ( count( $listed ) >= static::MAX_NAMED ) {
				$truncated = true;
				continue;
			}
			$name     = (string) $ability->get_name();
			$listed[] = array(
				'name'    => $this->clip( $name ),
				'confirm' => $this->novamira_confirm_of( $name ),
			);
		}
		return array(
			'count'     => $count,
			'abilities' => $listed,
			'truncated' => $truncated,
		);
	}

	/**
	 * How Novamira would treat a call to this ability, or null when it does not
	 * say. One unreadable policy leaves that ability unknown, never the list.
	 *
	 * @param string $name Ability name.
	 * @return string|null
	 */
	protected function novamira_confirm_of( $name ) {
		try {
			$policy = $this->novamira_ability_policy( $name );
		} catch ( \Throwable $e ) {
			return null;
		}
		$confirm = is_array( $policy ) && isset( $policy['confirm'] ) ? $policy['confirm'] : null;
		return in_array( $confirm, static::NOVAMIRA_CONFIRMS, true ) ? $confirm : null;
	}

	/**
	 * `Novamira\Confirmations\ability_policy()`, or null when it is not defined.
	 * A seam.
	 *
	 * @param string $name Ability name.
	 * @return array|null
	 */
	protected function novamira_ability_policy( $name ) {
		$fn = 'Novamira\\Confirmations\\ability_policy';
		if ( ! function_exists( $fn ) ) {
			return null;
		}
		$policy = call_user_func( $fn, $name );
		return is_array( $policy ) ? $policy : null;
	}

	/**
	 * Novamira's presence and versions. A seam: a suite cannot define and then
	 * undefine NOVAMIRA_VERSION.
	 *
	 * @return array { active, version, pro_version }
	 */
	protected function novamira_env() {
		return array(
			'active'      => defined( 'NOVAMIRA_VERSION' ),
			'version'     => defined( 'NOVAMIRA_VERSION' ) ? (string) constant( 'NOVAMIRA_VERSION' ) : '',
			'pro_version' => defined( 'NOVAMIRA_PRO_VERSION' ) ? (string) constant( 'NOVAMIRA_PRO_VERSION' ) : '',
		);
	}

	/**
	 * The approvals subtree, or null when Novamira's confirmations module is
	 * not loaded. Built from Novamira's OWN settings() (its defaults, its
	 * validation) — never a second reading of its option.
	 *
	 * @return array|null { cutoff, level, skip_approvals, hold_emails, history_on }
	 */
	protected function novamira_approvals() {
		$settings = $this->novamira_settings();
		if ( ! is_array( $settings ) ) {
			return null;
		}
		$cutoff = isset( $settings['cutoff'] ) && is_int( $settings['cutoff'] ) ? $settings['cutoff'] : null;
		return array(
			'cutoff'         => $cutoff,
			'level'          => null === $cutoff ? null : $this->novamira_level_of( $cutoff ),
			'skip_approvals' => isset( $settings['skip_approvals'] ) && true === $settings['skip_approvals'],
			'hold_emails'    => isset( $settings['hold_emails'] ) && true === $settings['hold_emails'],
			'history_on'     => $this->novamira_history_on(),
		);
	}

	/**
	 * `Novamira\Confirmations\settings()`, or null when it is not defined. A seam.
	 *
	 * @return array|null
	 */
	protected function novamira_settings() {
		$fn = 'Novamira\\Confirmations\\settings';
		if ( ! function_exists( $fn ) ) {
			return null;
		}
		$settings = call_user_func( $fn );
		return is_array( $settings ) ? $settings : null;
	}

	/**
	 * The level a cutoff stands for: Novamira's own level_of() when callable,
	 * else the same LEVELS map. A seam.
	 *
	 * @param int $cutoff Attention cutoff.
	 * @return string|null
	 */
	protected function novamira_level_of( $cutoff ) {
		$fn = 'Novamira\\Confirmations\\level_of';
		if ( function_exists( $fn ) ) {
			$level = call_user_func( $fn, (int) $cutoff );
			return is_string( $level ) ? $level : null;
		}
		$level = array_search( (int) $cutoff, static::NOVAMIRA_LEVELS, true );
		return is_string( $level ) ? $level : null;
	}

	/**
	 * Whether Novamira's AI change history (the journal) is on — its own
	 * history_is_on(). A seam.
	 *
	 * @return bool
	 */
	protected function novamira_history_on() {
		$fn = 'Novamira\\Confirmations\\history_is_on';
		if ( function_exists( $fn ) ) {
			return (bool) call_user_func( $fn );
		}
		return function_exists( 'Novamira\\Journal\\hold_mail' );
	}

	/**
	 * `Novamira\ReadMode\status()`, or null when it is not defined. A seam.
	 *
	 * @return array|null
	 */
	protected function novamira_read_mode_status() {
		$fn = 'Novamira\\ReadMode\\status';
		if ( ! function_exists( $fn ) ) {
			return null;
		}
		$status = call_user_func( $fn );
		return is_array( $status ) ? $status : null;
	}

	/**
	 * Read mode from Novamira's status(): its `state` is 'on' | 'off' |
	 * 'unreadable'. Only 'on' and 'off' are answered; 'unreadable' (which
	 * Novamira itself enforces as ON), an unknown state or no status at all is
	 * null — unknown, never a guess.
	 *
	 * @param mixed $status From novamira_read_mode_status().
	 * @return bool|null
	 */
	public static function read_mode_enabled( $status ) {
		if ( ! is_array( $status ) || ! isset( $status['state'] ) ) {
			return null;
		}
		if ( 'on' === $status['state'] ) {
			return true;
		}
		if ( 'off' === $status['state'] ) {
			return false;
		}
		return null;
	}

	/**
	 * Whether Novamira's `rest_endpoints` reorder is hooked AND would act. A seam.
	 *
	 * The filter returns the endpoints unchanged unless `novamira_is_enabled()`
	 * (novamira/includes/mcp-mirror-server.php:32), so a hooked filter on a site
	 * where Novamira is switched off does not take the route. When that function
	 * is absent the hook alone is the answer, as before.
	 *
	 * @return bool
	 */
	protected function novamira_reorders_default_route() {
		if ( false === has_filter( 'rest_endpoints', static::NOVAMIRA_ROUTE_FILTER ) ) {
			return false;
		}
		if ( function_exists( 'novamira_is_enabled' ) ) {
			try {
				return (bool) novamira_is_enabled();
			} catch ( \Throwable $e ) {
				return true;
			}
		}
		return true;
	}

	/**
	 * Whether an MCP adapter is loaded, and which version.
	 *
	 * @return array
	 */
	protected function adapter_state() {
		// The official WordPress MCP Adapter publishes WP_MCP_ADAPTER_VERSION;
		// WP_MCP_VERSION is the name a bundled copy may use. Checking only the
		// latter reported `active: true` with an empty version on the very sites
		// most likely to have a second door — a field that is present but blank
		// reads as "unknown", which is worse than the answer being available.
		$values = array();
		foreach ( self::VERSION_CONSTANTS as $constant ) {
			if ( defined( $constant ) ) {
				$values[ $constant ] = constant( $constant );
			}
		}

		return array(
			'active'  => class_exists( '\\WP\\MCP\\Core\\McpAdapter' ),
			'version' => self::pick_version( $values ),
		);
	}

	/**
	 * The adapter version, given whichever constants are defined.
	 *
	 * Split from the constant lookup so both branches are reachable in a test:
	 * a suite cannot define a constant for one case and undefine it for the
	 * next, and mirroring the precedence in the test instead would be testing
	 * the mirror.
	 *
	 * @param array $values Map of constant name => value, for those defined.
	 * @return string
	 */
	public static function pick_version( array $values ) {
		foreach ( self::VERSION_CONSTANTS as $constant ) {
			if ( isset( $values[ $constant ] ) && '' !== (string) $values[ $constant ] ) {
				return (string) $values[ $constant ];
			}
		}
		return '';
	}

	/**
	 * Every MCP server registered through the adapter, by id and route.
	 *
	 * Read from the adapter's registry rather than by probing for known plugins:
	 * Angie's is the server that exists today, but the exposure belongs to the
	 * shared registry, and the next plugin to create a server inherits it. A
	 * hardcoded Angie check would report a clean site.
	 *
	 * SiteAgent's own tools ride the `aura/mcp` REST interface rather than the
	 * Abilities API, so nothing here is ours to exclude — every entry is a door
	 * other than the gateway's.
	 *
	 * @return array
	 */
	protected function servers() {
		if ( ! class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) ) {
			return array();
		}

		$adapter = \WP\MCP\Core\McpAdapter::instance();
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'get_servers' ) ) {
			return array();
		}

		$servers = array();
		foreach ( (array) $adapter->get_servers() as $id => $server ) {
			$route = '';
			$count = null;
			$tools = null;
			if ( is_object( $server ) ) {
				if ( method_exists( $server, 'get_server_route_namespace' ) && method_exists( $server, 'get_server_route' ) ) {
					$route = '/' . trim( (string) $server->get_server_route_namespace(), '/' )
						. '/' . trim( (string) $server->get_server_route(), '/' );
				}
				$tools = self::server_tools( $server );
				$count = is_array( $tools ) ? count( $tools ) : null;
			}
			$entry = array(
				'id'         => is_string( $id ) ? $id : '',
				'route'      => $route,
				// A server's OWN tool count. Deliberately not presented as "how
				// much it can reach": a server whose tools resolve targets from
				// the site-wide registry (Angie's execute-ability does) reaches
				// far more than it lists, and one with an explicit list reaches
				// only what is on it. The ability counts below answer that.
				'tool_count' => $count,
			);
			// The stock default server alone also names its tools (2.27.0): it is
			// the route Elementor 4.4's enable tool and Novamira 2.x's legacy
			// alias both land on, and a name is what tells those apart.
			if ( self::is_default_server( $entry ) ) {
				$entry['tool_names']           = is_array( $tools ) ? self::tool_names_from( $tools ) : null;
				$entry['tool_names_truncated'] = is_array( $tools ) ? count( $tools ) > static::DEFAULT_SERVER_NAMES_CAP : null;
			}
			$servers[] = $entry;
		}

		return $servers;
	}

	/**
	 * A server's own tool count, or null when it cannot be read.
	 *
	 * MCP adapter 0.7.x (bundled with Elementor 4.4.0) changed
	 * `McpServer::get_tools()` to require the exact protocol schema; calling
	 * it bare threw ArgumentCountError and blanked every section that reads
	 * the server list. A 0.7 server is asked under the newest schema its
	 * library supports. Anything that still fails is "unknown" (null), never a
	 * fatal for the whole audit.
	 *
	 * @param mixed $server An adapter server.
	 * @return int|null
	 */
	public static function server_tool_count( $server ) {
		$tools = self::server_tools( $server );
		return is_array( $tools ) ? count( $tools ) : null;
	}

	/**
	 * A server's own tool list, or null when it cannot be read — the
	 * version-aware call server_tool_count() counts and tool_names_from()
	 * names. One call path, so the two can never disagree about which
	 * adapter generation they asked.
	 *
	 * @param mixed $server An adapter server.
	 * @return array|null
	 */
	public static function server_tools( $server ) {
		if ( ! is_object( $server ) || ! method_exists( $server, 'get_tools' ) ) {
			return null;
		}
		try {
			$method = new ReflectionMethod( $server, 'get_tools' );
			if ( 0 === $method->getNumberOfRequiredParameters() ) {
				$tools = $server->get_tools();
			} elseif ( 1 === $method->getNumberOfRequiredParameters() && class_exists( '\\WP\\McpSchema\\Schemas' ) ) {
				$versions = (array) \WP\McpSchema\Schemas::supportedVersions();
				if ( empty( $versions ) ) {
					return null;
				}
				$tools = $server->get_tools( \WP\McpSchema\Schemas::create()->forVersion( (string) end( $versions ) ) );
			} else {
				return null;
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_array( $tools ) ? $tools : null;
	}

	/**
	 * Whether a servers() entry is the adapter's stock default server — by id,
	 * or by the route it always registers.
	 *
	 * @param array $entry A servers() entry.
	 * @return bool
	 */
	public static function is_default_server( array $entry ) {
		return ( isset( $entry['id'] ) && static::DEFAULT_SERVER_ID === $entry['id'] )
			|| ( isset( $entry['route'] ) && static::DEFAULT_SERVER_ROUTE === $entry['route'] );
	}

	/**
	 * Tool names from a server's tool list, strings only, capped at
	 * DEFAULT_SERVER_NAMES_CAP and clipped like every other string here.
	 *
	 * Adapter 0.7.x keys the list by tool name; older copies may hand back a
	 * list of objects, so a non-string key falls back to the tool's own
	 * getName()/get_name(), or an array's `name`. Anything else is skipped,
	 * never guessed.
	 *
	 * @param array $tools From server_tools().
	 * @return string[]
	 */
	public static function tool_names_from( array $tools ) {
		$names = array();
		foreach ( $tools as $key => $tool ) {
			if ( count( $names ) >= static::DEFAULT_SERVER_NAMES_CAP ) {
				break;
			}
			$name = null;
			if ( is_string( $key ) && '' !== $key ) {
				$name = $key;
			} elseif ( is_object( $tool ) && method_exists( $tool, 'getName' ) ) {
				try {
					$name = $tool->getName();
				} catch ( \Throwable $e ) {
					$name = null;
				}
			} elseif ( is_object( $tool ) && method_exists( $tool, 'get_name' ) ) {
				try {
					$name = $tool->get_name();
				} catch ( \Throwable $e ) {
					$name = null;
				}
			} elseif ( is_array( $tool ) && isset( $tool['name'] ) ) {
				$name = $tool['name'];
			}
			if ( is_string( $name ) && '' !== $name ) {
				$names[] = self::clip_fallback( $name );
			}
		}
		return $names;
	}

	/**
	 * Whether the stock default server lists Elementor's enable tool — the one
	 * tool Elementor 4.4 (composer) / Angie 1.1.20 put there while the
	 * `elementor_mcp_enabled` switch is off. null when there is no default
	 * server, or its tool list could not be read. The adapter sanitises `/`
	 * to `-` in a tool name, so both spellings count.
	 *
	 * @param array|\Throwable $servers From servers().
	 * @return bool|null
	 */
	public static function enable_tool_on_default_server( $servers ) {
		if ( ! is_array( $servers ) ) {
			return null;
		}
		foreach ( $servers as $entry ) {
			if ( ! is_array( $entry ) || ! self::is_default_server( $entry ) ) {
				continue;
			}
			if ( ! isset( $entry['tool_names'] ) || ! is_array( $entry['tool_names'] ) ) {
				return null;
			}
			foreach ( $entry['tool_names'] as $name ) {
				if ( in_array( $name, static::ELEMENTOR_ENABLE_TOOL_NAMES, true ) ) {
					return true;
				}
			}
			// Absent from a capped list proves nothing about the rest of it.
			return empty( $entry['tool_names_truncated'] ) ? false : null;
		}
		return null;
	}

	/**
	 * The known second door, named because operators ask about it by name.
	 *
	 * `mcp_server_present` is the honest part: Angie being active is not the
	 * same as Angie exposing an MCP server, and the module can be off.
	 *
	 * @param array $servers From servers(), read once by execute().
	 * @return array
	 */
	protected function angie_state( array $servers ) {
		$active = defined( 'ANGIE_VERSION' ) || class_exists( '\\Angie\\Plugin' );
		$server = false;
		foreach ( $servers as $entry ) {
			if ( isset( $entry['id'] ) && 'angie' === $entry['id'] ) {
				$server = true;
				break;
			}
		}

		return array(
			'active'             => $active,
			'version'            => defined( 'ANGIE_VERSION' ) ? (string) ANGIE_VERSION : '',
			'mcp_server_present' => $server,
		);
	}

	/**
	 * Clip a string to the block's per-string bound.
	 *
	 * @param mixed $s Value.
	 * @return string
	 */
	protected function clip( $s ) {
		$s = (string) $s;
		// WordPress polyfills mb_substr() (wp-includes/compat.php) when the
		// mbstring extension is absent, so this branch is the normal one.
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, 0, static::ELEMENTOR_STRING_MAX );
		}
		return static::clip_fallback( $s );
	}

	/**
	 * Character-aware clip without mbstring: a byte substr() can cut a
	 * multibyte character in half and hand JSON encoding invalid UTF-8.
	 * A value that is not valid UTF-8 to begin with is reported as nothing
	 * rather than as bytes the response cannot carry.
	 *
	 * @param string $s Value.
	 * @return string
	 */
	public static function clip_fallback( $s ) {
		$s = (string) $s;
		if ( preg_match( '/^.{0,' . (int) static::ELEMENTOR_STRING_MAX . '}/us', $s, $m ) ) {
			return $m[0];
		}
		return '';
	}

	/**
	 * The error subtree for a scan that threw.
	 *
	 * @param \Throwable $e The throw.
	 * @return array { error }
	 */
	protected function subtree_error( $e ) {
		$msg = $e->getMessage();
		return array( 'error' => $this->clip( '' === $msg ? get_class( $e ) : $msg ) );
	}

	/**
	 * Clears `$wpdb->last_error` before a statement this class is about to
	 * judge by it, guarded so a foreign `$wpdb` lacking the property cannot
	 * fatal.
	 *
	 * @param mixed $wpdb A wpdb-like object.
	 * @return void
	 */
	private static function clear_last_error( $wpdb ) {
		if ( is_object( $wpdb ) && property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
	}

	/**
	 * Whether a `get_results()` call failed: not-an-array (a database or
	 * driver outage never reaching a result set), OR an array with
	 * `last_error` set. `get_results()` answers its CLEARED `$last_result` —
	 * an empty array — when the statement itself fails, so an array alone is
	 * never proof of success; only `last_error`, read right after the same
	 * call, tells a broken table apart from a clean "no rows" (Codex round-2
	 * P2).
	 *
	 * @param mixed $wpdb A wpdb-like object.
	 * @param mixed $rows Whatever `get_results()` returned.
	 * @return bool
	 */
	private static function results_failed( $wpdb, $rows ) {
		if ( ! is_array( $rows ) ) {
			return true;
		}
		return is_object( $wpdb ) && isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error;
	}

	/**
	 * Elementor's presence and module state, read from the live site.
	 * A seam: tests override it, since a suite cannot define-then-undefine
	 * ELEMENTOR_VERSION or unload a class.
	 *
	 * `installed` and `version` are decided from the installed-plugin
	 * INVENTORY, not only from runtime signals: a deactivated Elementor loads
	 * neither ELEMENTOR_VERSION nor `\Elementor\Plugin`, yet remains on disk
	 * with its consent/password rows still meaningful (Codex round-1 P2).
	 * `class_present` / `active` stay runtime-only — they answer whether the
	 * MCP module itself is live, which a plugin on disk but deactivated is
	 * not.
	 *
	 * @return array { installed, version, class_present, active }
	 */
	protected function elementor_env() {
		$class         = static::ELEMENTOR_MODULE_CLASS;
		$class_present = class_exists( $class );
		$active        = null;
		if ( $class_present && is_callable( array( $class, 'is_active' ) ) ) {
			$active = (bool) call_user_func( array( $class, 'is_active' ) );
		}

		$header          = $this->elementor_plugin_header();
		$header_version  = is_array( $header ) && isset( $header['Version'] ) && is_string( $header['Version'] ) && '' !== $header['Version']
			? $header['Version']
			: null;

		return array(
			'installed'     => defined( 'ELEMENTOR_VERSION' ) || class_exists( '\\Elementor\\Plugin' ) || is_array( $header ),
			'version'       => defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : $header_version,
			'class_present' => $class_present,
			'active'        => $active,
		);
	}

	/**
	 * The installed-plugin inventory's header for Elementor's own file, or
	 * null when it is absent or unreadable. A seam — tests override it.
	 *
	 * Reads `get_plugins()`, the same core inventory function
	 * `Aura_Worker_Updater::get_migration_registry()` uses to detect
	 * Elementor, following its precedent for loading it
	 * (`includes/class-aura-worker-updater.php`, ~line 1224). Unlike that
	 * caller this does NOT use `is_plugin_active()`: a deactivated plugin
	 * remaining ON DISK is exactly the case this seam exists to still report.
	 * A missing admin include, or a non-array/missing entry, degrades to
	 * "not in inventory" rather than a fatal — this is a read-only audit
	 * tool that must never break a site's report over an environment quirk.
	 *
	 * @return array|null
	 */
	protected function elementor_plugin_header() {
		if ( ! defined( 'ABSPATH' ) ) {
			return null;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			return null;
		}
		$plugins = get_plugins();
		if ( ! is_array( $plugins ) || ! isset( $plugins['elementor/elementor.php'] ) || ! is_array( $plugins['elementor/elementor.php'] ) ) {
			return null;
		}
		return $plugins['elementor/elementor.php'];
	}

	/**
	 * The raw `elementor_mcp_enabled` value, or $absent — the caller's own
	 * identity-only sentinel, a fresh object no stored value can equal
	 * (Codex rounds 14–15 on #125; the same device as
	 * Aura_Worker_Snapshots::snapshot_option()) — when the option ROW is not
	 * there. A stored null is a value: present, and off. A seam — tests
	 * override it, since a suite cannot write the option row of a plugin it
	 * does not have.
	 *
	 * Multisite: the current blog's option, like every other read this block
	 * makes.
	 *
	 * Limit (Codex round-16 on #125, not taken): a third plugin hooking
	 * `default_option_elementor_mcp_enabled` makes a row-less site answer that
	 * plugin's default instead of $absent, so `option_present` reads true —
	 * and `enabled` reads what Elementor's own is_enabled() would then read,
	 * which is the field a consumer acts on. Reading the row directly would
	 * add a raw query and a cache bypass to a read-only audit for a case no
	 * shipped plugin produces.
	 *
	 * @param object $absent The sentinel to answer for an absent row.
	 * @return mixed
	 */
	protected function elementor_switch_option( $absent ) {
		return get_option( static::ELEMENTOR_SWITCH_OPTION, $absent );
	}

	/**
	 * Whether a class resolves on this request. Asked WITHOUT the autoloader
	 * first — a class already loaded is the strongest answer there is — and
	 * then ONCE with it: this audit runs late in a REST request, where the
	 * plugins that vendor these classes have already registered their
	 * resolvers, and autoloading a registered class is what any other request
	 * would do. Nothing is instantiated. A seam: a suite can neither load nor
	 * unload a vendored class.
	 *
	 * @param string $fqcn Fully-qualified class name.
	 * @return bool
	 */
	protected function class_present( $fqcn ) {
		return $this->class_declared( $fqcn, false ) || $this->class_declared( $fqcn, true );
	}

	/**
	 * One `class_exists()` lookup — the primitive `class_present()` asks
	 * twice, and the seam a test overrides to pin WHICH lookup happens when.
	 *
	 * Letting the autoloader answer can cause a vendored class FILE to be
	 * loaded (and, through the Jetpack autoloader, that package's version
	 * resolution to run) on a request that otherwise would not have. That is
	 * still read-only — nothing is instantiated and nothing is written — but
	 * it is not "no code runs", and the tool says so rather than implying it.
	 *
	 * @param string $fqcn     Fully-qualified class name.
	 * @param bool   $autoload Let registered autoloaders answer.
	 * @return bool
	 */
	protected function class_declared( $fqcn, $autoload ) {
		return class_exists( $fqcn, (bool) $autoload );
	}

	/**
	 * The file a class was declared in, or null when the class is absent or
	 * has no file of its own (an internal or `eval`'d class). A seam.
	 *
	 * @param string $fqcn Fully-qualified class name.
	 * @return string|null
	 */
	protected function class_file( $fqcn ) {
		if ( ! $this->class_present( $fqcn ) ) {
			return null;
		}
		$ref  = new \ReflectionClass( $fqcn );
		$file = $ref->getFileName();
		return is_string( $file ) && '' !== $file ? $file : null;
	}

	/**
	 * One class constant, or null when the class or the constant is absent.
	 * A seam.
	 *
	 * @param string $fqcn Fully-qualified class name.
	 * @param string $name Constant name.
	 * @return mixed
	 */
	protected function class_constant( $fqcn, $name ) {
		if ( ! $this->class_present( $fqcn ) ) {
			return null;
		}
		$ref = new \ReflectionClass( $fqcn );
		if ( ! $ref->hasConstant( $name ) ) {
			return null;
		}
		return $ref->getConstant( $name );
	}

	/**
	 * A bounded JSON file, decoded to an array, or null when it is missing,
	 * not a file, not readable, larger than ELEMENTOR_COMPOSER_JSON_MAX, empty
	 * or not a JSON object. The only file this tool reads DIRECTLY: a package
	 * manifest whose `version` names the copy that resolved. (Elementor's own
	 * plugin header still comes off disk through core's `get_plugins()`
	 * inventory in elementor_plugin_header().) A seam.
	 *
	 * Every filesystem call sits inside the try, and ANY throw out of it
	 * becomes MANIFEST_UNREADABLE — a fixed string, with no `previous` to
	 * carry the original. On a site whose error handler converts warnings to
	 * exceptions, an open_basedir or permission warning names the ABSOLUTE
	 * path, and that message must never become this subtree's { error }: the
	 * audit publishes ABSPATH-relative paths or nothing at all.
	 *
	 * @param string $path Absolute path.
	 * @return array|null
	 * @throws \RuntimeException MANIFEST_UNREADABLE when a filesystem call raised.
	 */
	protected function read_small_json( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return null;
		}
		try {
			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				return null;
			}
			$size = filesize( $path );
			if ( ! is_int( $size ) || $size <= 0 || $size > static::ELEMENTOR_COMPOSER_JSON_MAX ) {
				return null;
			}
			// The bound is enforced DURING the read as well (Codex round-8 on
			// #125): the stat above is a pre-check a concurrent plugin update can
			// race, so at most MAX+1 bytes are ever read, and MAX+1 means "over".
			$raw = file_get_contents( $path, false, null, 0, static::ELEMENTOR_COMPOSER_JSON_MAX + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A bounded local package manifest, never a URL.
			if ( is_string( $raw ) && strlen( $raw ) > static::ELEMENTOR_COMPOSER_JSON_MAX ) {
				return null;
			}
		} catch ( \Throwable $e ) {
			throw new \RuntimeException( esc_html( static::MANIFEST_UNREADABLE ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is escaped; it is a fixed literal that never carries the throw it replaces.
		}
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Names of every registered ability, or null when the Abilities API is absent.
	 *
	 * @return string[]|null
	 */
	protected function elementor_ability_names() {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return null;
		}
		$names = array();
		foreach ( (array) wp_get_abilities() as $ability ) {
			if ( is_object( $ability ) && method_exists( $ability, 'get_name' ) ) {
				$names[] = (string) $ability->get_name();
			}
		}
		return $names;
	}

	/**
	 * The module subtree from its inputs — pure, so tests reach every branch.
	 *
	 * @param array      $env           From elementor_env().
	 * @param array|null $ability_names From elementor_ability_names().
	 * @param array      $servers       From servers().
	 * @return array { class_present, active, abilities_registered, server_id }
	 */
	public static function elementor_module_from( array $env, $ability_names, array $servers ) {
		$class_present = ! empty( $env['class_present'] );
		// Same rule elementor_state() applies to the outer `installed`: the class
		// cannot exist without Elementor, so either signal counts. A server_id is
		// attributed to Elementor only when Elementor is believed present at all —
		// otherwise a same-named server registered by something else would be
		// misreported as Elementor's own door.
		$installed = ! empty( $env['installed'] ) || $class_present;
		// class absent ⇒ active null, whatever was read: the gate belongs to the class.
		$active = $class_present && array_key_exists( 'active', $env ) && is_bool( $env['active'] ) ? $env['active'] : null;
		$count  = null;
		if ( is_array( $ability_names ) ) {
			$count = 0;
			foreach ( $ability_names as $name ) {
				if ( is_string( $name ) && 0 === strpos( $name, 'elementor/' ) ) {
					++$count;
				}
			}
		}
		$server_id = null;
		if ( $installed ) {
			foreach ( $servers as $entry ) {
				if ( isset( $entry['id'] ) && static::ELEMENTOR_SERVER_ID === $entry['id'] ) {
					$server_id = static::ELEMENTOR_SERVER_ID;
					break;
				}
			}
		}
		return array(
			'class_present'        => $class_present,
			'active'               => $active,
			'abilities_registered' => $count,
			'server_id'            => $server_id,
		);
	}

	/**
	 * Storage → bool for a consent's `allowed`: Elementor writes a bool; a
	 * legacy or hand-edited row may hold 1 / '1'. Nothing else is consent.
	 *
	 * @param mixed $v Stored value.
	 * @return bool
	 */
	public static function as_bool( $v ) {
		return true === $v || 1 === $v || '1' === $v;
	}

	/**
	 * A user's login for the block. A seam — used where a row carries no
	 * login of its own (no JOIN available) and one must be looked up.
	 *
	 * @param int $uid User id.
	 * @return string|null
	 */
	protected function user_login( $uid ) {
		$u = get_userdata( (int) $uid );
		return is_object( $u ) && isset( $u->user_login ) && '' !== (string) $u->user_login ? (string) $u->user_login : null;
	}

	/**
	 * Login for a row already carrying one (the consent query's JOIN) —
	 * clipped, with the id as the fallback name when the JOIN found no user.
	 * Deliberately does NOT fall through to user_login(): the consent scan's
	 * one bounded query is the point, and a per-row lookup for every departed
	 * user would turn it into up to 50 more.
	 *
	 * @param int         $uid   User id.
	 * @param string|null $login A login already read from the row.
	 * @return string
	 */
	protected function login_for( $uid, $login = null ) {
		return is_string( $login ) && '' !== $login ? $this->clip( $login ) : 'user:' . (int) $uid;
	}

	/**
	 * Every `elementor_mcp_consent` row, ONE PER USER, valid ids only, across
	 * ALL users, bounded in rows (cap + 1, the extra only sets the flag) and
	 * in bytes (the value comes back NULL past the bound, in the same
	 * statement). The dedupe (MIN(umeta_id), "first row per user wins") and
	 * the `user_id > 0` filter run in SQL, BEFORE the LIMIT — so 51 raw rows
	 * always means 51 distinct valid users, and `consent_truncated` cannot
	 * read false while a later user's row was never fetched (Codex round-4
	 * P2, #85: the old statement capped raw rows before dedupe/filtering, so
	 * a duplicate or invalid row inside the window silently hid a real user
	 * past it). A seam.
	 *
	 * @return object[] { user_id, user_login, len, v }
	 */
	protected function consent_rows() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->usermeta, $wpdb->users ) ) {
			throw new \RuntimeException( 'database unavailable' );
		}
		$nonce = static::statement_nonce();
		// The probe/sentinel shape of aura_worker_usermeta_holders() (#434):
		// every row carries this call's nonce and a user-0 sentinel row comes
		// back even from an empty table, so the result set proves it came
		// from THIS statement. wpdb::query() returns before flush() when the
		// `query` filter blanks the SQL, and get_results() then answers the
		// previous statement's last_result with last_error untouched — a
		// bare last_error check read that stale (or empty) set as a clean
		// inventory (Codex round-10 P2). The inner SELECT is unchanged: one
		// valid-user row per user, ordered, bounded, before the sentinel is
		// added.
		$sql = $wpdb->prepare(
			"SELECT %s AS probe, 0 AS user_id, NULL AS user_login, NULL AS len, NULL AS v, NULL AS umeta_id UNION ALL SELECT %s AS probe, c.user_id, c.user_login, c.len, c.v, c.umeta_id FROM (SELECT m.user_id, u.user_login, LENGTH(m.meta_value) AS len, IF(LENGTH(m.meta_value) <= %d, m.meta_value, NULL) AS v, m.umeta_id FROM {$wpdb->usermeta} m LEFT JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.user_id > 0 AND m.umeta_id IN (SELECT MIN(umeta_id) FROM {$wpdb->usermeta} WHERE meta_key = %s GROUP BY user_id) ORDER BY m.umeta_id ASC LIMIT %d) AS c", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$nonce,
			$nonce,
			static::MAX_APP_PASSWORD_BYTES,
			static::ELEMENTOR_CONSENT_META,
			static::ELEMENTOR_CONSENT_META,
			static::ELEMENTOR_LIST_CAP + 1
		);
		if ( ! is_string( $sql ) || '' === $sql ) {
			throw new \RuntimeException( 'consent statement could not be prepared' );
		}
		static::clear_last_error( $wpdb );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql );
		if ( static::results_failed( $wpdb, $rows ) ) {
			throw new \RuntimeException( 'consent statement failed' . ( ! empty( $wpdb->last_error ) ? ': ' . esc_html( $wpdb->last_error ) : '' ) );
		}
		$rows = static::proven_rows( $rows, $nonce, 'consent' );
		// UNION ALL promises no order; the inner SELECT's umeta_id order is
		// what the truncation invariant and the first-row-per-user dedupe
		// rely on, so it is restored here.
		usort(
			$rows,
			static function ( $a, $b ) {
				return ( isset( $a->umeta_id ) ? (int) $a->umeta_id : 0 ) - ( isset( $b->umeta_id ) ? (int) $b->umeta_id : 0 );
			}
		);
		return $rows;
	}

	/**
	 * A per-statement nonce, the same construction aura_worker_app_password_list()
	 * uses: a process-local sequence keeps two nonces from ever colliding in one
	 * request, the uuid keeps a stale last_result from another request from
	 * matching.
	 *
	 * @return string
	 */
	private static function statement_nonce() {
		static $seq = 0;
		++$seq;
		return $seq . '-' . wp_generate_uuid4();
	}

	/**
	 * The rows a probe/sentinel statement returned, PROVEN to be this call's:
	 * every row carries the nonce, and the user-0 sentinel row — the one row
	 * the statement cannot fail to return — is among them. Anything else is a
	 * result set that did not come from this statement, and is thrown, never
	 * read as an inventory.
	 *
	 * @param array  $rows  From get_results().
	 * @param string $nonce This call's nonce.
	 * @param string $what  Statement name for the message.
	 * @return array The rows minus the sentinel.
	 */
	private static function proven_rows( array $rows, $nonce, $what ) {
		$sentinel = false;
		$out      = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || ! isset( $row->probe ) || $nonce !== (string) $row->probe ) {
				throw new \RuntimeException( esc_html( $what ) . ' statement did not run: result set is not this statement\'s' );
			}
			if ( isset( $row->user_id ) && 0 === (int) $row->user_id ) {
				$sentinel = true; // WordPress never issues user id 0
				continue;
			}
			$out[] = $row;
		}
		if ( ! $sentinel ) {
			throw new \RuntimeException( esc_html( $what ) . ' statement did not run: no sentinel row' );
		}
		return $out;
	}

	/**
	 * The consent subtree.
	 *
	 * @return array { consent, consent_unproven, consent_truncated }
	 */
	protected function elementor_consent() {
		$rows = $this->consent_rows();
		// The SQL itself now guarantees one valid-user row per user, in order,
		// before the LIMIT (see consent_rows()) — that is the PRIMARY
		// guarantee behind the truncation invariant. The filter and dedupe
		// below are belt-and-braces: no-ops against a healthy database, kept
		// so a row reaching here from any other seam (a test fake, a future
		// caller) still cannot break the invariant.
		//
		// Filter out non-user rows BEFORE the cap: the parser invariant
		// (consent_truncated ⇒ count(consent) + count(consent_unproven) == 50)
		// must hold by construction, and a row this scan will never attribute
		// to anyone must not consume one of the 50 slots.
		$rows = array_values(
			array_filter(
				$rows,
				static function ( $row ) {
					return isset( $row->user_id ) && (int) $row->user_id > 0;
				}
			)
		);
		// Dedupe by user_id BEFORE the cap too — two rows for the same user
		// (a duplicate meta row) must not land the user in both `consent` and
		// `consent_unproven`, which would break the invariant
		// consent_unproven ∩ consent[].user_id = ∅. Rows are already ordered
		// by umeta_id ASC, so the first occurrence per user is the one kept.
		$seen = array();
		$rows = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( &$seen ) {
					$uid = (int) $row->user_id;
					if ( isset( $seen[ $uid ] ) ) {
						return false;
					}
					$seen[ $uid ] = true;
					return true;
				}
			)
		);
		$truncated = count( $rows ) > static::ELEMENTOR_LIST_CAP;
		$rows      = array_slice( $rows, 0, static::ELEMENTOR_LIST_CAP );
		$consent   = array();
		$unproven  = array();
		foreach ( $rows as $row ) {
			$uid = (int) $row->user_id;
			if ( ! isset( $row->v ) || ! is_string( $row->v ) ) {
				$unproven[] = $uid; // over the byte bound: never decoded
				continue;
			}
			// aura_worker_unserialize_array() (credential-rules.php): this
			// meta_value comes from a usermeta scan with no capability
			// filter, so it must be treated as untrusted — allowed_classes
			// => false keeps a crafted payload from instantiating arbitrary
			// classes and firing __wakeup()/__destruct() gadgets (a
			// serialized object becomes __PHP_Incomplete_Class instead,
			// which is not an array and lands the row in consent_unproven
			// below — never decoded as consent), and the shared helper's
			// warning suppression keeps a payload that PASSES
			// is_serialized() but does not actually unserialize cleanly
			// (a corrupted element count) from warning — which, under a
			// warnings-to-exceptions handler, would throw out of this one
			// row's decode and replace the WHOLE consent subtree instead of
			// just marking this uid unproven (#434 Codex round-7 P2).
			$data = aura_worker_unserialize_array( $row->v );
			if ( ! is_array( $data ) || ! array_key_exists( 'allowed', $data ) ) {
				$unproven[] = $uid; // a row that is not the documented shape
				continue;
			}
			$consent[] = array(
				'user_id'   => $uid,
				'login'     => $this->login_for( $uid, isset( $row->user_login ) ? $row->user_login : null ),
				'allowed'   => static::as_bool( $data['allowed'] ),
				'timestamp' => isset( $data['timestamp'] ) && is_numeric( $data['timestamp'] ) ? (int) $data['timestamp'] : null,
			);
		}
		return array(
			'consent'           => $consent,
			'consent_unproven'  => $unproven,
			'consent_truncated' => $truncated,
		);
	}

	/**
	 * Users whose serialised Application Password list contains the prefix —
	 * a PRE-FILTER over all users, distinct, ordered, bounded. A seam.
	 *
	 * @return int[]
	 */
	protected function elementor_candidate_ids() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->usermeta ) ) {
			throw new \RuntimeException( 'database unavailable' );
		}
		$nonce = static::statement_nonce();
		// Probe/sentinel shape — see consent_rows() (Codex round-10 P2). The
		// inner SELECT is the 2.15.0 candidate scan unchanged.
		$sql = $wpdb->prepare(
			"SELECT %s AS probe, 0 AS user_id UNION ALL SELECT %s AS probe, c.user_id FROM (SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s AND user_id > 0 ORDER BY user_id ASC LIMIT %d) AS c", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$nonce,
			$nonce,
			'_application_passwords',
			'%' . $wpdb->esc_like( static::ELEMENTOR_PASSWORD_PREFIX ) . '%',
			static::ELEMENTOR_LIST_CAP + 1
		);
		if ( ! is_string( $sql ) || '' === $sql ) {
			throw new \RuntimeException( 'candidate statement could not be prepared' );
		}
		static::clear_last_error( $wpdb );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql );
		if ( static::results_failed( $wpdb, $rows ) ) {
			throw new \RuntimeException( 'candidate statement failed' . ( ! empty( $wpdb->last_error ) ? ': ' . esc_html( $wpdb->last_error ) : '' ) );
		}
		$ids = array();
		foreach ( static::proven_rows( $rows, $nonce, 'candidate' ) as $row ) {
			if ( isset( $row->user_id ) && (int) $row->user_id > 0 ) {
				$ids[] = (int) $row->user_id;
			}
		}
		sort( $ids ); // UNION ALL promises no order; the cap logic reads ids ascending
		return $ids;
	}

	/**
	 * One user's Application Password list, byte-bounded, PROVEN read or null. A seam.
	 *
	 * `$notify` is false: this audit is a `read_only: true` tool that can walk up
	 * to ~250 users, so an oversized or failed read here must never fire the
	 * #434 unbind breadcrumb (`aura_worker_app_password_probe_unproven`) — a
	 * read-only tool overwriting that breadcrumb with an unrelated user is a
	 * write this annotation promises never happens.
	 *
	 * @param int $uid User id.
	 * @return array|null
	 */
	protected function password_list( $uid ) {
		return aura_worker_app_password_list( (int) $uid, static::MAX_APP_PASSWORD_BYTES, false );
	}

	/**
	 * A stored Application Password item as the block reports it.
	 *
	 * @param int   $uid  Owner.
	 * @param array $item Core's stored item.
	 * @return array { user_id, login, name, created, last_used, last_ip }
	 */
	protected function password_entry( $uid, array $item ) {
		return array(
			'user_id'   => (int) $uid,
			'login'     => $this->login_for( $uid, $this->user_login( $uid ) ),
			'name'      => $this->clip( isset( $item['name'] ) ? $item['name'] : '' ),
			'created'   => isset( $item['created'] ) && is_numeric( $item['created'] ) ? (int) $item['created'] : null,
			'last_used' => isset( $item['last_used'] ) && is_numeric( $item['last_used'] ) ? (int) $item['last_used'] : null,
			'last_ip'   => isset( $item['last_ip'] ) && is_string( $item['last_ip'] ) && '' !== $item['last_ip'] ? $this->clip( $item['last_ip'] ) : null,
		);
	}

	/**
	 * Does a stored item carry an Elementor-issued name?
	 *
	 * @param mixed $item Stored item.
	 * @return bool
	 */
	protected static function is_elementor_named( $item ) {
		return is_array( $item ) && isset( $item['name'] ) && is_string( $item['name'] ) && 0 === strpos( $item['name'], static::ELEMENTOR_PASSWORD_PREFIX );
	}

	/**
	 * The Elementor-password subtree.
	 *
	 * @return array { elementor, elementor_entries_truncated, elementor_unproven, candidates_read, elementor_truncated }
	 */
	protected function elementor_passwords() {
		$candidates = $this->elementor_candidate_ids();
		$truncated  = count( $candidates ) > static::ELEMENTOR_LIST_CAP;
		$candidates = array_slice( $candidates, 0, static::ELEMENTOR_LIST_CAP );
		$entries    = array();
		$unproven   = array();
		$entries_truncated = false;
		$read       = 0;
		foreach ( $candidates as $uid ) {
			++$read;
			$list = $this->password_list( $uid );
			if ( null === $list ) {
				$unproven[] = (int) $uid; // a LIKE match is not a name read
				continue;
			}
			foreach ( $list as $item ) {
				if ( ! static::is_elementor_named( $item ) ) {
					continue;
				}
				if ( count( $entries ) >= static::ELEMENTOR_LIST_CAP ) {
					// Only THIS candidate's remaining items stop being appended —
					// the outer loop keeps walking the (<=50) candidates so every
					// one is still read (or recorded unproven) and candidates_read
					// reaches the number of candidates in the slice. A `break 2`
					// here abandoned the rest of the slice unread the moment the
					// entry cap tripped, so candidates_read could land far short
					// of 50 while elementor_truncated was still true — breaking
					// the spec invariant elementor_truncated ⇒ candidates_read == 50.
					$entries_truncated = true;
					break;
				}
				$entries[] = $this->password_entry( $uid, $item );
			}
		}
		return array(
			'elementor'                   => $entries,
			'elementor_entries_truncated' => $entries_truncated,
			'elementor_unproven'          => $unproven,
			'candidates_read'             => $read,
			'elementor_truncated'         => $truncated,
		);
	}

	/**
	 * One page of edit_posts user ids. A seam.
	 *
	 * @param int $offset Offset.
	 * @param int $number Page size.
	 * @return int[]
	 */
	protected function context_user_ids( $offset, $number ) {
		global $wpdb;
		static::clear_last_error( $wpdb );
		$q = new \WP_User_Query(
			array(
				'capability'  => 'edit_posts',
				'fields'      => 'ID',
				'number'      => (int) $number,
				'offset'      => (int) $offset,
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'count_total' => false,
			)
		);
		$rows = $q->get_results();
		// WP_User_Query wraps a wpdb statement that can fail the same way the
		// direct SQL in consent_rows()/elementor_candidate_ids() can: WordPress
		// answers an empty array on a database failure, never a throw, so an
		// empty result is indistinguishable from "no edit_posts users" unless
		// last_error is consulted right after the call (Codex round-3 P2).
		if ( static::results_failed( $wpdb, $rows ) ) {
			throw new \RuntimeException( 'user query failed' . ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ? ': ' . esc_html( $wpdb->last_error ) : '' ) );
		}
		$ids = array();
		foreach ( (array) $rows as $id ) {
			$ids[] = (int) ( is_object( $id ) && isset( $id->ID ) ? $id->ID : $id );
		}
		return $ids;
	}

	/**
	 * How many edit_posts users the site has. A seam.
	 *
	 * `count_total => true` makes WP_User_Query run the main SELECT and then
	 * a second statement, `SELECT FOUND_ROWS()`, via `$wpdb->get_var()` —
	 * which flushes `$wpdb->last_error`. A main query that fails, followed by
	 * a FOUND_ROWS that succeeds (it always does; it has nothing to fail on),
	 * leaves `last_error` empty by the time `get_total()` returns: the total
	 * reads as a confident 0, with no `{ error }` subtree, for a query that
	 * never ran (Codex round-7 P2 — the same "empty answer look identical to
	 * a real one" failure mode `results_failed()` exists to close for the
	 * direct-SQL seams).
	 *
	 * `found_users_query` is the one hook WP_User_Query fires between those
	 * two statements — AFTER the main query, BEFORE FOUND_ROWS — so a filter
	 * registered there sees `last_error` in the window before it is cleared.
	 * The filter is added just before the query is built and removed in a
	 * `finally`, so a throw from either `new \WP_User_Query()` or
	 * `get_total()` cannot leave it registered for a later call. The error is
	 * treated as a failure if EITHER the filter captured one OR `last_error`
	 * is still non-empty afterwards — the same page-query check below is
	 * unchanged, kept as a fallback for a build that never reaches FOUND_ROWS
	 * at all (a driver-level failure before the SQL is even issued).
	 *
	 * @return int
	 */
	protected function context_users_total() {
		global $wpdb;
		static::clear_last_error( $wpdb );
		$captured_error = '';
		$capture_error  = static function ( $found_rows_sql ) use ( $wpdb, &$captured_error ) {
			if ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) {
				$captured_error = (string) $wpdb->last_error;
			}
			return $found_rows_sql;
		};
		add_filter( 'found_users_query', $capture_error );
		try {
			$q = new \WP_User_Query(
				array(
					'capability'  => 'edit_posts',
					'fields'      => 'ID',
					'number'      => 1,
					'count_total' => true,
				)
			);
			$total = $q->get_total();
		} finally {
			remove_filter( 'found_users_query', $capture_error );
		}
		$error = '' !== $captured_error
			? $captured_error
			: ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ? (string) $wpdb->last_error : '' );
		if ( '' !== $error ) {
			throw new \RuntimeException( 'user query failed: ' . esc_html( $error ) );
		}
		return (int) $total;
	}

	/**
	 * The context subtree: every OTHER Application Password of edit_posts
	 * users, as counts. An Elementor-named one met here is already reported
	 * in `elementor` and is not counted again.
	 *
	 * @return array { other: { users_checked, count, recently_used, unproven }, coverage: { users_total, users_checked, truncated, cap } }
	 */
	protected function elementor_context() {
		$total     = $this->context_users_total();
		$checked   = 0;
		$count     = 0;
		$recent    = 0;
		$unproven  = array();
		$truncated = false;
		$seen      = array();
		$offset    = 0;
		$horizon   = time() - static::ELEMENTOR_RECENT_DAYS * 86400;
		// Bounded by construction, not only by the pages running dry: a
		// context_user_ids() a pre_user_query filter has stripped $offset from
		// can hand back the SAME full page forever. count($ids) === PAGE then
		// keeps `if ( count( $ids ) < PAGE ) break;` from firing while $checked
		// never advances, and the while() below would never exit on its own.
		// Two independent guards close it: a hard ceiling on how many pages are
		// EVER fetched — ceil(cap/page) pages of pure progress, plus one more,
		// since the last page needed to reach the cap can straddle an earlier
		// one (ids already seen at its head, new ones only at its tail) and
		// still be required — and a break the moment one full page contributes
		// zero ids not already seen, the tell that nothing is actually advancing.
		$max_pages = (int) ceil( static::ELEMENTOR_CONTEXT_CAP / static::ELEMENTOR_CONTEXT_PAGE ) + 1;
		$pages     = 0;
		while ( $checked < static::ELEMENTOR_CONTEXT_CAP && $pages < $max_pages ) {
			++$pages;
			$ids = $this->context_user_ids( $offset, static::ELEMENTOR_CONTEXT_PAGE );
			if ( empty( $ids ) ) {
				break;
			}
			$new = 0;
			foreach ( $ids as $uid ) {
				$uid = (int) $uid;
				if ( $uid <= 0 || isset( $seen[ $uid ] ) ) {
					continue;
				}
				if ( $checked >= static::ELEMENTOR_CONTEXT_CAP ) {
					$truncated = true;
					break 2;
				}
				$seen[ $uid ] = true;
				++$new;
				++$checked;
				$list = $this->password_list( $uid );
				if ( null === $list ) {
					$unproven[] = $uid;
					continue;
				}
				foreach ( $list as $item ) {
					if ( ! is_array( $item ) || static::is_elementor_named( $item ) ) {
						continue;
					}
					++$count;
					if ( isset( $item['last_used'] ) && is_numeric( $item['last_used'] ) && (int) $item['last_used'] >= $horizon ) {
						++$recent;
					}
				}
			}
			if ( 0 === $new ) {
				// A full page that advanced nothing: the offset is not being
				// honoured. Continuing would fetch the same page forever without
				// ever reaching the cap.
				break;
			}
			if ( count( $ids ) < static::ELEMENTOR_CONTEXT_PAGE ) {
				break;
			}
			$offset += static::ELEMENTOR_CONTEXT_PAGE;
		}
		// The parser refuses users_checked > users_total, and truncated:false
		// with users_checked != users_total. A count that raced the pages is
		// reconciled: more checked than counted → the pages are the truth;
		// fewer checked than counted with the pages exhausted → incomplete.
		if ( $checked > $total ) {
			$total = $checked;
		}
		if ( $total > $checked ) {
			$truncated = true;
		}
		return array(
			'other'    => array(
				'users_checked' => $checked,
				'count'         => $count,
				'recently_used' => $recent,
				'unproven'      => $unproven,
			),
			'coverage' => array(
				'users_total'   => $total,
				'users_checked' => $checked,
				'truncated'     => $truncated,
				'cap'           => static::ELEMENTOR_CONTEXT_CAP,
			),
		);
	}

	/**
	 * The `switch` subtree: the kill switch Elementor 4.3.0-beta3 put in front
	 * of the `/elementor/mcp` token door.
	 *
	 * Absent ⇒ false is `McpSettingsController::is_enabled()`'s own answer at
	 * composer 1.0.13, applied to the OPTION rather than to the class, which
	 * may not be loaded on this request. A value that IS there is reported by
	 * its PHP truthiness: nothing in this repo pins how upstream reads a
	 * stored `'no'` or `'off'`, so that case would over-report an open door
	 * and never under-report one — the safe direction for an audit whose
	 * consumer acts on "a door is open". On an Elementor older
	 * than beta3 there is no such option, and "absent ⇒ off" is honest there
	 * too: there is no switch and no token door. `option_present` is what
	 * tells those two sites apart.
	 *
	 * The switch closes THAT door only: the 27 abilities stay registered, the
	 * adapter's default server still stands up, and `elementor/v1/mcp-proxy`
	 * never consults it.
	 *
	 * @return array { option_present, enabled }
	 */
	protected function elementor_switch() {
		$absent  = new \stdClass();
		$raw     = $this->elementor_switch_option( $absent );
		$present = $absent !== $raw;
		return array(
			'option_present' => $present,
			'enabled'        => $present && (bool) $raw,
		);
	}

	/**
	 * The `action_token` subtree (#173): Elementor's cloud sign-in on the
	 * adapter's default server, or null on a build that does not have it.
	 *
	 * No Application Password is involved, so `app_passwords` never shows this
	 * door. The state is what Elementor's own toggle answers, not the option:
	 * a constant decides before the option, and a filter has the last word.
	 *
	 * @return array|null { option_present, enabled, forced_by }
	 */
	protected function elementor_action_token() {
		$state = $this->elementor_token_state();
		if ( null === $state ) {
			return null;
		}
		$absent = new \stdClass();
		return array(
			'option_present' => $absent !== $this->elementor_token_option( $absent ),
			'enabled'        => $state['enabled'],
			'forced_by'      => in_array( $state['forced_by'], array( 'constant', 'filter' ), true ) ? $state['forced_by'] : null,
		);
	}

	/**
	 * What Elementor's toggle answers, or null when its class does not resolve
	 * here. Two static reads: a constant, an option and a filter. A seam.
	 *
	 * @return array|null { enabled, forced_by }
	 */
	protected function elementor_token_state() {
		$class = static::ELEMENTOR_TOKEN_CLASS;
		if ( ! $this->class_present( $class ) ) {
			return null;
		}
		return array(
			'enabled'   => (bool) call_user_func( array( $class, 'is_enabled' ) ),
			'forced_by' => call_user_func( array( $class, 'get_forced_by' ) ),
		);
	}

	/**
	 * The raw option value, or $absent when there is no row — the same device
	 * as elementor_switch_option(). A seam.
	 *
	 * @param object $absent The sentinel to answer for an absent row.
	 * @return mixed
	 */
	protected function elementor_token_option( $absent ) {
		return get_option( static::ELEMENTOR_TOKEN_OPTION, $absent );
	}

	/**
	 * The `adapter` subtree: the WP MCP adapter copy that actually resolves
	 * here.
	 *
	 * Which copy that is is autoload order, not version — Elementor declares
	 * `WP\MCP\` through the Jetpack autoloader, and a co-installed plugin may
	 * prepend its own resolver for the same namespace. Reporting the file and
	 * the VERSION constant of the copy that answers is the only way a reader
	 * learns which one the site runs.
	 *
	 * @return array { class_present, version, path }
	 */
	protected function elementor_adapter() {
		return $this->resolved_copy( static::ELEMENTOR_ADAPTER_CLASS, false );
	}

	/**
	 * The `composer` subtree: the elementor-mcp-composer copy that owns
	 * `/elementor/mcp`. Same question as `adapter`, the other package — Angie
	 * vendors its own copy, and the package's `Versions` class loads the
	 * highest of the copies bundled on the site.
	 *
	 * @return array { class_present, version, path }
	 */
	protected function elementor_composer() {
		return $this->resolved_copy( static::ELEMENTOR_COMPOSER_CLASS, true );
	}

	/**
	 * One vendored copy, reported the same way for either package: does the
	 * class resolve, which version is it, and which file — relative to
	 * ABSPATH, never an absolute server path.
	 *
	 * @param string $fqcn         Fully-qualified class name.
	 * @param bool   $from_manifest Read the version from the package's
	 *                              composer.json (the composer package) rather
	 *                              than from a VERSION constant (the adapter).
	 * @return array { class_present, version, path }
	 */
	private function resolved_copy( $fqcn, $from_manifest ) {
		if ( ! $this->class_present( $fqcn ) ) {
			return array(
				'class_present' => false,
				'version'       => null,
				'path'          => null,
			);
		}
		$file = $this->class_file( $fqcn );
		return array(
			'class_present' => true,
			'version'       => $from_manifest ? $this->manifest_version( $file ) : $this->constant_version( $fqcn ),
			'path'          => $this->relative_path( $file ),
		);
	}

	/**
	 * A copy's version from its class constant. Anything that is not a
	 * non-empty string is no version.
	 *
	 * @param string $fqcn Fully-qualified class name.
	 * @return string|null
	 */
	private function constant_version( $fqcn ) {
		$version = $this->class_constant( $fqcn, 'VERSION' );
		return is_string( $version ) && '' !== $version ? $this->clip( $version ) : null;
	}

	/**
	 * A copy's version from its package manifest: `<pkg>/composer.json`, two
	 * directories above `<pkg>/src/Mcp/Server_Bootstrap.php`. A manifest that
	 * is missing, oversized, unreadable, not JSON, or carries no string
	 * `version` leaves the version null — the copy itself is still reported.
	 *
	 * @param string|null $file The class file.
	 * @return string|null
	 */
	private function manifest_version( $file ) {
		if ( ! is_string( $file ) || '' === $file ) {
			return null;
		}
		// Two directories above `<pkg>/src/Mcp/Server_Bootstrap.php` is the
		// package root — but ONLY for a copy that sits at that layout. A
		// flattened or relocated copy would point the formula at a STRANGER's
		// manifest (`wp-content/plugins/composer.json`, or `/composer.json` at
		// the filesystem root), and a wrong version in an audit is worse than
		// no version: no manifest is read at all unless the layout matches.
		if ( ! preg_match( '#^(.+)/src/Mcp/[^/]+\.php$#', static::normalize_path( $file ), $m ) ) {
			return null;
		}
		$data = $this->read_small_json( $m[1] . '/composer.json' );
		if ( ! is_array( $data ) || ! isset( $data['version'] ) || ! is_string( $data['version'] ) || '' === $data['version'] ) {
			return null;
		}
		return $this->clip( $data['version'] );
	}

	/**
	 * A file as this tool reports one: relative to ABSPATH, or the basename
	 * alone when it lies outside it, clipped. No path under ABSPATH leaves
	 * the audit in absolute form.
	 *
	 * @param string|null $file Absolute path, or null.
	 * @return string|null
	 */
	private function relative_path( $file ) {
		if ( ! is_string( $file ) || '' === $file ) {
			return null;
		}
		return $this->clip( static::abspath_relative( $file ) );
	}

	/**
	 * Pure: the ABSPATH-relative form of a path, or its basename when it is
	 * not under ABSPATH (or ABSPATH is undefined).
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	public static function abspath_relative( $file ) {
		$root = defined( 'ABSPATH' ) ? (string) ABSPATH : '';
		// A symlinked install (`/var/www/current/` → `/var/www/releases/42/`)
		// spells ABSPATH one way and the loaded class file the other; the
		// canonical root is tried as well (Codex round-13 on #125). realpath()
		// answers false when it cannot resolve, and that is simply "no second
		// spelling".
		$canonical = '' !== $root ? realpath( $root ) : false;
		return static::abspath_relative_from( $file, $root, is_string( $canonical ) ? $canonical : '' );
	}

	/**
	 * abspath_relative() with the root as a parameter — the seam that lets a
	 * Windows root be exercised on any platform.
	 *
	 * @param string $file      Absolute path.
	 * @param string $root      ABSPATH as this site spells it ('' = undefined).
	 * @param string $canonical ABSPATH's realpath, when it differs ('' = none).
	 * @return string
	 */
	public static function abspath_relative_from( $file, $root, $canonical = '' ) {
		$rel = static::abspath_relative_under( $file, $root );
		if ( '' !== $canonical && basename( static::normalize_path( $file ) ) === $rel ) {
			// Not under the spelled root: try the canonical one.
			$rel = static::abspath_relative_under( $file, $canonical );
		}
		return $rel;
	}

	/**
	 * abspath_relative_from() for ONE spelling of the root.
	 *
	 * @param string $file Absolute path.
	 * @param string $root Root ('' = undefined).
	 * @return string
	 */
	private static function abspath_relative_under( $file, $root ) {
		// Both sides normalised first: ABSPATH is defined with forward slashes
		// even on Windows (`C:\\…\\wp/`) while ReflectionClass::getFileName()
		// answers native separators, so a byte compare would fail to match
		// there and collapse EVERY path to a bare filename. The prefix compare
		// is case-insensitive ONLY for a Windows-style root (a drive letter —
		// Codex rounds 3–4 on #125): Windows paths are, so `C:/Site/WP/` and
		// `c:/site/wp/…` are one directory; on a POSIX host `/srv/Site/` and
		// `/srv/site/` are two, and a file under the twin is outside WordPress
		// and must stay a bare filename.
		// A stream-wrapper spelling (`phar:///srv/site/x.phar/a.php` — a class
		// loaded from an archive) is the path after its scheme: judged against
		// ABSPATH like any other, so a PHAR under the root is relative and one
		// outside it is a basename (Codex round-11 on #125). Stripped BEFORE
		// normalisation (which would fold the `///`), keeping one leading
		// slash — and none before a drive letter (`file:///C:/…` → `C:/…`).
		$file = (string) preg_replace( '#^[a-z][a-z0-9+.-]*:[/\\\\]{2,}#i', '/', (string) $file );
		$file = (string) preg_replace( '#^/(?=[A-Za-z]:[/\\\\])#', '', $file );
		$file = static::normalize_path( $file );
		$root = static::normalize_path( (string) $root );
		$root = '' === $root ? '' : rtrim( $root, '/' ) . '/';
		if ( '/' === $root ) {
			// A container whose ABSPATH is the filesystem root: every absolute
			// path is under it, and its relative form is the path without the
			// leading slash (Codex round-5 on #125).
			return ltrim( $file, '/' );
		}
		if ( '' !== $root && static::path_prefix_matches( $file, $root ) ) {
			return (string) substr( $file, strlen( $root ) );
		}
		return basename( $file );
	}

	/**
	 * Pure: does $path start with $root — case-insensitively when $root is
	 * Windows-style (drive letter), byte-exactly otherwise? Both already
	 * normalised to forward slashes.
	 *
	 * @param string $path Path.
	 * @param string $root Root, with its trailing slash.
	 * @return bool
	 */
	public static function path_prefix_matches( $path, $root ) {
		$len = strlen( $root );
		if ( static::is_windows_root( $root ) ) {
			return 0 === strncasecmp( $path, $root, $len );
		}
		return 0 === strncmp( $path, $root, $len );
	}

	/**
	 * Pure: a normalised path that begins with a drive letter (`C:/`).
	 *
	 * @param string $path Normalised path.
	 * @return bool
	 */
	public static function is_windows_root( $path ) {
		// A drive letter (`C:/`) or a UNC share (`//server/share/`, which is
		// what `\\\\server\\share\\` normalises to — Codex round-5 on #125).
		return 1 === preg_match( '#^(?:[A-Za-z]:/|//[^/]+/[^/]+/)#', (string) $path );
	}

	/**
	 * Pure: one path, forward slashes, no doubled separators. The shape
	 * `wp_normalize_path()` produces, computed here so the static stays usable
	 * without WordPress loaded.
	 *
	 * @param mixed $path Path.
	 * @return string
	 */
	public static function normalize_path( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		// A stream-wrapper spelling keeps its `scheme://` intact and has only
		// the path after it normalised (`phar:///opt/x.phar//a.php` stays
		// readable as `phar:///opt/x.phar/a.php` — Codex round-12 on #125);
		// the manifest lookup derives its path from this and must still open.
		if ( preg_match( '#^([a-z][a-z0-9+.-]*://)(.*)$#is', $path, $m ) ) {
			return $m[1] . (string) preg_replace( '#(?<=.)/+#', '/', $m[2] );
		}
		// Doubled separators collapse EXCEPT a leading pair, which is a UNC
		// share (`//server/share/`) — the same rule as wp_normalize_path().
		return (string) preg_replace( '#(?<=.)/+#', '/', $path );
	}

	/**
	 * Pure: a message with every form of ABSPATH removed — trailing separator
	 * or not, forward slashes or native ones — so what is left of a path is
	 * the ABSPATH-relative form the rest of this block publishes.
	 *
	 * Defence in depth behind read_small_json()'s own conversion: the block
	 * has no other reader of a real filesystem string, but an autoloader or a
	 * filter that throws with a path in its message would otherwise reach
	 * { error } untouched.
	 *
	 * @param mixed $msg A throw's message.
	 * @return string
	 */
	public static function without_abspath( $msg ) {
		return self::without_abspath_from( $msg, defined( 'ABSPATH' ) ? (string) ABSPATH : '' );
	}

	/**
	 * without_abspath() with the root as a parameter — the seam that lets a
	 * Windows root be exercised on any platform.
	 *
	 * @param string $msg  Message.
	 * @param string $root ABSPATH as this site spells it ('' = unknown).
	 * @return string
	 */
	public static function without_abspath_from( $msg, $root ) {
		$msg  = (string) $msg;
		$root = (string) $root;
		if ( '' === $root ) {
			return $msg;
		}
		$bare = rtrim( $root, '/\\' );
		if ( '' === $bare ) {
			// ABSPATH is the filesystem root (a container): every absolute path
			// in the message is under it, and its relative form is the token
			// without its leading slash. Only a slash that BEGINS a path token
			// (preceded by nothing, a space, a quote or a bracket, followed by a
			// path character) is removed — never every slash (Codex round-5).
			// A stream-wrapper spelling (`file:///wp-content/x`) is a path too:
			// its third slash is the one that begins the path token (round 8).
			$msg = str_replace( '\\', '/', $msg );
			$msg = (string) preg_replace( '#(?<=://)/+(?=[\\w.-])#', '', $msg );
			return (string) preg_replace( '#(?<![\\w./-])/(?=[\\w.-])#', '', $msg );
		}
		// Separators are normalised on BOTH sides before matching, so a Windows
		// ABSPATH spelled `C:\\site\\wp/` still strips a message that spells the
		// same directory `C:/site/wp/vendor.php` or `C:\\site\\wp\\vendor.php`
		// (Codex round-1 on #125): every backslash in the message becomes `/`,
		// which is harmless in an error string and makes one spelling of the
		// root enough. With a separator first, then the bare directory:
		// whatever is left of the path after the longest match is relative.
		$msg  = str_replace( '\\', '/', $msg );
		$bare = str_replace( '\\', '/', $bare );
		// Case-insensitively only for a Windows-style root (Codex rounds 2–4
		// on #125): Windows paths are, so `C:\\Site\\WP\\` and `c:/site/wp/x`
		// name one directory; a POSIX root is stripped byte-exactly, so a
		// message naming `/srv/site/` beside a `/srv/Site/` root is left alone
		// — it is not this site's tree and is not under ABSPATH.
		// Both forms are stripped only where a path TOKEN begins in an error
		// message — at the start, after a message delimiter (space, quote,
		// bracket, `=`, `:`, `,`) or after a stream-wrapper's `://` — and the
		// bare form only where the token ends (end, or a delimiter). Anything
		// else is a different tree that merely contains the root as text:
		// `/mnt/srv/site/x`, `/mnt/backup+/srv/site/x`, `/srv/site-old/x`,
		// `/srv/site+old/x` all keep their spelling (Codex rounds 6–9 on #125;
		// a filename may hold any byte, so the boundary is the DELIMITER set,
		// not a path-character allowlist).
		$windows = static::is_windows_root( $bare . '/' );
		$flags   = $windows ? 'i' : '';
		$delim   = '\\s"\'()\\[\\]<>=:,;';
		$lead    = '(?:(?<![^' . $delim . '])|(?<=://))';
		$trail   = '(?![^' . $delim . '])';
		$msg     = (string) preg_replace( '#' . $lead . preg_quote( $bare . '/', '#' ) . '#' . $flags, '', $msg );
		$msg     = (string) preg_replace( '#' . $lead . preg_quote( $bare, '#' ) . $trail . '#' . $flags, '', $msg );
		return $msg;
	}

	/**
	 * The { error } shape for a subtree that may have handled a real
	 * filesystem path (`adapter`, `composer`): a FIXED literal, never the
	 * throw's text. A message that came through a filesystem call — a
	 * warning converted to an exception, an autoloader that names what it
	 * opened — carries the absolute path in a spelling the scrubber has to
	 * anticipate (drive letters, UNC shares, `file:///`, a root of `/`, a
	 * sibling that merely contains the root, a filename byte outside the
	 * allowlist — Codex rounds 1–10 on #125 each found one more). What
	 * cannot leave is what is never copied: the literal names the subtree
	 * and says "unreadable", and the manifest read's own fixed message
	 * (MANIFEST_UNREADABLE) passes through unchanged because it is one.
	 * without_abspath() stays as a tested helper for the relative path the
	 * block DOES publish; it is no longer on this path.
	 *
	 * @param \Throwable $e    The throw.
	 * @param string     $name 'adapter' | 'composer'.
	 * @return array { error }
	 */
	private function path_safe_subtree_error( $e, $name ) {
		$msg = (string) $e->getMessage();
		if ( static::MANIFEST_UNREADABLE === $msg ) {
			return array( 'error' => $msg );
		}
		return array( 'error' => $name . ' unreadable' );
	}

	/**
	 * The `elementor` block: a set of scans, each failing on its own.
	 *
	 * @param array|\Throwable $servers From servers(), read once by execute() —
	 *                                  the Throwable when that read failed, so
	 *                                  the module scan fails the same way here.
	 * @return array
	 */
	protected function elementor_state( $servers ) {
		// `POST /aura/mcp/tools/execute` is gated by check_update_plugins_permission
		// (class-aura-worker-mcp.php), not manage_options — an authenticated user
		// holding update_plugins (a custom role, an Application Password) but not
		// manage_options can otherwise reach this block and read every user's
		// Elementor-issued password names, last_ip, and consent rows. The
		// Abilities path already gates on manage_options
		// (Aura_Worker_Abilities::make_permission()); this closes the same door
		// on the REST execute path. Aura's own calls run as a stored administrator
		// (class-aura-worker-security.php), so this never affects the gateway.
		// Every subtree the block promises is replaced with the SAME shape a
		// throw in that subtree already produces — a consumer that treats
		// `{ error }` as unknown needs no new case — and NOTHING is read: no
		// env, no ability count, no consent/candidate/context statement.
		if ( ! current_user_can( 'manage_options' ) ) {
			return array(
				'installed'     => false,
				'version'       => null,
				'mcp_module'    => array( 'error' => 'manage_options required' ),
				'consent'       => array( 'error' => 'manage_options required' ),
				'app_passwords' => array(
					'elementor' => array( 'error' => 'manage_options required' ),
					'other'     => array( 'error' => 'manage_options required' ),
				),
				'coverage'      => array( 'error' => 'manage_options required' ),
				'governor'      => array( 'error' => 'manage_options required' ),
				'switch'        => array( 'error' => 'manage_options required' ),
				'action_token'  => array( 'error' => 'manage_options required' ),
				'adapter'       => array( 'error' => 'manage_options required' ),
				'composer'      => array( 'error' => 'manage_options required' ),
				// 2.27.0. A scalar, so "unknown" is null rather than { error }.
				'enable_tool_on_default_server' => null,
			);
		}
		$out = array(
			'installed' => false,
			'version'   => null,
		);
		// Two tries, not one: elementor_env() alone decides installed/version
		// (its own `class_present` already carries the "class implies
		// installed" rule — see elementor_module_from()'s identical formula).
		// A throw counting abilities or listing servers is a DISCOVERY
		// failure, not an installation one, and must not erase an environment
		// that was read fine (Codex round-2 P2).
		$env = null;
		try {
			$env = $this->elementor_env();
		} catch ( \Throwable $e ) {
			$out['mcp_module'] = $this->subtree_error( $e );
		}

		if ( null !== $env ) {
			$installed        = ! empty( $env['installed'] ) || ! empty( $env['class_present'] );
			$out['installed'] = $installed;
			$out['version']   = $installed && isset( $env['version'] ) && is_string( $env['version'] ) && '' !== $env['version'] ? $this->clip( $env['version'] ) : null;
			try {
				if ( $servers instanceof \Throwable ) {
					throw $servers;
				}
				$out['mcp_module'] = static::elementor_module_from( $env, $this->elementor_ability_names(), $servers );
			} catch ( \Throwable $e ) {
				// installed/version already derived from $env alone, above —
				// left untouched here.
				$out['mcp_module'] = $this->subtree_error( $e );
			}
		}

		try {
			$out += $this->elementor_consent();
		} catch ( \Throwable $e ) {
			$out['consent'] = $this->subtree_error( $e );
		}
		try {
			$passwords = $this->elementor_passwords();
		} catch ( \Throwable $e ) {
			$passwords = array( 'elementor' => $this->subtree_error( $e ) );
		}
		try {
			$ctx                  = $this->elementor_context();
			$passwords['other']   = $ctx['other'];
			$out['app_passwords'] = $passwords;
			$out['coverage']      = $ctx['coverage'];
		} catch ( \Throwable $e ) {
			$passwords['other']   = $this->subtree_error( $e );
			$out['app_passwords'] = $passwords;
			$out['coverage']      = $this->subtree_error( $e );
		}
		try {
			$out['governor'] = Aura_Worker_Elementor_Door::governor_block();
		} catch ( \Throwable $e ) {
			$out['governor'] = $this->subtree_error( $e );
		}
		// The three 2.19.0 subtrees, each in its own try like every scan above.
		// `switch` runs even when Elementor is absent: an option outlives the
		// plugin that wrote it, exactly as a consent row does.
		try {
			$out['switch'] = $this->elementor_switch();
		} catch ( \Throwable $e ) {
			$out['switch'] = $this->subtree_error( $e );
		}
		try {
			$out['action_token'] = $this->elementor_action_token();
		} catch ( \Throwable $e ) {
			// A fixed literal: the filter behind it can be any plugin's, and
			// autoloading the class can name a path.
			$out['action_token'] = array( 'error' => 'action_token unreadable' );
		}
		// These two can have handled a real filesystem path, so their errors go
		// through the ABSPATH-stripping form: no path under ABSPATH leaves the
		// audit in absolute form, not even inside a message (a path outside
		// ABSPATH could only arrive through a throwing autoloader; review R1).
		try {
			$out['adapter'] = $this->elementor_adapter();
		} catch ( \Throwable $e ) {
			$out['adapter'] = $this->path_safe_subtree_error( $e, 'adapter' );
		}
		try {
			$out['composer'] = $this->elementor_composer();
		} catch ( \Throwable $e ) {
			$out['composer'] = $this->path_safe_subtree_error( $e, 'composer' );
		}
		// 2.27.0: with the switch off, Elementor 4.4 / Angie 1.1.20 still put
		// ONE tool on the adapter's default server — the one that turns the
		// switch on. Read from the server list execute() already holds.
		try {
			$out['enable_tool_on_default_server'] = static::enable_tool_on_default_server( $servers );
		} catch ( \Throwable $e ) {
			$out['enable_tool_on_default_server'] = null;
		}
		return $out;
	}

	/**
	 * How many registered abilities PASS the discovery rule co-installed servers
	 * apply, and how many of those mutate.
	 *
	 * This is a property of the abilities, not a claim that anything serves
	 * them. Reachability additionally needs a server that resolves targets from
	 * the site-wide registry — Angie's `execute-ability` does; a server with an
	 * explicit tool list reaches only what it lists, and a site with no second
	 * server at all reaches none of them. The counts are still worth reporting
	 * on such a site, because they say what WOULD be handed over the moment one
	 * is installed, and `servers` is right there to say whether one is. Naming
	 * them after the rule rather than after an outcome keeps a consumer from
	 * reading "40 exposed" as "40 reachable".
	 *
	 * The rule applied is the one co-installed servers use: an ability is
	 * exposed when it declares no `meta.mcp.type`, or declares `tool`. That is
	 * Angie's `Mcp_Adapter_Ability_Discovery` rule, read from its source, and it
	 * gates execution there as well as listing. An ability declaring anything
	 * else — as elementor-mcp 1.30.0+ does for its writes — is not served.
	 *
	 * Mutation is read from the ability's own `readonly` annotation. An ability
	 * that does not classify itself is counted as neither: guessing from a name
	 * would turn a naming convention into a security finding.
	 *
	 * @param bool $abilities_active Whether the registry is available.
	 * @return array
	 */
	protected function ability_exposure( $abilities_active ) {
		if ( ! $abilities_active ) {
			return array(
				'abilities' => array(
					'total'                    => 0,
					'discoverable_by_type_rule' => 0,
					'discoverable_and_mutating'     => 0,
					'discoverable_mutating_names'   => array(),
				),
				'coverage'  => array(
					'total_seen' => 0,
					'returned'   => 0,
					'truncated'  => false,
					'cap'        => '',
				),
			);
		}

		$total      = 0;
		$inspected  = 0;
		$exposed    = 0;
		$mutating   = 0;
		$names      = array();
		$truncated  = false;
		$names_full = false;

		foreach ( (array) wp_get_abilities() as $ability ) {
			$total++;
			if ( $inspected >= static::MAX_ABILITIES ) {
				$truncated = true;
				continue;
			}
			$inspected++;

			if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_meta' ) ) {
				continue;
			}
			$meta = $ability->get_meta();
			$meta = is_array( $meta ) ? $meta : array();

			$type = isset( $meta['mcp']['type'] ) ? $meta['mcp']['type'] : 'tool';
			if ( 'tool' !== $type ) {
				continue;
			}
			$exposed++;

			$annotations = isset( $meta['annotations'] ) && is_array( $meta['annotations'] )
				? $meta['annotations']
				: array();
			// Explicit readonly=false only. An ability that never classified
			// itself is not known to write, and inferring from its name would
			// make a convention into a finding.
			if ( ! array_key_exists( 'readonly', $annotations ) || false !== $annotations['readonly'] ) {
				continue;
			}
			$mutating++;

			if ( count( $names ) >= static::MAX_NAMED ) {
				$names_full = true;
				continue;
			}
			if ( method_exists( $ability, 'get_name' ) ) {
				$names[] = (string) $ability->get_name();
			}
		}

		return array(
			'abilities' => array(
				'total'                    => $total,
				'discoverable_by_type_rule' => $exposed,
				'discoverable_and_mutating'     => $mutating,
				'discoverable_mutating_names'   => $names,
			),
			'coverage'  => array(
				'total_seen' => $total,
				'returned'   => $inspected,
				// Either cap makes the response a lower bound, and the rollup
				// must be able to say so without knowing which one tripped.
				'truncated'  => ( $truncated || $names_full ),
				'cap'        => $truncated ? 'max_abilities' : ( $names_full ? 'max_named' : '' ),
			),
		);
	}
}
