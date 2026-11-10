<?php
/**
 * Edit a category or tag description with a fixed list of tags.
 *
 * Core runs every term description, for every user, through kses in the
 * pre_term_description context, and its list there drops tags and attributes a
 * description written for readers and search engines needs (details, summary,
 * aria-level). Rather than switch kses off, the list below, merged with core's
 * own list for that context, is offered to kses for the one save this class
 * makes and withdrawn straight after, so everywhere else core's list applies.
 *
 * A new description must survive the fixed list unchanged: kses is run here
 * first and anything it would alter is refused, so a save is never silently
 * rewritten. Because the merged list is what a save keeps, a description whose
 * current text the merged list would alter cannot be restored by an undo, so
 * a save over it is refused too.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Term_Description implements Cleo_Change_Adapter {

	const FEATURE = 'term_description_html';

	/** The largest description accepted, in bytes. */
	const MAX_BYTES = 65536;

	/** Taxonomies that are not content: a term's description there is not ours to edit. */
	const EXCLUDED_TAXONOMIES = array( 'nav_menu', 'link_category', 'post_format', 'wp_theme' );

	/**
	 * The tags and attributes a description may use. The same list as the
	 * backend's WordPress snippet manager, so what CLEO generates is what is kept.
	 */
	const ALLOWED = array(
		'h1'         => array( 'class' => true, 'id' => true ),
		'h2'         => array( 'class' => true, 'id' => true ),
		'h3'         => array( 'class' => true, 'id' => true ),
		'h4'         => array( 'class' => true, 'id' => true ),
		'h5'         => array( 'class' => true, 'id' => true ),
		'h6'         => array( 'class' => true, 'id' => true ),
		'p'          => array( 'class' => true, 'id' => true ),
		'br'         => array( 'class' => true, 'id' => true ),
		'hr'         => array( 'class' => true, 'id' => true ),
		'ul'         => array( 'class' => true, 'id' => true ),
		'ol'         => array( 'class' => true, 'id' => true ),
		'li'         => array( 'class' => true, 'id' => true ),
		'strong'     => array( 'class' => true, 'id' => true ),
		'em'         => array( 'class' => true, 'id' => true ),
		'b'          => array( 'class' => true, 'id' => true ),
		'i'          => array( 'class' => true, 'id' => true ),
		'u'          => array( 'class' => true, 'id' => true ),
		'blockquote' => array( 'class' => true, 'id' => true ),
		'figure'     => array( 'class' => true, 'id' => true ),
		'figcaption' => array( 'class' => true, 'id' => true ),
		'summary'    => array( 'class' => true, 'id' => true ),
		'section'    => array( 'class' => true, 'id' => true ),
		'div'        => array( 'class' => true, 'id' => true ),
		'a'          => array(
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
			'class'  => true,
			'id'     => true,
		),
		'details'    => array( 'name' => true, 'class' => true, 'id' => true ),
		'span'       => array( 'role' => true, 'aria-level' => true, 'class' => true, 'id' => true ),
	);

	/** @var string */
	private $taxonomy;

	/** @var int */
	private $term_id;

	/** @var string|null What the term should hold afterwards; null when an undo has nothing to restore. */
	private $description;

	/** @var string|null Hash the caller read (a POST), or null when $expected_current is used. */
	private $expected_hash;

	/** @var string|null The description the term must hold now (an undo), or null. */
	private $expected_current;

	/** @var string|null The description as it was before this adapter wrote. */
	private $before_value = null;

	/** @var bool Whether write() called wp_update_term(). */
	private $wrote = false;

	/** @var callable|null The filter added around the save. */
	private $filter = null;

	/**
	 * @param string      $taxonomy         Taxonomy name.
	 * @param int         $term_id          Term ID.
	 * @param string|null $description      The description to store.
	 * @param string|null $expected_hash    The hash the caller read, for a save.
	 * @param string|null $expected_current The description the term must hold, for an undo.
	 */
	public function __construct( string $taxonomy, int $term_id, ?string $description, ?string $expected_hash, ?string $expected_current = null ) {
		$this->taxonomy         = $taxonomy;
		$this->term_id          = $term_id;
		$this->description      = $description;
		$this->expected_hash    = $expected_hash;
		$this->expected_current = $expected_current;
	}

	// -------------------------------------------------------------------------
	// Lookups the routes share
	// -------------------------------------------------------------------------

	/**
	 * The hash the backend sends back as expected_hash. The plugin is the only
	 * place it is computed.
	 *
	 * @param int    $blog_id  Blog ID.
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $term_id  Term ID.
	 * @param string $raw      The stored description, unfiltered.
	 */
	public static function hash_for( int $blog_id, string $taxonomy, int $term_id, string $raw ): string {
		return hash( 'sha256', $blog_id . "\n" . $taxonomy . "\n" . $term_id . "\n" . $raw );
	}

	/** Whether descriptions in this taxonomy may be edited: registered with a UI, and real content. */
	public static function supports_taxonomy( string $taxonomy ): bool {
		if ( in_array( $taxonomy, self::EXCLUDED_TAXONOMIES, true ) ) {
			return false;
		}
		$object = get_taxonomy( $taxonomy );
		return is_object( $object ) && ! empty( $object->show_ui );
	}

	/**
	 * The fixed list merged with core's list for the context, attributes merged
	 * per tag. Undo is checked against this, since core's tags (code, abbr, q)
	 * may be in the text it puts back.
	 *
	 * @param array $core Core's allowed tags for pre_term_description.
	 */
	public static function merged( array $core ): array {
		$merged = $core;
		foreach ( self::ALLOWED as $tag => $attributes ) {
			$merged[ $tag ] = isset( $merged[ $tag ] ) && is_array( $merged[ $tag ] ) ? array_merge( $merged[ $tag ], $attributes ) : $attributes;
		}
		return $merged;
	}

	/**
	 * The stored description of a term, unfiltered, or null when the term does
	 * not exist in that taxonomy.
	 */
	public static function raw_description( string $taxonomy, int $term_id ): ?string {
		$term = get_term( $term_id, $taxonomy, OBJECT, 'raw' );
		if ( ! is_object( $term ) || is_wp_error( $term ) || ! isset( $term->taxonomy ) || $term->taxonomy !== $taxonomy ) {
			return null;
		}
		return isset( $term->description ) ? (string) $term->description : '';
	}

	// -------------------------------------------------------------------------
	// Cleo_Change_Adapter
	// -------------------------------------------------------------------------

	public function check_expected() {
		$current = self::raw_description( $this->taxonomy, $this->term_id );
		if ( null === $current ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		if ( null === $this->description ) {
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'change' ) );
		}
		$fresh = null !== $this->expected_current
			? $current === $this->expected_current
			: null !== $this->expected_hash && hash_equals( $this->expected_hash, self::hash_for( get_current_blog_id(), $this->taxonomy, $this->term_id, $current ) );
		if ( ! $fresh ) {
			return Cleo_REST::error( 'cleo_stale_value', 409 );
		}
		$merged = self::merged( wp_kses_allowed_html( 'pre_term_description' ) );
		if ( null !== $this->expected_current ) {
			// An undo puts back text CLEO did not write: it only has to survive what a save keeps.
			return wp_kses( $this->description, $merged ) === $this->description ? true : Cleo_REST::error( 'cleo_unsafe_html', 422 );
		}
		if ( wp_kses( $current, $merged ) !== $current ) {
			// Saving would store text this plugin could not put back.
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'target' ) );
		}
		if ( wp_kses( $this->description, self::ALLOWED ) !== $this->description ) {
			return Cleo_REST::error( 'cleo_unsafe_html', 422 );
		}
		return true;
	}

	public function before(): array {
		$current            = self::raw_description( $this->taxonomy, $this->term_id );
		$this->before_value = null === $current ? '' : $current;
		return array( 'description' => $this->before_value );
	}

	public function write() {
		if ( self::raw_description( $this->taxonomy, $this->term_id ) === $this->description ) {
			return true;
		}
		$this->filter = function ( $tags, $context = '' ) {
			return 'pre_term_description' === $context ? self::merged( is_array( $tags ) ? $tags : array() ) : $tags;
		};
		add_filter( 'wp_kses_allowed_html', $this->filter, 10, 2 );
		try {
			$this->wrote = true;
			$result      = wp_update_term( $this->term_id, $this->taxonomy, array( 'description' => wp_slash( (string) $this->description ) ) );
		} finally {
			remove_filter( 'wp_kses_allowed_html', $this->filter, 10 );
			$this->filter = null;
		}
		if ( is_wp_error( $result ) ) {
			$this->wrote = false;
			return Cleo_REST::error( 'cleo_save_failed', 500 );
		}
		return true;
	}

	public function read_back(): array {
		$now = self::raw_description( $this->taxonomy, $this->term_id );
		if ( null === $this->before_value ) {
			$this->before();
		}
		$state = 'partial';
		$error = array(
			'code'   => 'cleo_save_failed',
			'reason' => $now === $this->before_value ? 'not_written' : 'altered',
		);
		if ( $now === $this->description ) {
			$state = $this->wrote ? 'saved' : 'unchanged';
			$error = null;
		}
		return array(
			'state'         => $state,
			'after'         => array( 'description' => null === $now ? '' : $now ),
			'affected_urls' => $this->affected_urls(),
			'error'         => $error,
		);
	}

	public function reconcile( array $receipt ): array {
		$now    = self::raw_description( $this->taxonomy, $this->term_id );
		$before = isset( $receipt['before'] ) ? (array) $receipt['before'] : array();
		$state  = 'partial';
		if ( $now === $this->description ) {
			$state = 'saved';
		} elseif ( isset( $before['description'] ) && $now === $before['description'] ) {
			$state = 'rejected';
		}
		return array(
			'state'         => $state,
			'after'         => array( 'description' => null === $now ? '' : $now ),
			'affected_urls' => $this->affected_urls(),
			'error'         => null,
		);
	}

	public function undoable(): bool {
		return null !== $this->description;
	}

	public static function for_undo( array $receipt ): Cleo_Change_Adapter {
		$target = isset( $receipt['target'] ) && is_array( $receipt['target'] ) ? $receipt['target'] : array();
		$before = isset( $receipt['before'] ) ? (array) $receipt['before'] : array();
		$after  = isset( $receipt['after'] ) ? (array) $receipt['after'] : array();
		$ready  = ! empty( $target['id'] ) && isset( $target['subtype'] ) && is_string( $target['subtype'] )
			&& isset( $before['description'], $after['description'] ) && is_string( $before['description'] ) && is_string( $after['description'] );
		if ( ! $ready ) {
			return new self( '', 0, null, null );
		}
		return new self( $target['subtype'], (int) $target['id'], $before['description'], null, $after['description'] );
	}

	/** The term's archive page, when it has one. */
	private function affected_urls(): array {
		$link = get_term_link( $this->term_id, $this->taxonomy );
		return is_string( $link ) && '' !== $link ? array( $link ) : array();
	}
}
