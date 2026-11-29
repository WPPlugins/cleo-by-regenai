<?php
/**
 * The SEO Framework adapter: writes a page's title, description and canonical
 * through TSF's own data classes.
 *
 * Posts go through Data\Plugin\Post::update_single_meta_item( $item, $value, $id ),
 * terms through Data\Plugin\Term::update_single_meta_item( $item, $value, $id )
 * and the home page, latest posts or a static front page, through
 * Data\Plugin::update_option( $key, $value ).
 * TSF stores no empty overrides, so an empty value and an absent one read the
 * same, and removing a field stores ''.
 *
 * TSF appends the site name to a custom title unless a flag says not to, so a
 * title write also sets that flag. The service captures it with aux_read(),
 * sets it with aux_write( aux_for_write() ) and puts it back on undo.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_TSF implements Cleo_SEO_Adapter {

	/**
	 * The oldest release run through the integration harness, and the next
	 * major, which is refused until it has been run too (Cleo_Vendor_Gate).
	 */
	const MIN_VERSION   = '5.2.0';
	const BELOW_VERSION = '6.0';

	/** Every vendor function, class and method this adapter calls (Cleo_Vendor_Gate::missing). */
	const API = array(
		'The_SEO_Framework\\Data\\Plugin::get_option',
		'The_SEO_Framework\\Data\\Plugin::update_option',
		'The_SEO_Framework\\Data\\Plugin\\Post::get_meta_item',
		'The_SEO_Framework\\Data\\Plugin\\Post::update_single_meta_item',
		'The_SEO_Framework\\Data\\Plugin\\Term::get_meta_item',
		'The_SEO_Framework\\Data\\Plugin\\Term::update_single_meta_item',
	);

	const POST_KEYS = array(
		'title'       => '_genesis_title',
		'description' => '_genesis_description',
		'canonical'   => '_genesis_canonical_uri',
	);
	const TERM_KEYS = array(
		'title'       => 'doctitle',
		'description' => 'description',
		'canonical'   => 'canonical',
	);
	const HOME_KEYS = array(
		'title'       => 'homepage_title',
		'description' => 'homepage_description',
		'canonical'   => 'homepage_canonical',
	);

	/** Aux key for the "do not append the site name" flag, whatever each target calls it. */
	const AUX_NO_BLOGNAME = 'title_no_blogname';

	public static function supported_version( ?string $version ): bool {
		return Cleo_Vendor_Gate::in_bounds( $version, self::MIN_VERSION, self::BELOW_VERSION );
	}

	/** The names in API this install does not define. */
	public static function api_missing(): array {
		return Cleo_Vendor_Gate::missing( self::API );
	}

	public function id(): string {
		return 'the_seo_framework';
	}

	public function version(): ?string {
		return defined( 'THE_SEO_FRAMEWORK_VERSION' ) ? (string) THE_SEO_FRAMEWORK_VERSION : null;
	}

	public function supports( string $kind, ?string $subtype, string $field ): bool {
		if ( ! in_array( $field, Cleo_SEO_Core::FIELDS, true ) || ! in_array( $kind, array( 'post', 'term', 'home' ), true ) ) {
			return false;
		}
		// On a post type TSF does not manage, its update works from defaults and drops the page's other TSF keys.
		if ( 'post' === $kind && null !== $subtype && class_exists( '\The_SEO_Framework\Helper\Post_Type' ) ) {
			return \The_SEO_Framework\Helper\Post_Type::is_supported( $subtype );
		}
		return true;
	}

	public function read( array $target ): array {
		$out = array();
		foreach ( Cleo_SEO_Core::FIELDS as $field ) {
			$out[ $field ] = array( 'exists' => false, 'value' => null );
			if ( ! $this->supports( $target['kind'], $target['subtype'], $field ) ) {
				continue;
			}
			$value = $this->get_item( $target, $this->keys( $this->storage( $target ) )[ $field ] );
			if ( is_string( $value ) && '' !== $value ) {
				$out[ $field ] = array( 'exists' => true, 'value' => $value );
			}
		}
		return $out;
	}

	public function write( array $target, array $fields ): void {
		foreach ( $fields as $field => $value ) {
			if ( $this->supports( $target['kind'], $target['subtype'], $field ) ) {
				$this->set_item( $target, $this->keys( $this->storage( $target ) )[ $field ], null === $value ? '' : $value );
			}
		}
	}

	/** The flag's current value, captured only when a title is part of the write. */
	public function aux_read( array $target, array $fields ): array {
		if ( ! array_key_exists( 'title', $fields ) ) {
			return array();
		}
		return array( self::AUX_NO_BLOGNAME => (int) $this->get_item( $target, $this->flag_key( $this->storage( $target ) ) ) );
	}

	public function aux_write( array $target, array $aux ): void {
		if ( array_key_exists( self::AUX_NO_BLOGNAME, $aux ) ) {
			$this->set_item( $target, $this->flag_key( $this->storage( $target ) ), (int) $aux[ self::AUX_NO_BLOGNAME ] );
		}
	}

	/**
	 * The flag value a title write must set: 1 on posts and terms ("no site name"),
	 * 0 on the home page (its option means "add the tagline"). Nothing when no
	 * custom title is being set.
	 */
	public function aux_for_write( array $target, array $fields ): array {
		if ( ! isset( $fields['title'] ) || ! is_string( $fields['title'] ) || '' === $fields['title'] ) {
			return array();
		}
		return array( self::AUX_NO_BLOGNAME => 'home' === $this->storage( $target ) ? 0 : 1 );
	}

	/** TSF adds no per-field capability beyond editing the page. */
	public function capability_ok( array $target, array $fields ): bool {
		return true;
	}

	public function extra_lock( array $target ): ?string {
		$storage = $this->storage( $target );
		if ( 'term' === $storage ) {
			return 'option:' . ( defined( 'THE_SEO_FRAMEWORK_TERM_OPTIONS' ) ? THE_SEO_FRAMEWORK_TERM_OPTIONS : 'autodescription-term-settings' );
		}
		if ( 'home' === $storage ) {
			return 'option:' . ( defined( 'THE_SEO_FRAMEWORK_SITE_OPTIONS' ) ? THE_SEO_FRAMEWORK_SITE_OPTIONS : 'autodescription-site-settings' );
		}
		return null;
	}

	/**
	 * Where TSF keeps this target's fields: post, term or home. TSF prints its
	 * homepage settings ahead of a static front page's own fields (the page's
	 * are only a fallback when a setting is empty), so the static front page
	 * reads and writes the homepage settings, as the latest-posts home does.
	 */
	private function storage( array $target ): string {
		if ( 'post' === $target['kind'] && (int) $target['id'] > 0 && (int) $target['id'] === Cleo_SEO_Targets::static_front_page_id() ) {
			return 'home';
		}
		return (string) $target['kind'];
	}

	private function keys( string $kind ): array {
		if ( 'post' === $kind ) {
			return self::POST_KEYS;
		}
		return 'term' === $kind ? self::TERM_KEYS : self::HOME_KEYS;
	}

	private function flag_key( string $kind ): string {
		if ( 'post' === $kind ) {
			return '_tsf_title_no_blogname';
		}
		return 'term' === $kind ? 'title_no_blog_name' : 'homepage_tagline';
	}

	/** @return mixed */
	private function get_item( array $target, string $item ) {
		$storage = $this->storage( $target );
		if ( 'post' === $storage ) {
			return \The_SEO_Framework\Data\Plugin\Post::get_meta_item( $item, (int) $target['id'] );
		}
		if ( 'term' === $storage ) {
			return \The_SEO_Framework\Data\Plugin\Term::get_meta_item( $item, (int) $target['id'] );
		}
		return \The_SEO_Framework\Data\Plugin::get_option( $item );
	}

	/** @param mixed $value Value. */
	private function set_item( array $target, string $item, $value ): void {
		$storage = $this->storage( $target );
		if ( 'post' === $storage ) {
			\The_SEO_Framework\Data\Plugin\Post::update_single_meta_item( $item, $value, (int) $target['id'] );
		} elseif ( 'term' === $storage ) {
			\The_SEO_Framework\Data\Plugin\Term::update_single_meta_item( $item, $value, (int) $target['id'] );
		} else {
			\The_SEO_Framework\Data\Plugin::update_option( $item, $value );
		}
	}
}
