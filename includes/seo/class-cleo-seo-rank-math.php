<?php
/**
 * Rank Math adapter: writes a page's title, description and canonical into
 * Rank Math's own meta keys and its titles option.
 *
 * Posts and terms use `rank_math_title`, `rank_math_description` and
 * `rank_math_canonical_url` meta. The latest-posts home page uses two keys of
 * the `rank-math-options-titles` option; every other key in it is left alone.
 * Robots are never read or written here.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Rank_Math implements Cleo_SEO_Adapter {

	/**
	 * The oldest release run through the integration harness, and the next
	 * major, which is refused until it has been run too (Cleo_Vendor_Gate).
	 */
	const MIN_VERSION   = '1.0.281';
	const BELOW_VERSION = '2.0';

	/** The one Rank Math call; its fields are written through core metadata (Cleo_Vendor_Gate::missing). */
	const API = array(
		'RankMath\\Helper::is_module_active',
	);

	const OPTION_TITLES = 'rank-math-options-titles';

	const META_KEYS = array(
		'title'       => 'rank_math_title',
		'description' => 'rank_math_description',
		'canonical'   => 'rank_math_canonical_url',
	);
	const HOME_KEYS = array(
		'title'       => 'homepage_title',
		'description' => 'homepage_description',
	);

	public static function supported_version( ?string $version ): bool {
		return Cleo_Vendor_Gate::in_bounds( $version, self::MIN_VERSION, self::BELOW_VERSION );
	}

	/** The names in API this install does not define. */
	public static function api_missing(): array {
		return Cleo_Vendor_Gate::missing( self::API );
	}

	public function id(): string {
		return 'rank_math';
	}

	public function version(): ?string {
		return defined( 'RANK_MATH_VERSION' ) ? (string) RANK_MATH_VERSION : null;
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
		foreach ( $fields as $field => $value ) {
			if ( ! $this->supports( $target['kind'], $target['subtype'], $field ) ) {
				continue;
			}
			if ( null !== $home ) {
				$home[ self::HOME_KEYS[ $field ] ] = null === $value ? '' : $value;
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
		if ( null !== $home ) {
			// Existing option: update_option keeps its autoload flag.
			update_option( self::OPTION_TITLES, $home );
		}
	}

	public function aux_read( array $target, array $fields ): array {
		return array();
	}

	public function aux_write( array $target, array $aux ): void {
	}

	/** Rank Math only checks these capabilities while its role manager module is on. */
	public function capability_ok( array $target, array $fields ): bool {
		if ( ! class_exists( '\RankMath\Helper' ) || ! \RankMath\Helper::is_module_active( 'role-manager', false ) ) {
			return true;
		}
		if ( array_key_exists( 'title', $fields ) || array_key_exists( 'description', $fields ) ) {
			if ( ! current_user_can( 'rank_math_onpage_general' ) ) {
				return false;
			}
		}
		return ! array_key_exists( 'canonical', $fields ) || current_user_can( 'rank_math_onpage_advanced' );
	}

	public function extra_lock( array $target ): ?string {
		return 'home' === $target['kind'] ? 'option:' . self::OPTION_TITLES : null;
	}

	private function titles_option(): array {
		$value = get_option( self::OPTION_TITLES, array() );
		return is_array( $value ) ? $value : array();
	}
}
