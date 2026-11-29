<?php
/**
 * What this plugin version can do, reported honestly.
 *
 * One evaluator per feature key. An evaluator answers a set of yes/no facts
 * (is there a tested handler, are its dependencies active in a tested range,
 * and so on) and reason() turns those facts plus the local switch into the
 * single reason a feature is not usable. Adding a feature is one new row in
 * keys() and one new evaluator in evaluators(); nothing else changes.
 *
 * Reporting never writes anything. The one read of another plugin's state is
 * the llms.txt owner, gathered by Cleo_Llms::detect_env() and passed in.
 * The local switches live in one option, written only by the wp-admin form.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Capabilities {

	/** Per-blog option: feature key => boolean. Not autoloaded. */
	const OPTION = 'cleo_wp_features';

	const PROTOCOL       = 1;
	const SCHEMA_VERSION = 1;

	/** Query parameters the capabilities route accepts. Core's own router key only. */
	const ALLOWED_QUERY = array( 'rest_route' );

	/**
	 * The feature keys, in the order they are reported.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array(
			'cache_purge',
			'elementor_document',
			'duplicate_draft',
			'faq_items',
			'resolve_url',
			'smartslider_alt',
			'term_description_html',
			'swiper_compat',
			'seo_fields',
			'llms_txt',
			'markdown_pages',
			'robots_sitemap',
			'xml_sitemap',
			'canonical_link',
			'favicon',
		);
	}

	/**
	 * Facts for a feature that is not built in this version.
	 *
	 * @return array
	 */
	private static function not_implemented(): array {
		return array(
			'implemented'  => false,
			'dependency'   => true,
			'version'      => true,
			'api'          => true,
			'owner'        => true,
			'permission'   => true,
			'integrations' => array(),
		);
	}

	/**
	 * Facts for a feature whose plugin has no public way to make the change.
	 * Reaching the API check means the dependency is present, so a missing
	 * dependency still reports dependency_missing first.
	 *
	 * @param bool        $active  Whether the plugin is active.
	 * @param string      $id      Integration id, lower_snake.
	 * @param string|null $version The plugin's version when it exposes one.
	 */
	private static function no_public_api( bool $active, string $id, ?string $version ): array {
		return array(
			'implemented'  => true,
			'dependency'   => $active,
			'version'      => true,
			'api'          => false,
			'owner'        => true,
			'permission'   => true,
			'integrations' => $active ? array( array( 'id' => $id, 'version' => $version, 'supported' => false ) ) : array(),
		);
	}

	/** Responsive Accordion: active, but it offers no way to save FAQ items. */
	public static function faq_items_facts(): array {
		return self::no_public_api( defined( 'wpshopmart_accordion_directory_path' ), 'responsive_accordion', null );
	}

	/** Resolving a URL needs no other plugin; only the local switch gates it. */
	public static function resolve_url_facts(): array {
		return self::always_available();
	}

	/** Term descriptions need no other plugin either; only the local switch gates them. */
	public static function term_description_facts(): array {
		return self::always_available();
	}

	/** Facts for a feature core alone provides. */
	private static function always_available(): array {
		return array(
			'implemented'  => true,
			'dependency'   => true,
			'version'      => true,
			'api'          => true,
			'owner'        => true,
			'permission'   => true,
			'integrations' => array(),
		);
	}

	/** Smart Slider 3: active, but it offers no way to set alt text. */
	public static function smartslider_alt_facts(): array {
		return self::no_public_api(
			class_exists( 'Nextend\\SmartSlider3\\PublicApi\\Project' ),
			'smart_slider_3',
			class_exists( 'Nextend\\SmartSlider3\\SmartSlider3Info' ) ? (string) \Nextend\SmartSlider3\SmartSlider3Info::$version : null
		);
	}

	/**
	 * The wire form of an integrations list: [{id, version, supported}], sorted
	 * by id, at most 32.
	 *
	 * @param array $list Entries with id, version and supported.
	 */
	public static function integrations( array $list ): array {
		$list = array_values( $list );
		usort(
			$list,
			function ( $a, $b ) {
				return strcmp( $a['id'], $b['id'] );
			}
		);
		return array_slice( $list, 0, 32 );
	}

	/**
	 * One evaluator per key, each returning the facts for that feature.
	 * A task that builds a feature's route points its key at that feature's
	 * facts() method here; until then the key is not_implemented. llms_txt
	 * has its own.
	 *
	 * @return callable[]
	 */
	public static function evaluators(): array {
		$none = array( __CLASS__, 'not_implemented' );
		// The four site-wide settings share one evaluator, keyed.
		$site = array();
		foreach ( Cleo_Site_Settings::keys() as $key ) {
			$site[ $key ] = static function ( $env = array() ) use ( $key ) {
				return Cleo_Site_Settings::facts( $key, is_array( $env ) ? $env : array() );
			};
		}
		return array_merge(
			array(
				'cache_purge'           => array( 'Cleo_Cache_Purge', 'facts' ),
				'elementor_document'    => array( 'Cleo_Elementor_Documents', 'facts' ),
				'duplicate_draft'       => $none,
				'faq_items'             => array( __CLASS__, 'faq_items_facts' ),
				'resolve_url'           => array( __CLASS__, 'resolve_url_facts' ),
				'smartslider_alt'       => array( __CLASS__, 'smartslider_alt_facts' ),
				'term_description_html' => array( __CLASS__, 'term_description_facts' ),
				'swiper_compat'         => $none,
				'seo_fields'            => array( 'Cleo_SEO_Owners', 'facts' ),
				'llms_txt'              => array( __CLASS__, 'llms_txt' ),
				'markdown_pages'        => array( __CLASS__, 'markdown_pages' ),
			),
			$site
		);
	}

	/**
	 * llms.txt is served by this version. Its one conflict is another owner of
	 * /llms.txt (a real file, an SEO plugin or another rewrite rule), passed
	 * in as $env['llms_owner'] by the caller, which is the only part that
	 * touches WordPress.
	 *
	 * @param array $env The build() environment.
	 */
	public static function llms_txt( array $env = array() ): array {
		$owner = isset( $env['llms_owner'] ) ? (string) $env['llms_owner'] : 'none';
		return array(
			'implemented'  => true,
			'dependency'   => true,
			'version'      => true,
			'api'          => true,
			'owner'        => 'none' === $owner,
			'permission'   => true,
			'integrations' => array(),
		);
	}

	/**
	 * Markdown copies need no other plugin. Elementor's Agent Ready serving
	 * them already is an owner conflict; Plain permalinks mean the web server
	 * never hands WordPress a .md address. The caller passes Cleo_Markdown::state()
	 * as $env['markdown_state'].
	 *
	 * @param array $env The build() environment.
	 */
	public static function markdown_pages( array $env = array() ): array {
		$state = isset( $env['markdown_state'] ) ? (string) $env['markdown_state'] : 'none';
		return array(
			'implemented'  => true,
			'dependency'   => true,
			'version'      => true,
			'api'          => 'plain_permalinks' !== $state,
			'owner'        => 'elementor' !== $state,
			'permission'   => true,
			'integrations' => array(),
		);
	}

	/**
	 * The first reason that applies, or null when the feature is usable.
	 *
	 * Order: not_implemented, dependency_missing, unsupported_version,
	 * unsupported_api, owner_conflict, permission_denied, disabled_locally.
	 *
	 * @param array $facts   Evaluator output.
	 * @param bool  $enabled The local switch.
	 */
	public static function reason( array $facts, bool $enabled ): ?string {
		$checks = array(
			'implemented' => 'not_implemented',
			'dependency'  => 'dependency_missing',
			'version'     => 'unsupported_version',
			'api'         => 'unsupported_api',
			'owner'       => 'owner_conflict',
			'permission'  => 'permission_denied',
		);
		foreach ( $checks as $fact => $reason ) {
			if ( empty( $facts[ $fact ] ) ) {
				return $reason;
			}
		}
		return $enabled ? null : 'disabled_locally';
	}

	/**
	 * Every key => boolean. Missing, malformed or non-boolean means false.
	 *
	 * @param object $store Cleo_Store or Cleo_Array_Store.
	 */
	public static function read_switches( $store ): array {
		$saved = $store->get( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( self::keys() as $key ) {
			$out[ $key ] = isset( $saved[ $key ] ) && true === $saved[ $key ];
		}
		return $out;
	}

	/**
	 * Keep only known keys with real boolean values. Unknown keys are dropped
	 * and so is any non-boolean value ("1", 1 and "true" are all rejected), so
	 * malformed input can never turn a switch on.
	 *
	 * @param mixed $input Raw input.
	 */
	public static function sanitize_switches( $input ): array {
		if ( ! is_array( $input ) ) {
			return array();
		}
		$out = array();
		foreach ( self::keys() as $key ) {
			if ( array_key_exists( $key, $input ) && is_bool( $input[ $key ] ) ) {
				$out[ $key ] = $input[ $key ];
			}
		}
		return $out;
	}

	/**
	 * The one writer. Only the wp-admin settings form may call it, after its
	 * own capability and nonce checks. Merges validated values over the current
	 * map and stores the result without autoload.
	 *
	 * @param object $store Cleo_Store or Cleo_Array_Store.
	 * @param mixed  $input Raw input.
	 */
	public static function write_switches( $store, $input ): array {
		$next = array_merge( self::read_switches( $store ), self::sanitize_switches( $input ) );
		$store->set( self::OPTION, $next, false );
		return $next;
	}

	/** True when the request carries a query parameter the route does not accept. */
	public static function has_unknown_params( array $query ): bool {
		return (bool) array_diff( array_keys( $query ), self::ALLOWED_QUERY );
	}

	/**
	 * One feature's entry in the response. The shape is closed: exactly these
	 * keys, nothing site-specific.
	 *
	 * @param string $key     Feature key.
	 * @param bool   $enabled The local switch.
	 * @param array  $env     Facts passed through to the key's evaluator.
	 */
	public static function feature( string $key, bool $enabled, array $env = array() ): array {
		$evaluators = static::evaluators();
		$facts      = isset( $evaluators[ $key ] ) ? call_user_func( $evaluators[ $key ], $env ) : self::not_implemented();
		$reason     = self::reason( $facts, $enabled );
		$checks     = array( 'implemented', 'dependency', 'version', 'api', 'owner', 'permission' );
		$available  = true;
		foreach ( $checks as $fact ) {
			$available = $available && ! empty( $facts[ $fact ] );
		}
		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'available'      => $available,
			'enabled'        => $enabled,
			'reason'         => $reason,
			'integrations'   => self::integrations( isset( $facts['integrations'] ) ? $facts['integrations'] : array() ),
			// An object, not a list: an empty PHP array would encode as [].
			'details'        => isset( $facts['details'] ) ? (object) $facts['details'] : new stdClass(),
		);
	}

	/**
	 * The full response body.
	 *
	 * @param object $store Cleo_Store or Cleo_Array_Store.
	 * @param array  $env   plugin_version, wordpress_version, home_url, site_url, blog_id, multisite,
	 *                      and optionally llms_owner (Cleo_Llms::owner()) and
	 *                      markdown_state (Cleo_Markdown::state()).
	 */
	public static function build( $store, array $env ): array {
		$switches = self::read_switches( $store );
		$features = array();
		foreach ( self::keys() as $key ) {
			$features[ $key ] = self::feature( $key, $switches[ $key ], $env );
		}
		return array(
			'protocol'          => self::PROTOCOL,
			'plugin_version'    => (string) $env['plugin_version'],
			'wordpress_version' => (string) $env['wordpress_version'],
			'site'              => array(
				'home_url'  => (string) $env['home_url'],
				'site_url'  => (string) $env['site_url'],
				'blog_id'   => (int) $env['blog_id'],
				'multisite' => (bool) $env['multisite'],
			),
			'features'          => $features,
		);
	}
}
