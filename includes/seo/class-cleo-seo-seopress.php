<?php
/**
 * SEOPress adapter: writes a page's title, description and canonical into
 * SEOPress's own meta keys and its titles option.
 *
 * Posts and terms use `_seopress_titles_title`, `_seopress_titles_desc` and
 * `_seopress_robots_canonical` meta through the core metadata functions (not
 * SEOPress's REST save, which only sanitises and stores the same meta). The
 * latest-posts home page uses two keys of `seopress_titles_option_name`; every
 * other key in it is left alone. When SEOPress's Titles module is off it prints
 * no title or description, so callers check titles_enabled() and report
 * owner_output_disabled; this class never switches the module on.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_SEOPress implements Cleo_SEO_Adapter {

	/**
	 * The oldest release run through the integration harness, and the next
	 * major, which is refused until it has been run too (Cleo_Vendor_Gate).
	 */
	const MIN_VERSION   = '10.4';
	const BELOW_VERSION = '11.0';

	/** The one SEOPress call; its fields are written through core metadata (Cleo_Vendor_Gate::missing). */
	const API = array(
		'seopress_get_toggle_option()',
	);

	const OPTION_TITLES = 'seopress_titles_option_name';

	const META_KEYS = array(
		'title'       => '_seopress_titles_title',
		'description' => '_seopress_titles_desc',
		'canonical'   => '_seopress_robots_canonical',
	);
	const HOME_KEYS = array(
		'title'       => 'seopress_titles_home_site_title',
		'description' => 'seopress_titles_home_site_desc',
	);

	public static function supported_version( ?string $version ): bool {
		return Cleo_Vendor_Gate::in_bounds( $version, self::MIN_VERSION, self::BELOW_VERSION );
	}

	/** The names in API this install does not define. */
	public static function api_missing(): array {
		return Cleo_Vendor_Gate::missing( self::API );
	}

	/** Whether SEOPress's Titles module is on (its own toggle, '1' only). */
	public static function titles_enabled(): bool {
		return function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( 'titles' );
	}

	public function id(): string {
		return 'seopress';
	}

	public function version(): ?string {
		return defined( 'SEOPRESS_VERSION' ) ? (string) SEOPRESS_VERSION : null;
	}

	public function supports( string $kind, ?string $subtype, string $field ): bool {
		if ( ! in_array( $field, Cleo_SEO_Core::FIELDS, true ) ) {
			return false;
		}
		if ( 'home' === $kind ) {
			return isset( self::HOME_KEYS[ $field ] );
		}
		return 'post' === $kind || 'term' === $kind;
	}

	public function read( array $target ): array {
		$out  = array();
		$home = 'home' === $target['kind'] ? $this->titles_option() : array();
		foreach ( Cleo_SEO_Core::FIELDS as $field ) {
			$out[ $field ] = array( 'exists' => false, 'value' => null );
			if ( ! $this->supports( $target['kind'], $target['subtype'], $field ) ) {
				continue;
			}
			if ( 'home' === $target['kind'] ) {
				$key = self::HOME_KEYS[ $field ];
				if ( array_key_exists( $key, $home ) && is_string( $home[ $key ] ) ) {
					$out[ $field ] = array( 'exists' => true, 'value' => $home[ $key ] );
				}
				continue;
			}
			// The list form tells an absent key from one holding ''.
			$rows = 'post' === $target['kind']
				? get_post_meta( (int) $target['id'], self::META_KEYS[ $field ] )
				: get_term_meta( (int) $target['id'], self::META_KEYS[ $field ] );
			if ( is_array( $rows ) && array() !== $rows && is_string( $rows[0] ) ) {
				$out[ $field ] = array( 'exists' => true, 'value' => $rows[0] );
			}
		}
		return $out;
	}

	public function write( array $target, array $fields ): void {
		$home = 'home' === $target['kind'] ? $this->titles_option() : null;
		$set  = false;
		foreach ( $fields as $field => $value ) {
			if ( ! $this->supports( $target['kind'], $target['subtype'], $field ) ) {
				continue;
			}
			if ( null !== $home ) {
				$home[ self::HOME_KEYS[ $field ] ] = null === $value ? '' : $value;
				$set                               = true;
				continue;
			}
			$key = self::META_KEYS[ $field ];
			$id  = (int) $target['id'];
			if ( null === $value ) {
				'post' === $target['kind'] ? delete_post_meta( $id, $key ) : delete_term_meta( $id, $key );
			} else {
				// Core unslashes meta on write, so slash to keep backslashes intact.
				'post' === $target['kind'] ? update_post_meta( $id, $key, wp_slash( $value ) ) : update_term_meta( $id, $key, wp_slash( $value ) );
			}
		}
		if ( $set ) {
			// Existing option: update_option keeps its autoload flag.
			update_option( self::OPTION_TITLES, $home );
		}
	}

	public function aux_read( array $target, array $fields ): array {
		return array();
	}

	public function aux_write( array $target, array $aux ): void {
	}

	/** SEOPress adds no per-field capability beyond editing the page. */
	public function capability_ok( array $target, array $fields ): bool {
		return true;
	}

	public function extra_lock( array $target ): ?string {
		return 'home' === $target['kind'] ? 'option:' . self::OPTION_TITLES : null;
	}

	private function titles_option(): array {
		$value = get_option( self::OPTION_TITLES, array() );
		return is_array( $value ) ? $value : array();
	}
}
