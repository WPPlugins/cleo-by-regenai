<?php
/**
 * Yoast SEO adapter: writes a page's title, description and canonical into
 * Yoast's own storage, through Yoast's own classes, never by SQL.
 *
 * Posts use WPSEO_Meta (`_yoast_wpseo_*` meta). Terms live inside the
 * `wpseo_taxonomy_meta` option and are saved as a whole map. The latest-posts
 * home page uses two keys of `wpseo_titles`.
 *
 * Yoast keeps no empty override: an empty string is its "unset", so an absent
 * value and an empty one both read as `exists => false`.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Yoast implements Cleo_SEO_Adapter {

	/**
	 * The oldest release run through the integration harness. No ceiling:
	 * Yoast's first number is a release counter, not a major version, so
	 * the API check and the server's refusals guard new releases instead.
	 */
	const MIN_VERSION   = '28.8';
	const BELOW_VERSION = null;

	/**
	 * What posts and the home page call (Cleo_Vendor_Gate::missing). Terms
	 * need more, checked by has_term_watcher(), and are unsupported without it.
	 */
	const API = array(
		'WPSEO_Meta::get_value',
		'WPSEO_Meta::set_value',
		'WPSEO_Meta::delete',
		'WPSEO_Options::get',
		'WPSEO_Options::set',
	);

	const POST_KEYS = array(
		'title'       => 'title',
		'description' => 'metadesc',
		'canonical'   => 'canonical',
	);
	const TERM_KEYS = array(
		'title'       => 'wpseo_title',
		'description' => 'wpseo_desc',
		'canonical'   => 'wpseo_canonical',
	);
	const HOME_KEYS = array(
		'title'       => 'title-home-wpseo',
		'description' => 'metadesc-home-wpseo',
	);

	public static function supported_version( ?string $version ): bool {
		return Cleo_Vendor_Gate::in_bounds( $version, self::MIN_VERSION, self::BELOW_VERSION );
	}

	/** The names in API this install does not define. */
	public static function api_missing(): array {
		return Cleo_Vendor_Gate::missing( self::API );
	}

	public function id(): string {
		return 'yoast';
	}

	public function version(): ?string {
		return defined( 'WPSEO_VERSION' ) ? (string) WPSEO_VERSION : null;
	}

	public function supports( string $kind, ?string $subtype, string $field ): bool {
		if ( ! in_array( $field, Cleo_SEO_Core::FIELDS, true ) ) {
			return false;
		}
		if ( 'home' === $kind ) {
			return isset( self::HOME_KEYS[ $field ] );
		}
		if ( 'term' === $kind ) {
			return $this->has_term_watcher();
		}
		return 'post' === $kind;
	}

	public function read( array $target ): array {
		$out = array();
		foreach ( Cleo_SEO_Core::FIELDS as $field ) {
			$out[ $field ] = array( 'exists' => false, 'value' => null );
			if ( ! $this->supports( $target['kind'], $target['subtype'], $field ) ) {
				continue;
			}
			$value = $this->read_one( $target, $field );
			if ( '' !== $value ) {
				$out[ $field ] = array( 'exists' => true, 'value' => $value );
			}
		}
		return $out;
	}

	public function write( array $target, array $fields ): void {
		$fields = array_filter(
			$fields,
			function ( $field ) use ( $target ) {
				return $this->supports( $target['kind'], $target['subtype'], $field );
			},
			ARRAY_FILTER_USE_KEY
		);
		if ( array() === $fields ) {
			return;
		}
		if ( 'post' === $target['kind'] ) {
			foreach ( $fields as $field => $value ) {
				if ( null === $value ) {
					WPSEO_Meta::delete( self::POST_KEYS[ $field ], (int) $target['id'] );
				} else {
					// set_value slashes for update_post_meta itself, so the value goes in unslashed.
					WPSEO_Meta::set_value( self::POST_KEYS[ $field ], $value, (int) $target['id'] );
				}
			}
			return;
		}
		if ( 'term' === $target['kind'] ) {
			$this->write_term( $target, $fields );
			return;
		}
		foreach ( $fields as $field => $value ) {
			WPSEO_Options::set( self::HOME_KEYS[ $field ], null === $value ? '' : $value );
		}
	}

	public function aux_read( array $target, array $fields ): array {
		return array();
	}

	public function aux_write( array $target, array $aux ): void {
	}

	/**
	 * The canonical is one of Yoast's advanced fields. Yoast saves it for a user
	 * with wpseo_manage_options (administrators) or wpseo_edit_advanced_metadata
	 * (editors), or for anyone while its advanced settings are open to all
	 * (disableadvanced_meta off), as WPSEO_Meta's own field list does.
	 */
	public function capability_ok( array $target, array $fields ): bool {
		if ( ! array_key_exists( 'canonical', $fields )
			|| current_user_can( 'wpseo_manage_options' )
			|| current_user_can( 'wpseo_edit_advanced_metadata' ) ) {
			return true;
		}
		return class_exists( 'WPSEO_Options' ) && ! WPSEO_Options::get( 'disableadvanced_meta', true );
	}

	public function extra_lock( array $target ): ?string {
		if ( 'term' === $target['kind'] ) {
			return 'option:wpseo_taxonomy_meta';
		}
		return 'home' === $target['kind'] ? 'option:wpseo_titles' : null;
	}

	/** Terms are written through a watcher that rebuilds their indexable; without it they are unsupported. */
	protected function has_term_watcher(): bool {
		return array() === Cleo_Vendor_Gate::missing(
			array(
				'YoastSEO()',
				'\Yoast\WP\SEO\Integrations\Watchers\Indexable_Term_Watcher::build_indexable',
				'WPSEO_Taxonomy_Meta::get_term_meta',
				'WPSEO_Taxonomy_Meta::set_values',
			)
		);
	}

	private function read_one( array $target, string $field ): string {
		if ( 'post' === $target['kind'] ) {
			$value = WPSEO_Meta::get_value( self::POST_KEYS[ $field ], (int) $target['id'] );
		} elseif ( 'term' === $target['kind'] ) {
			$map   = WPSEO_Taxonomy_Meta::get_term_meta( (int) $target['id'], (string) $target['subtype'] );
			$value = is_array( $map ) && isset( $map[ self::TERM_KEYS[ $field ] ] ) ? $map[ self::TERM_KEYS[ $field ] ] : '';
		} else {
			$value = WPSEO_Options::get( self::HOME_KEYS[ $field ], '' );
		}
		return is_string( $value ) ? $value : '';
	}

	/**
	 * set_values saves exactly the map it is given, so a partial map would drop
	 * every other key (wpseo_canonical included). Read the full map, change only
	 * the touched keys, save it whole, then rebuild the term's indexable.
	 */
	private function write_term( array $target, array $fields ): void {
		$id       = (int) $target['id'];
		$taxonomy = (string) $target['subtype'];
		$map      = WPSEO_Taxonomy_Meta::get_term_meta( $id, $taxonomy );
		if ( ! is_array( $map ) ) {
			// Yoast returns false when it cannot find the term; saving only the touched keys would drop the rest.
			throw new RuntimeException( 'yoast_term_meta_unreadable' );
		}
		// Yoast re-sanitises the whole map on save, so a readback may differ from the value sent.
		foreach ( $fields as $field => $value ) {
			$map[ self::TERM_KEYS[ $field ] ] = null === $value ? '' : $value;
		}
		WPSEO_Taxonomy_Meta::set_values( $id, $taxonomy, $map );
		YoastSEO()->classes->get( \Yoast\WP\SEO\Integrations\Watchers\Indexable_Term_Watcher::class )->build_indexable( $id );
	}
}
