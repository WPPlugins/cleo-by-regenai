<?php
/**
 * Prints CLEO's stored title, description and canonical when no SEO plugin
 * owns them ("core mode").
 *
 * Decided once per request on `wp`, when the queried object is known. Every
 * output goes through a WordPress core hook so it is printed exactly once:
 * the title through pre_get_document_title (core prints the one <title>), the
 * canonical on posts through get_canonical_url (core's rel_canonical prints
 * it, and is never removed), and a description and the term/home canonical on
 * wp_head. Reads stored values only; no switch, plan or connection check and
 * no outbound HTTP.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Render {

	/**
	 * The class that says which SEO plugin owns the fields. Tests point this
	 * at a subclass that chooses the active plugins.
	 *
	 * @var string
	 */
	public static $owners = 'Cleo_SEO_Owners';

	/** @var array|null The queried target for this request. */
	private static $target = null;

	/** @var array<string,string> Non-empty stored values for this request, by field. */
	private static $values = array();

	public static function register(): void {
		add_action(
			'wp',
			function () {
				self::safely(
					function () {
						self::boot();
					}
				);
			}
		);
	}

	/** Decide for this request and hook the outputs that apply. */
	public static function boot(): void {
		self::$target = null;
		self::$values = array();

		$owners = self::$owners;
		if ( 'none' !== $owners::owner() || self::skipped() ) {
			return;
		}
		$target = self::queried_target();
		if ( null === $target ) {
			return;
		}
		$read = ( new Cleo_SEO_Core() )->read( $target );
		foreach ( Cleo_SEO_Core::FIELDS as $field ) {
			if ( ! empty( $read[ $field ]['exists'] ) && is_string( $read[ $field ]['value'] ) && '' !== trim( $read[ $field ]['value'] ) ) {
				self::$values[ $field ] = $read[ $field ]['value'];
			}
		}
		if ( array() === self::$values ) {
			return;
		}
		self::$target = $target;

		if ( isset( self::$values['title'] ) ) {
			add_filter( 'pre_get_document_title', array( __CLASS__, 'filter_title' ) );
		}
		if ( isset( self::$values['description'] ) ) {
			add_action( 'wp_head', array( __CLASS__, 'print_description' ), 1 );
		}
		if ( isset( self::$values['canonical'] ) ) {
			if ( 'post' === $target['kind'] ) {
				add_filter( 'get_canonical_url', array( __CLASS__, 'filter_canonical' ), 10, 2 );
			} else {
				add_action( 'wp_head', array( __CLASS__, 'print_canonical' ), 10 );
			}
		}
	}

	public static function filter_title( $title ) {
		return self::filtered( $title, function () {
			return esc_html( self::$values['title'] );
		} );
	}

	/** Core's rel_canonical() escapes the URL it prints, so this returns it raw. */
	public static function filter_canonical( $canonical, $post = null ) {
		return self::filtered( $canonical, function () use ( $post ) {
			if ( ! is_object( $post ) || ! isset( $post->ID ) || (int) $post->ID !== (int) self::$target['id'] ) {
				return null;
			}
			return self::$values['canonical'];
		} );
	}

	public static function print_description(): void {
		self::safely(
			function () {
				echo '<meta name="description" content="' . esc_attr( self::$values['description'] ) . '" />' . "\n";
			}
		);
	}

	public static function print_canonical(): void {
		self::safely(
			function () {
				echo '<link rel="canonical" href="' . esc_url( self::$values['canonical'] ) . '" />' . "\n";
			}
		);
	}

	private static function skipped(): bool {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| is_feed() || is_preview() || is_search() || is_404() ) {
			return true;
		}
		return (int) get_query_var( 'paged' ) > 1 || (int) get_query_var( 'page' ) > 1;
	}

	/**
	 * The page being rendered, by queried object and never by the loop or a
	 * slug. A static front page is a singular page, so it takes the post path.
	 * The posts page (page_for_posts) is not supported in 1.5.0.
	 */
	private static function queried_target(): ?array {
		$object = get_queried_object();
		if ( is_singular() ) {
			$id = (int) get_queried_object_id();
			if ( $id <= 0 || ! is_object( $object ) || empty( $object->post_type ) ) {
				return null;
			}
			return array( 'kind' => 'post', 'id' => $id, 'subtype' => (string) $object->post_type );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$id = (int) get_queried_object_id();
			if ( $id <= 0 || ! is_object( $object ) || empty( $object->taxonomy ) ) {
				return null;
			}
			return array( 'kind' => 'term', 'id' => $id, 'subtype' => (string) $object->taxonomy );
		}
		if ( is_front_page() && is_home() ) {
			return array( 'kind' => 'home', 'id' => null, 'subtype' => null );
		}
		return null;
	}

	/** Run $fn for a filter; fall back to $value if it throws or yields null. */
	private static function filtered( $value, callable $fn ) {
		$out = self::safely( $fn );
		return null === $out ? $value : $out;
	}

	private static function safely( callable $fn ) {
		return function_exists( 'cleo_safely' ) ? cleo_safely( $fn ) : $fn();
	}
}
