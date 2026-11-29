<?php
/**
 * SEO plugins and themes CLEO has no adapter for, and which of the three
 * fields (title, description, canonical) each prints right now.
 *
 * A neighbour that prints all three owns the fields like any SEO plugin, so
 * Cleo_SEO_Owners reports it and nothing is written. A neighbour that prints
 * some leaves the rest to CLEO's own storage: Cleo_SEO_Core stops supporting
 * the fields in taken(), so CLEO neither stores nor prints a second tag.
 *
 * Each decider reads the vendor's own stored setting the way the vendor reads
 * it (verified against each plugin's source, 2026-11-28). A setting CLEO
 * cannot read means "prints nothing": a wrong guess must leave CLEO as it was,
 * never switch it off where the neighbour prints nothing. Genesis, Divi and
 * Avada are paid themes and were checked against their documentation only.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Neighbours {

	const IDS = array( 'avada', 'divi', 'genesis', 'jetpack_seo', 'slim_seo', 'smartcrawl', 'squirrly' );

	/** Slim SEO's feature keys for the three fields (src/Settings/Settings.php). */
	const SLIM_SEO_FEATURES = array(
		'canonical'   => 'canonical_url',
		'description' => 'meta_description',
		'title'       => 'meta_title',
	);

	/** Squirrly's per-field switches, each on by default once `sq_auto_metas` is on (classes/helpers/Tools.php). */
	const SQUIRRLY_SWITCHES = array(
		'canonical'   => 'sq_auto_canonical',
		'description' => 'sq_auto_description',
		'title'       => 'sq_auto_title',
	);

	/** Divi's theme options that print each field, per kind of page. */
	const DIVI_OPTIONS = array(
		'canonical'   => array( 'divi_seo_home_canonical', 'divi_seo_single_canonical', 'divi_seo_index_canonical' ),
		'description' => array( 'divi_seo_home_description', 'divi_seo_single_description', 'divi_seo_index_description' ),
		'title'       => array( 'divi_seo_home_title', 'divi_seo_single_title', 'divi_seo_index_title' ),
	);

	/**
	 * Tests set id => fields here to replace the probe.
	 *
	 * @var array<string,string[]>|null
	 */
	public static $override = null;

	/**
	 * The probe's answer for the rest of the request, kept once init has run:
	 * before init, plugins may still be loading and the answer can still change.
	 *
	 * @var array<string,string[]>|null
	 */
	private static $probed = null;

	/**
	 * Neighbours printing at least one field, id => sorted fields, sorted by id.
	 *
	 * @return array<string,string[]>
	 */
	public static function printed(): array {
		$all = null !== self::$override ? self::$override : self::probed();
		$out = array();
		foreach ( $all as $id => $fields ) {
			$fields = array_values( array_intersect( Cleo_SEO_Core::FIELDS, (array) $fields ) );
			sort( $fields, SORT_STRING );
			if ( array() !== $fields ) {
				$out[ $id ] = $fields;
			}
		}
		ksort( $out );
		return $out;
	}

	/** @return string[] Neighbours printing every field: owners without an adapter. */
	public static function full(): array {
		$out = array();
		foreach ( self::printed() as $id => $fields ) {
			if ( count( $fields ) === count( Cleo_SEO_Core::FIELDS ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** @return string[] Neighbours printing some fields but not all. */
	public static function partial(): array {
		return array_values( array_diff( array_keys( self::printed() ), self::full() ) );
	}

	/** @return string[] Fields printed by partial neighbours, sorted: CLEO leaves these alone. */
	public static function taken(): array {
		$printed = self::printed();
		$out     = array();
		foreach ( self::partial() as $id ) {
			$out = array_merge( $out, $printed[ $id ] );
		}
		$out = array_values( array_unique( $out ) );
		sort( $out, SORT_STRING );
		return $out;
	}

	/** @return string[] Neighbours that print a canonical link. */
	public static function canonical_printers(): array {
		$out = array();
		foreach ( self::printed() as $id => $fields ) {
			if ( in_array( 'canonical', $fields, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	// -------------------------------------------------------------------------
	// Deciders: the vendor's stored setting in, sorted fields out.
	// -------------------------------------------------------------------------

	/**
	 * Slim SEO: its `features` list, or its defaults (every field) when the
	 * list is missing or empty, as Slim SEO's is_feature_active() reads it.
	 *
	 * @param mixed $option The `slim_seo` option.
	 */
	public static function slim_seo_fields( $option ): array {
		$features = is_array( $option ) && ! empty( $option['features'] ) && is_array( $option['features'] ) ? $option['features'] : array_values( self::SLIM_SEO_FEATURES );
		$out      = array();
		foreach ( self::SLIM_SEO_FEATURES as $field => $feature ) {
			if ( in_array( $feature, $features, true ) ) {
				$out[] = $field;
			}
		}
		return self::sorted( $out );
	}

	/**
	 * SmartCrawl: its on-page module prints all three, on unless switched off.
	 *
	 * @param mixed $options The `wds_settings_options` option.
	 */
	public static function smartcrawl_fields( $options ): array {
		$on = ! is_array( $options ) || ! array_key_exists( 'onpage', $options ) || ! empty( $options['onpage'] );
		return $on ? self::sorted( Cleo_SEO_Core::FIELDS ) : array();
	}

	/**
	 * Squirrly SEO: nothing until `sq_auto_metas` is on (off by default), then
	 * each field by its own switch (on by default).
	 *
	 * @param mixed $raw The `sq_options` option: JSON, or an array.
	 */
	public static function squirrly_fields( $raw ): array {
		$options = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $options ) || empty( $options['sq_auto_metas'] ) ) {
			return array();
		}
		$out = array();
		foreach ( self::SQUIRRLY_SWITCHES as $field => $key ) {
			if ( ! array_key_exists( $key, $options ) || ! empty( $options[ $key ] ) ) {
				$out[] = $field;
			}
		}
		return self::sorted( $out );
	}

	/**
	 * Jetpack's SEO tools: a description, plus a title when custom title
	 * formats are set. Nothing when Jetpack has switched its own SEO output off
	 * (it does beside Yoast, Rank Math, Slim SEO and others).
	 *
	 * @param mixed $title_formats The `advanced_seo_title_formats` option.
	 */
	public static function jetpack_fields( bool $module_active, bool $disabled, $title_formats ): array {
		if ( ! $module_active || $disabled ) {
			return array();
		}
		return self::sorted( is_array( $title_formats ) && array() !== array_filter( $title_formats ) ? array( 'description', 'title' ) : array( 'description' ) );
	}

	/**
	 * Genesis always prints its own canonical (genesis_canonical replaces
	 * core's) unless it has turned its SEO off, which it does when it detects
	 * an SEO plugin. It prints a title or description only when one is set, so
	 * those stay CLEO's. Null, an unknown state, prints nothing.
	 */
	public static function genesis_fields( ?bool $seo_disabled ): array {
		return false === $seo_disabled ? array( 'canonical' ) : array();
	}

	/**
	 * Divi prints a field only where its own SEO option for it is "on", and
	 * stands down beside an SEO plugin.
	 *
	 * @param mixed $options            The `et_divi` option.
	 * @param bool  $seo_plugin_active  Whether an SEO plugin CLEO writes through is loaded.
	 */
	public static function divi_fields( $options, bool $seo_plugin_active = false ): array {
		if ( $seo_plugin_active || ! is_array( $options ) ) {
			return array();
		}
		$out = array();
		foreach ( self::DIVI_OPTIONS as $field => $keys ) {
			foreach ( $keys as $key ) {
				if ( isset( $options[ $key ] ) && 'on' === $options[ $key ] ) {
					$out[] = $field;
					break;
				}
			}
		}
		return self::sorted( $out );
	}

	/**
	 * Avada's meta description switch could not be confirmed from its public
	 * documentation, so Avada counts as printing nothing until it is.
	 *
	 * @param mixed $options Avada's theme options.
	 */
	public static function avada_fields( $options ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- kept so the rule can be filled in without a signature change.
		return array();
	}

	// -------------------------------------------------------------------------
	// Probe
	// -------------------------------------------------------------------------

	/** probe(), read once per request after init (render reads it for every field). */
	private static function probed(): array {
		if ( null !== self::$probed ) {
			return self::$probed;
		}
		$all = self::probe();
		if ( function_exists( 'did_action' ) && did_action( 'init' ) ) {
			self::$probed = $all;
		}
		return $all;
	}

	/** Every neighbour that is loaded, id => fields. Reads loaded code and options only. */
	private static function probe(): array {
		$out = array();
		try {
			if ( defined( 'SLIM_SEO_VER' ) ) {
				$out['slim_seo'] = self::slim_seo_fields( get_option( 'slim_seo' ) );
			}
			// Its version constant only exists after init, so detect the class.
			if ( class_exists( '\\SmartCrawl\\SmartCrawl', false ) ) {
				$out['smartcrawl'] = self::smartcrawl_fields( get_option( 'wds_settings_options' ) );
			}
			if ( defined( 'SQ_VERSION' ) ) {
				$out['squirrly'] = self::squirrly_fields( get_option( 'sq_options' ) );
			}
			if ( defined( 'JETPACK__VERSION' ) && class_exists( 'Jetpack', false ) && method_exists( 'Jetpack', 'is_module_active' ) ) {
				$out['jetpack_seo'] = self::jetpack_fields(
					true === (bool) Jetpack::is_module_active( 'seo-tools' ),
					true === (bool) apply_filters( 'jetpack_disable_seo_tools', false ),
					get_option( 'advanced_seo_title_formats', array() )
				);
			}
			if ( function_exists( 'genesis' ) ) {
				$out['genesis'] = self::genesis_fields( function_exists( 'genesis_seo_disabled' ) ? (bool) genesis_seo_disabled() : null );
			}
			if ( function_exists( 'get_template' ) && 'Divi' === get_template() ) {
				$out['divi'] = self::divi_fields( get_option( 'et_divi' ), self::adapter_plugin_loaded() );
			}
			if ( defined( 'AVADA_VERSION' ) ) {
				$out['avada'] = self::avada_fields( get_option( 'fusion_options' ) );
			}
		} catch ( \Throwable $e ) {
			return array();
		}
		return $out;
	}

	/** An SEO plugin CLEO has an adapter for is loaded (read from constants, never Cleo_SEO_Owners, which calls back here). */
	private static function adapter_plugin_loaded(): bool {
		foreach ( array( 'WPSEO_VERSION', 'RANK_MATH_VERSION', 'AIOSEO_VERSION', 'SEOPRESS_VERSION', 'THE_SEO_FRAMEWORK_VERSION' ) as $constant ) {
			if ( defined( $constant ) ) {
				return true;
			}
		}
		return false;
	}

	private static function sorted( array $fields ): array {
		$fields = array_values( $fields );
		sort( $fields, SORT_STRING );
		return $fields;
	}
}
