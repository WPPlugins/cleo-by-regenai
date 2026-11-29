<?php
/**
 * All in One SEO adapter: writes a page's title, description and canonical
 * through AIOSEO's own post model, and the latest-posts home page through its
 * options object.
 *
 * Posts use Models\Post::savePost(), which is patch-style (only the keys passed
 * change; an empty value is stored as null) and mirrors title and description
 * into its own `_aioseo_*` meta, so CLEO never writes those. Terms are not
 * supported (Lite has no term model). The home canonical is not supported.
 * AIOSEO clears a title or description equal to the post type's default
 * format, so such a value reads back as absent.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_AIOSEO implements Cleo_SEO_Adapter {

	/**
	 * The oldest release run through the integration harness, and the next
	 * major, which is refused until it has been run too (Cleo_Vendor_Gate).
	 */
	const MIN_VERSION   = '5.0.5';
	const BELOW_VERSION = '6.0';

	/** Every vendor function, class and method this adapter calls (Cleo_Vendor_Gate::missing). */
	const API = array(
		'aioseo()',
		'AIOSEO\\Plugin\\Common\\Models\\Post::getPost',
		'AIOSEO\\Plugin\\Common\\Models\\Post::savePost',
	);

	const POST_KEYS = array(
		'title'       => 'title',
		'description' => 'description',
		'canonical'   => 'canonical_url',
	);
	const HOME_KEYS = array(
		'title'       => 'siteTitle',
		'description' => 'metaDescription',
	);

	public static function supported_version( ?string $version ): bool {
		return Cleo_Vendor_Gate::in_bounds( $version, self::MIN_VERSION, self::BELOW_VERSION );
	}

	/** The names in API this install does not define. */
	public static function api_missing(): array {
		$missing = Cleo_Vendor_Gate::missing( self::API );
		if ( array() === $missing ) {
			// The home page writes through aioseo()->options, an object built at load.
			$options = aioseo()->options ?? null;
			if ( ! is_object( $options ) || ! method_exists( $options, 'save' ) ) {
				$missing[] = 'aioseo()->options->save';
			}
		}
		return $missing;
	}

	public function id(): string {
		return 'aioseo';
	}

	public function version(): ?string {
		return defined( 'AIOSEO_VERSION' ) ? (string) AIOSEO_VERSION : null;
	}

	public function supports( string $kind, ?string $subtype, string $field ): bool {
		if ( ! in_array( $field, Cleo_SEO_Core::FIELDS, true ) ) {
			return false;
		}
		if ( 'home' === $kind ) {
			return isset( self::HOME_KEYS[ $field ] );
		}
		return 'post' === $kind;
	}

	public function read( array $target ): array {
		$out = array();
		foreach ( Cleo_SEO_Core::FIELDS as $field ) {
			$out[ $field ] = array( 'exists' => false, 'value' => null );
		}
		if ( 'post' === $target['kind'] ) {
			$post = \AIOSEO\Plugin\Common\Models\Post::getPost( (int) $target['id'] );
			foreach ( self::POST_KEYS as $field => $property ) {
				if ( is_string( $post->$property ) ) {
					$out[ $field ] = array( 'exists' => true, 'value' => $post->$property );
				}
			}
		} elseif ( 'home' === $target['kind'] ) {
			foreach ( self::HOME_KEYS as $field => $property ) {
				// Re-chain per property: AIOSEO's options object forgets the group after every leaf access.
				$value = aioseo()->options->searchAppearance->global->$property;
				if ( is_string( $value ) ) {
					$out[ $field ] = array( 'exists' => true, 'value' => $value );
				}
			}
		}
		return $out;
	}

	public function write( array $target, array $fields ): void {
		if ( 'post' === $target['kind'] ) {
			$data = array();
			foreach ( $fields as $field => $value ) {
				if ( $this->supports( 'post', $target['subtype'], $field ) ) {
					$data[ self::POST_KEYS[ $field ] ] = $value;
				}
			}
			if ( array() !== $data ) {
				\AIOSEO\Plugin\Common\Models\Post::savePost( (int) $target['id'], $data );
			}
			return;
		}
		if ( 'home' !== $target['kind'] ) {
			return;
		}
		$set = false;
		foreach ( $fields as $field => $value ) {
			if ( ! $this->supports( 'home', null, $field ) ) {
				continue;
			}
			$property = self::HOME_KEYS[ $field ];
			// Re-chain per property: AIOSEO's options object forgets the group after every leaf access.
			aioseo()->options->searchAppearance->global->$property = null === $value ? '' : $value;
			$set = true;
		}
		if ( $set ) {
			// The setter only marks the options dirty; save() persists them now.
			aioseo()->options->save();
		}
	}

	public function aux_read( array $target, array $fields ): array {
		return array();
	}

	public function aux_write( array $target, array $aux ): void {
	}

	/** AIOSEO's own access helper decides; without it there is no extra capability to check. */
	public function capability_ok( array $target, array $fields ): bool {
		if ( ! function_exists( 'aioseo' ) ) {
			return true;
		}
		$access = aioseo()->access ?? null;
		if ( ! is_object( $access ) || ! method_exists( $access, 'hasCapability' ) ) {
			return true;
		}
		if ( array_key_exists( 'title', $fields ) || array_key_exists( 'description', $fields ) ) {
			if ( ! $access->hasCapability( 'aioseo_page_general_settings' ) ) {
				return false;
			}
		}
		return ! array_key_exists( 'canonical', $fields ) || $access->hasCapability( 'aioseo_page_advanced_settings' );
	}

	public function extra_lock( array $target ): ?string {
		return 'home' === $target['kind'] ? 'option:aioseo_options' : null;
	}
}
