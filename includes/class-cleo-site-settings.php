<?php
/**
 * Site-wide settings CLEO can store (1.6.0): the four keys, their values, their
 * hashes, the conflicts that block them and the capability facts.
 *
 * Each key is a fix the backend used to push into Code Snippets as PHP. Here
 * the backend sends a typed value, this plugin stores it in one option per
 * key, and Cleo_Site_Settings_Render applies it through a core hook. Nothing
 * here writes a file, a core option or another plugin's setting, and the
 * conflict checks only read state that is already loaded.
 *
 * A value is null (off, the option does not exist) or exactly the object for
 * its key. Anything else found in the option is treated as off.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Site_Settings {

	/** Feature key => the per-blog option holding its value. Autoloaded: the front end reads them on every request. */
	const OPTIONS = array(
		'robots_sitemap' => 'cleo_site_robots_sitemap',
		'xml_sitemap'    => 'cleo_site_xml_sitemap',
		'canonical_link' => 'cleo_site_canonical_link',
		'favicon'        => 'cleo_site_favicon',
	);

	/** The only sitemap addresses robots_sitemap may announce, relative to the home URL. */
	const SITEMAP_PATHS = array( 'wp-sitemap.xml', 'sitemap_index.xml', 'sitemap.xml' );

	/**
	 * Conflict tokens per key. A blocking token makes the feature unavailable
	 * (owner_conflict) and dormant when rendering. A non-blocking token keeps the
	 * feature available but refuses turning the setting on.
	 */
	const TOKENS = array(
		'robots_sitemap' => array(
			'blocking'     => array( 'robots_file', 'subfolder_install', 'plain_permalinks' ),
			'non_blocking' => array( 'search_engines_discouraged' ),
		),
		'xml_sitemap'    => array(
			'blocking'     => array( 'seo_plugin', 'sitemap_plugin' ),
			'non_blocking' => array( 'search_engines_discouraged' ),
		),
		'canonical_link' => array(
			'blocking'     => array( 'seo_plugin' ),
			'non_blocking' => array(),
		),
		'favicon'        => array(
			'blocking'     => array(),
			'non_blocking' => array( 'no_site_icon' ),
		),
	);

	/** Most conflict tokens a record lists. */
	const MAX_CONFLICTS = 8;

	/**
	 * The class that says which SEO plugin is active. Tests point this at a
	 * subclass that chooses the active plugins.
	 *
	 * @var string
	 */
	public static $owners = 'Cleo_SEO_Owners';

	/**
	 * Tests set this to choose the environment env_for() answers with.
	 *
	 * @var array|null
	 */
	public static $env_override = null;

	/** @return string[] */
	public static function keys(): array {
		return array_keys( self::OPTIONS );
	}

	public static function is_key( $key ): bool {
		return is_string( $key ) && isset( self::OPTIONS[ $key ] );
	}

	// -------------------------------------------------------------------------
	// Values and storage
	// -------------------------------------------------------------------------

	/** Whether $value is exactly the object this key stores (null is not a value). */
	public static function valid_value( string $key, $value ): bool {
		if ( ! self::is_key( $key ) || ! is_array( $value ) || 1 !== count( $value ) ) {
			return false;
		}
		if ( 'robots_sitemap' === $key ) {
			return isset( $value['sitemap_path'] ) && is_string( $value['sitemap_path'] ) && in_array( $value['sitemap_path'], self::SITEMAP_PATHS, true );
		}
		return isset( $value['enabled'] ) && true === $value['enabled'];
	}

	/**
	 * The schema of a POST's `value`: null or this key's object, closed.
	 *
	 * @return array
	 */
	public static function value_schema( string $key ): array {
		if ( 'robots_sitemap' === $key ) {
			$property = array(
				'sitemap_path' => array(
					'type' => 'string',
					'enum' => self::SITEMAP_PATHS,
				),
			);
			$required = 'sitemap_path';
		} else {
			$property = array(
				'enabled' => array(
					'type' => 'boolean',
					'enum' => array( true ),
				),
			);
			$required = 'enabled';
		}
		return array(
			'type'                 => 'object',
			'nullable'             => true,
			'required'             => array( $required ),
			'additionalProperties' => false,
			'properties'           => $property,
		);
	}

	/**
	 * The stored value, or null when off or when the option fails its schema.
	 *
	 * @param object $store Cleo_Store or Cleo_Array_Store.
	 */
	public static function read( $store, string $key ): ?array {
		if ( ! self::is_key( $key ) ) {
			return null;
		}
		$value = $store->get( self::OPTIONS[ $key ], null );
		return self::valid_value( $key, $value ) ? $value : null;
	}

	/**
	 * Store a value, or delete the option for null. Only the change adapter calls this.
	 *
	 * @param object     $store Cleo_Store or Cleo_Array_Store.
	 * @param array|null $value A valid value, or null for off.
	 */
	public static function write( $store, string $key, ?array $value ): void {
		if ( ! self::is_key( $key ) ) {
			return;
		}
		if ( null === $value ) {
			$store->delete( self::OPTIONS[ $key ] );
			return;
		}
		$store->set( self::OPTIONS[ $key ], $value, true );
	}

	/**
	 * The hash the backend sends back as expected_hash: SHA-256 of
	 * "blog_id\nkey\nJSON(value)", object keys sorted, null as `null`. The
	 * backend never computes it.
	 *
	 * @param array|null $value The stored value, or null.
	 */
	public static function hash_for( int $blog_id, string $key, ?array $value ): string {
		if ( null !== $value ) {
			ksort( $value, SORT_STRING );
		}
		return hash( 'sha256', $blog_id . "\n" . $key . "\n" . wp_json_encode( $value, JSON_UNESCAPED_SLASHES ) );
	}

	// -------------------------------------------------------------------------
	// Conflicts
	// -------------------------------------------------------------------------

	/**
	 * Whether a conflict token applies in an environment. A fact the
	 * environment does not carry means the token does not apply.
	 *
	 * @param array  $env Facts from env_for().
	 * @param string $key The feature key the token is checked for.
	 */
	public static function token_applies( string $token, array $env, string $key = '' ): bool {
		switch ( $token ) {
			case 'robots_file':
				return ! empty( $env['robots_file'] );
			case 'subfolder_install':
				return ! empty( $env['subfolder'] );
			case 'plain_permalinks':
				return ! empty( $env['plain_permalinks'] );
			case 'search_engines_discouraged':
				return ! empty( $env['discouraged'] );
			case 'seo_plugin':
				// An SEO owner, or for canonical_link a plugin or theme printing its own canonical.
				return ( isset( $env['seo_owner'] ) && 'none' !== $env['seo_owner'] )
					|| ( 'canonical_link' === $key && ! empty( $env['canonical_printers'] ) );
			case 'sitemap_plugin':
				return ! empty( $env['jetpack_sitemaps'] ) || ! empty( $env['sitemap_plugins'] );
			case 'no_site_icon':
				return isset( $env['site_icon'] ) && ! $env['site_icon'];
		}
		return false;
	}

	/**
	 * Blocking tokens that apply to a key, sorted.
	 *
	 * @param array $env Facts from env_for().
	 * @return string[]
	 */
	public static function blocking( string $key, array $env ): array {
		return self::applying( $key, 'blocking', $env );
	}

	/**
	 * Non-blocking tokens that apply to a key, sorted.
	 *
	 * @param array $env Facts from env_for().
	 * @return string[]
	 */
	public static function non_blocking( string $key, array $env ): array {
		return self::applying( $key, 'non_blocking', $env );
	}

	/**
	 * Every token that applies, sorted, at most MAX_CONFLICTS.
	 *
	 * @param array $env Facts from env_for().
	 * @return string[]
	 */
	public static function conflicts( string $key, array $env ): array {
		$all = array_merge( self::blocking( $key, $env ), self::non_blocking( $key, $env ) );
		sort( $all, SORT_STRING );
		return array_slice( $all, 0, self::MAX_CONFLICTS );
	}

	private static function applying( string $key, string $kind, array $env ): array {
		$found = array();
		if ( self::is_key( $key ) ) {
			foreach ( self::TOKENS[ $key ][ $kind ] as $token ) {
				if ( self::token_applies( $token, $env, $key ) ) {
					$found[] = $token;
				}
			}
		}
		sort( $found, SORT_STRING );
		return $found;
	}

	/**
	 * The facts the key's tokens read, gathered from WordPress. Reads only; the
	 * filesystem is touched only for robots_sitemap, and only for the home path
	 * and document root.
	 *
	 * @return array {robots_file?, subfolder?, plain_permalinks?, discouraged?, seo_owner?,
	 *               seo_plugins?, canonical_printers?, jetpack_sitemaps?, jetpack_version?,
	 *               sitemap_plugins?, site_icon?}
	 */
	public static function env_for( string $key ): array {
		if ( null !== self::$env_override ) {
			return self::$env_override;
		}
		$env = array();
		if ( ! self::is_key( $key ) ) {
			return $env;
		}
		$tokens = array_merge( self::TOKENS[ $key ]['blocking'], self::TOKENS[ $key ]['non_blocking'] );
		foreach ( $tokens as $token ) {
			switch ( $token ) {
				case 'robots_file':
					$env['robots_file'] = self::root_file_present( 'robots.txt' );
					break;
				case 'subfolder_install':
					$env['subfolder'] = self::home_in_subfolder();
					break;
				case 'plain_permalinks':
					$env['plain_permalinks'] = '' === (string) get_option( 'permalink_structure', '' );
					break;
				case 'search_engines_discouraged':
					$env['discouraged'] = '0' === (string) get_option( 'blog_public', '1' );
					break;
				case 'seo_plugin':
					$owners             = self::$owners;
					$env['seo_owner']   = $owners::owner();
					$env['seo_plugins'] = $owners::detected();
					if ( 'canonical_link' === $key ) {
						$env['canonical_printers'] = Cleo_SEO_Neighbours::canonical_printers();
					}
					break;
				case 'sitemap_plugin':
					$env['jetpack_sitemaps'] = self::jetpack_sitemaps_on();
					$env['jetpack_version']  = defined( 'JETPACK__VERSION' ) ? (string) JETPACK__VERSION : null;
					$env['sitemap_plugins']  = self::sitemap_plugins();
					break;
				case 'no_site_icon':
					$env['site_icon'] = (bool) has_site_icon();
					break;
			}
		}
		return $env;
	}

	/**
	 * Sitemap plugins besides Jetpack, id => version (null when none is exposed).
	 * XML Sitemap & Google News extends or replaces core's sitemap, and XML
	 * Sitemap Generator for Google serves its own /sitemap.xml.
	 */
	private static function sitemap_plugins(): array {
		$out = array();
		if ( defined( 'XMLSF_VERSION' ) ) {
			$out['xml_sitemap_feed'] = (string) XMLSF_VERSION;
		}
		if ( class_exists( 'GoogleSitemapGeneratorLoader', false ) ) {
			$out['google_sitemap_generator'] = null;
		}
		return $out;
	}

	/** Jetpack with its sitemaps module on, read through Jetpack's own static method, never autoloading it. */
	private static function jetpack_sitemaps_on(): bool {
		try {
			return class_exists( 'Jetpack', false ) && method_exists( 'Jetpack', 'is_module_active' ) && true === (bool) Jetpack::is_module_active( 'sitemaps' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Whether the home URL has a path (a subfolder install). */
	public static function home_in_subfolder(): bool {
		$path = wp_parse_url( home_url(), PHP_URL_PATH );
		return is_string( $path ) && '' !== trim( $path, '/' );
	}

	/**
	 * Whether a real file of this name sits in the home path or the document
	 * root. The web server serves it and WordPress never runs.
	 */
	public static function root_file_present( string $name ): bool {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$dirs = array( get_home_path() );
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$dirs[] = sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) );
		}
		foreach ( $dirs as $dir ) {
			if ( '' !== $dir && file_exists( trailingslashit( $dir ) . $name ) ) {
				return true;
			}
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// Capability facts
	// -------------------------------------------------------------------------

	/**
	 * The facts Cleo_Capabilities reports for one key. A blocking token is an
	 * owner conflict; non-blocking tokens only appear in details.conflicts.
	 *
	 * @param string $key Feature key.
	 * @param array  $env The build() environment; `site_settings` may carry gathered facts.
	 */
	public static function facts( string $key, array $env = array() ): array {
		$site   = isset( $env['site_settings'] ) && is_array( $env['site_settings'] ) ? $env['site_settings'] : self::env_for( $key );
		$active = null !== self::read( cleo_store(), $key );
		return array(
			'implemented'  => true,
			'dependency'   => true,
			'version'      => true,
			'api'          => true,
			'owner'        => array() === self::blocking( $key, $site ),
			'permission'   => true,
			'integrations' => self::integrations( $key, $site ),
			'details'      => array(
				'active'    => $active,
				'conflicts' => self::conflicts( $key, $site ),
			),
		);
	}

	/**
	 * The active plugins behind a conflict, as {id, version, supported: false}.
	 *
	 * @param array $site Facts from env_for().
	 */
	private static function integrations( string $key, array $site ): array {
		$out    = array();
		$tokens = self::blocking( $key, $site );
		if ( in_array( 'seo_plugin', $tokens, true ) ) {
			$named = array();
			$seo   = isset( $site['seo_plugins'] ) && is_array( $site['seo_plugins'] ) ? $site['seo_plugins'] : array();
			foreach ( $seo as $plugin ) {
				$named[] = (string) $plugin['id'];
				$out[]   = array(
					'id'        => (string) $plugin['id'],
					'version'   => isset( $plugin['version'] ) ? $plugin['version'] : null,
					'supported' => false,
				);
			}
			$printers = 'canonical_link' === $key && isset( $site['canonical_printers'] ) && is_array( $site['canonical_printers'] ) ? $site['canonical_printers'] : array();
			foreach ( $printers as $id ) {
				if ( ! in_array( (string) $id, $named, true ) ) {
					$out[] = array(
						'id'        => (string) $id,
						'version'   => null,
						'supported' => false,
					);
				}
			}
		}
		if ( in_array( 'sitemap_plugin', $tokens, true ) ) {
			$plugins = isset( $site['sitemap_plugins'] ) && is_array( $site['sitemap_plugins'] ) ? $site['sitemap_plugins'] : array();
			if ( ! empty( $site['jetpack_sitemaps'] ) ) {
				$plugins['jetpack'] = isset( $site['jetpack_version'] ) ? $site['jetpack_version'] : null;
			}
			ksort( $plugins );
			foreach ( $plugins as $id => $version ) {
				$out[] = array(
					'id'        => (string) $id,
					'version'   => is_string( $version ) ? $version : null,
					'supported' => false,
				);
			}
		}
		return $out;
	}

	/** The URLs a change to this key can alter, for the receipt and the cache purge. */
	public static function affected_urls( string $key ): array {
		switch ( $key ) {
			case 'robots_sitemap':
				return array( home_url( '/robots.txt' ) );
			case 'xml_sitemap':
				// Core adds its own Sitemap line to robots.txt when its sitemaps are on.
				return array( home_url( '/wp-sitemap.xml' ), home_url( '/robots.txt' ) );
			case 'canonical_link':
			case 'favicon':
				return array( home_url( '/' ) );
		}
		return array();
	}
}
