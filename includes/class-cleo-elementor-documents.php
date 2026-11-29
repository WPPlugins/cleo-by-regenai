<?php
/**
 * Reading and saving one Elementor page's stored layout.
 *
 * Elementor's own document API is the only way this class reaches a page: the
 * documents manager loads it, Document::save() writes it, and Elementor's post
 * CSS class rebuilds that page's CSS. Nothing here writes post meta or fires an
 * Elementor hook. The only direct meta read is the raw _elementor_data string,
 * which is the input to the hash a save must send back.
 *
 * As a change adapter, one instance is one save (the tree a request sent) or
 * one undo (a stored receipt). A save is refused before Elementor sees it
 * whenever Elementor's own save would destroy content CLEO did not touch (see
 * writable()), and the validator decides what the new tree may change.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Elementor_Documents implements Cleo_Change_Adapter {

	const FEATURE = 'elementor_document';

	/**
	 * The keys a receipt's before and after hold beside element ids. A touched
	 * element whose id is one of these could not be told apart in the receipt,
	 * so a change touching one is refused.
	 */
	const RECEIPT_KEYS = array( 'added', 'removed', 'removed_at', 'moved', 'hash', 'failed_ids' );

	/** @var int */
	private $post_id;

	/** @var array|null The tree a save request sent; null for an undo. */
	private $incoming;

	/** @var string|null The hash a save request read; null for an undo. */
	private $expected_hash;

	/** @var array|null The receipt an undo reverses, {before, after}; null for a save. */
	private $undoing;

	/** @var array|null The request's nodes by id, built when reconcile() needs them. */
	private $incoming_nodes = null;

	/** @var object|null The document check_expected() loaded. */
	private $document = null;

	/**
	 * @var array|null What check_expected() found, in the shape of
	 *                 Cleo_Elementor_Validator::diff() plus moved (see
	 *                 moves()) and the page's hash.
	 */
	private $change = null;

	/** @var bool Whether the tree to save is the stored tree, so there is nothing to write. */
	private $unchanged = false;

	/** @var bool Whether write() called Elementor's save. */
	private $wrote = false;

	/** @var bool Whether rebuilding the page's CSS threw. */
	private $css_failed = false;

	/**
	 * @param int         $post_id       Post ID.
	 * @param array|null  $incoming      The new tree, for a save.
	 * @param string|null $expected_hash The hash the caller read, for a save.
	 * @param array|null  $undoing       The receipt's before and after, for an undo.
	 */
	public function __construct( int $post_id, ?array $incoming, ?string $expected_hash, ?array $undoing = null ) {
		$this->post_id       = $post_id;
		$this->incoming      = $incoming;
		$this->expected_hash = $expected_hash;
		$this->undoing       = $undoing;
	}

	/**
	 * The oldest Elementor run through the integration harness, and the next
	 * major, which is refused until it has been run too (Cleo_Vendor_Gate).
	 */
	const MIN_VERSION   = '3.25.11';
	const BELOW_VERSION = '5.0.0';

	/** The document methods this class calls. */
	const DOCUMENT_API = array( 'is_built_with_elementor', 'is_editable_by_current_user', 'get_elements_data', 'save' );

	/** The deepest nesting and the most nodes a tree may have and still be read. */
	const MAX_DEPTH = 32;
	const MAX_NODES = 5000;

	/** The post type Elementor stores Theme Builder templates in. */
	const TEMPLATE_POST_TYPE = 'elementor_library';

	/** Whether Elementor is active and usable by name. */
	private static function active(): bool {
		return defined( 'ELEMENTOR_VERSION' ) && class_exists( '\Elementor\Plugin' );
	}

	/** Whether a version lies within the bounds. */
	public static function supported( ?string $version ): bool {
		return Cleo_Vendor_Gate::in_bounds( $version, self::MIN_VERSION, self::BELOW_VERSION );
	}

	/**
	 * The Elementor objects and methods this class calls, on the live plugin.
	 * A document's own methods are checked when it is loaded (load()).
	 */
	protected static function api_ok(): bool {
		$elementor = \Elementor\Plugin::$instance;
		$managers  = array(
			'documents'        => 'get',
			'widgets_manager'  => 'get_widget_types',
			'elements_manager' => 'get_element_types',
		);
		if ( ! is_object( $elementor ) ) {
			return false;
		}
		foreach ( $managers as $property => $method ) {
			$manager = isset( $elementor->$property ) ? $elementor->$property : null;
			if ( ! is_object( $manager ) || ! method_exists( $manager, $method ) ) {
				return false;
			}
		}
		return array() === Cleo_Vendor_Gate::missing( array( '\Elementor\Core\Files\CSS\Post::create', '\Elementor\Core\Files\CSS\Post::update' ) );
	}

	/** Whether CLEO's server refused the active Elementor Pro version. */
	public static function pro_refused(): bool {
		return defined( 'ELEMENTOR_PRO_VERSION' ) && Cleo_Vendor_Gate::refused( 'elementor_pro', (string) ELEMENTOR_PRO_VERSION );
	}

	/**
	 * 'ok', 'inactive', 'untested' (outside the bounds), 'refused' (CLEO's
	 * server asked this site to refuse this version) or 'api_missing'.
	 */
	public static function state(): string {
		if ( ! self::active() ) {
			return 'inactive';
		}
		$version = (string) ELEMENTOR_VERSION;
		if ( ! self::supported( $version ) ) {
			return 'untested';
		}
		if ( Cleo_Vendor_Gate::refused( 'elementor', $version ) || self::pro_refused() ) {
			return 'refused';
		}
		return static::api_ok() ? 'ok' : 'api_missing';
	}

	/**
	 * Capability facts: Elementor active, its version within the bounds and
	 * not refused, then every call it needs present.
	 *
	 * @return array
	 */
	public static function facts(): array {
		$active       = self::active();
		$version      = $active ? (string) ELEMENTOR_VERSION : null;
		$state        = static::state();
		$supported    = 'ok' === $state;
		$integrations = array();
		if ( $active ) {
			$integrations[] = array(
				'id'        => 'elementor',
				'version'   => $version,
				'supported' => $supported,
			);
			if ( defined( 'ELEMENTOR_PRO_VERSION' ) ) {
				$integrations[] = array(
					'id'        => 'elementor_pro',
					'version'   => (string) ELEMENTOR_PRO_VERSION,
					'supported' => ! self::pro_refused(),
				);
			}
		}
		return array(
			'implemented'  => true,
			'dependency'   => $active,
			'version'      => ! $active || 'ok' === $state || 'api_missing' === $state,
			'api'          => 'api_missing' !== $state,
			'owner'        => true,
			'permission'   => true,
			'integrations' => $integrations,
			'details'      => array( 'link_widgets' => array( 'heading', 'image', 'button', 'icon-list' ) ),
		);
	}

	/**
	 * The Elementor document for a post this caller may read.
	 *
	 * @param int $post_id Post ID.
	 * @return object|WP_Error
	 */
	public static function load( int $post_id ) {
		if ( ! self::active() ) {
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'dependency_missing' ) );
		}
		$post_type = get_post_type( $post_id );
		$document  = false === $post_type ? false : \Elementor\Plugin::$instance->documents->get( $post_id );
		if ( ! $document ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		foreach ( self::DOCUMENT_API as $method ) {
			if ( ! method_exists( $document, $method ) ) {
				return Cleo_REST::error( 'cleo_dependency_unavailable', 503 );
			}
		}
		if ( ! $document->is_built_with_elementor() ) {
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'target' ) );
		}
		if ( ! $document->is_editable_by_current_user() ) {
			return Cleo_REST::error( 'cleo_forbidden', 403 );
		}
		if ( self::TEMPLATE_POST_TYPE === $post_type && ! current_user_can( 'edit_theme_options' ) ) {
			return Cleo_REST::error( 'cleo_forbidden', 403 );
		}
		return $document;
	}

	/**
	 * The hash a save must send back: blog, post and the raw stored string.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function hash( int $post_id ): string {
		$raw = get_post_meta( $post_id, '_elementor_data', true );
		return hash( 'sha256', get_current_blog_id() . "\n" . $post_id . "\n" . ( is_string( $raw ) ? $raw : '' ) );
	}

	/**
	 * Whether a tree is within the depth and node limits. Walks the tree
	 * without recursion, so a hostile depth cannot exhaust the stack.
	 *
	 * @param array $elements Top-level elements.
	 */
	public static function within_limits( array $elements ): bool {
		$nodes = 0;
		$stack = array();
		foreach ( $elements as $element ) {
			$stack[] = array( $element, 1 );
		}
		while ( $stack ) {
			list( $node, $depth ) = array_pop( $stack );
			if ( $depth > self::MAX_DEPTH || ++$nodes > self::MAX_NODES ) {
				return false;
			}
			if ( is_array( $node ) && ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
				foreach ( $node['elements'] as $child ) {
					$stack[] = array( $child, $depth + 1 );
				}
			}
		}
		return true;
	}

	/**
	 * What GET returns for one post.
	 *
	 * @param int $post_id Post ID.
	 * @return array|WP_Error {post_id, post_type, hash, elements}
	 */
	public static function read( int $post_id ) {
		$document = self::load( $post_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$elements = $document->get_elements_data();
		$elements = is_array( $elements ) ? $elements : array();
		if ( ! self::within_limits( $elements ) ) {
			// Its own reason: CLEO must not read "too big" as "not built with Elementor".
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'size' ) );
		}
		return array(
			'post_id'   => $post_id,
			'post_type' => (string) get_post_type( $post_id ),
			'hash'      => self::hash( $post_id ),
			'elements'  => $elements,
		);
	}

	/**
	 * The document and its stored tree, when Elementor's own save can write
	 * this page now without harming content CLEO did not touch; otherwise the
	 * error to refuse with. The save route calls it before any receipt exists,
	 * and check_expected() again under the target lock.
	 *
	 * @param int $post_id Post ID.
	 * @return array|WP_Error {document, elements}
	 */
	public static function writable( int $post_id ) {
		if ( ! self::active() ) {
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'dependency_missing' ) );
		}
		// Never write through an Elementor outside the bounds, refused by CLEO, or missing a call.
		if ( 'ok' !== static::state() ) {
			return Cleo_REST::error( 'cleo_dependency_unavailable', 503 );
		}
		// Elementor refuses to save these two (User::is_current_user_can_edit()).
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( ( $posts_page > 0 && $posts_page === $post_id ) || ( function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'shop' ) === $post_id ) ) {
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'target' ) );
		}
		$document = self::load( $post_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		// Elementor's save ignores the edit lock: whoever has the page open would lose their work, or CLEO's.
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		if ( wp_check_post_lock( $post_id ) ) {
			return Cleo_REST::error( 'cleo_locked', 423 );
		}
		$elements = $document->get_elements_data();
		$elements = is_array( $elements ) ? $elements : array();
		if ( ! self::within_limits( $elements ) ) {
			// Its own reason: CLEO must not read "too big" as "not built with Elementor".
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'size' ) );
		}
		// Elementor runs every string through kses on save for a user without unfiltered_html.
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$stripped = self::kses_strips( $elements );
			if ( null !== $stripped ) {
				return $stripped;
			}
		}
		return array(
			'document' => $document,
			'elements' => $elements,
		);
	}

	// -------------------------------------------------------------------------
	// Cleo_Change_Adapter
	// -------------------------------------------------------------------------

	/**
	 * A save: the page is writable, the caller read the current tree, and the
	 * validator accepts the new one. An undo: the page is writable and still
	 * holds what the save left (see reverse()).
	 *
	 * @return true|WP_Error
	 */
	public function check_expected() {
		$ready = self::writable( $this->post_id );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$hash = self::hash( $this->post_id );
		if ( null === $this->undoing ) {
			if ( null === $this->expected_hash || ! hash_equals( $this->expected_hash, $hash ) ) {
				return Cleo_REST::error( 'cleo_stale_value', 409 );
			}
			if ( null === $this->incoming || ! self::within_limits( $this->incoming ) ) {
				return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'change' ) );
			}
			$change = Cleo_Elementor_Validator::diff( $ready['elements'], $this->incoming, self::env( $this->post_id ) );
			if ( ! is_wp_error( $change ) ) {
				$change['moved'] = self::moves( $ready['elements'], $change['tree'] );
			}
		} else {
			$change = $this->reverse( $ready['elements'] );
		}
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		foreach ( array_merge( array_keys( $change['touched_before'] ), array_keys( $change['touched_after'] ) ) as $id ) {
			if ( in_array( (string) $id, self::RECEIPT_KEYS, true ) ) {
				return self::refuse_at( (string) $id, 'change' );
			}
		}
		$this->document  = $ready['document'];
		$this->change    = array_merge( $change, array( 'hash' => $hash ) );
		$this->unchanged = wp_json_encode( $change['tree'] ) === wp_json_encode( $ready['elements'] );
		return true;
	}

	/**
	 * The nodes the change touches as stored now, then {added, removed,
	 * removed_at, moved, hash}: what an undo needs to put the page back.
	 * moved is each moved node's place now, {id: {parent, index}}.
	 */
	public function before(): array {
		if ( null === $this->change ) {
			return array();
		}
		return $this->change['touched_before'] + array(
			'added'      => $this->change['added'],
			'removed'    => $this->change['removed'],
			'removed_at' => $this->change['removed_at'],
			'moved'      => self::column( $this->change['moved'], 'from' ),
			'hash'       => $this->change['hash'],
		);
	}

	/**
	 * Elementor's own save of the whole tree, then this page's CSS rebuilt
	 * (Elementor's save deletes it). Never the whole site's CSS.
	 *
	 * @return true|WP_Error
	 */
	public function write() {
		if ( $this->unchanged ) {
			return true;
		}
		$this->wrote = true;
		// Document::save() returns false only before it writes anything.
		if ( false === $this->document->save( array( 'elements' => $this->change['tree'] ) ) ) {
			$this->wrote = false;
			return Cleo_REST::error( 'cleo_save_failed', 500 );
		}
		try {
			\Elementor\Core\Files\CSS\Post::create( $this->post_id )->update();
		} catch ( \Throwable $e ) {
			$this->css_failed = true;
		}
		return true;
	}

	/**
	 * Every changed, new and moved node read back: saved when each holds what
	 * was sent and sits where it was sent, partial (with after.failed_ids) when
	 * any does not. `after` is what the page holds now in each of those nodes,
	 * where each moved node sits now, and the page's new hash.
	 */
	public function read_back(): array {
		$read  = self::compare( $this->document->get_elements_data(), $this->change['touched_after'], $this->change['removed'], self::column( $this->change['moved'], 'to' ) );
		$after = $read['after'] + array(
			'moved' => $read['moved'],
			'hash'  => self::hash( $this->post_id ),
		);
		$error = null;
		if ( ! $this->wrote ) {
			$state = 'unchanged';
		} elseif ( $read['failed'] ) {
			$state               = 'partial';
			$after['failed_ids'] = $read['failed'];
			$error               = array(
				'code'   => 'cleo_save_failed',
				'reason' => 'altered',
			);
		} else {
			$state = 'saved';
			if ( $this->css_failed ) {
				$error = array(
					'code'   => 'cleo_css_regeneration_failed',
					'reason' => null,
				);
			}
		}
		return array(
			'state'         => $state,
			'after'         => $after,
			'affected_urls' => self::affected_urls( $this->post_id ),
			'error'         => $error,
		);
	}

	/**
	 * Settle a receipt a request left prepared, from the stored meta alone (so
	 * it works whatever Elementor's state now). Rejected when the page's hash is
	 * still the one before: nothing landed.
	 *
	 * @param array $receipt The stored receipt.
	 */
	public function reconcile( array $receipt ): array {
		$post_id = isset( $receipt['target']['id'] ) ? (int) $receipt['target']['id'] : $this->post_id;
		$before  = isset( $receipt['before'] ) ? (array) $receipt['before'] : array();
		$parts   = self::split( $before );
		$targets = array_merge( array_diff( array_map( 'strval', array_keys( $parts['nodes'] ) ), $parts['removed'] ), $parts['added'] );

		$intended = array();
		foreach ( $targets as $id ) {
			$intended[ $id ] = $this->intended( $id );
		}
		$places = array();
		foreach ( array_keys( $parts['moved'] ) as $id ) {
			$places[ (string) $id ] = $this->intended_place( (string) $id );
		}
		$raw  = get_post_meta( $post_id, '_elementor_data', true );
		$tree = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array();
		$read = self::compare( $tree, $intended, $parts['removed'], $places );
		$hash = self::hash( $post_id );

		$after = $read['after'] + array(
			'moved' => $read['moved'],
			'hash'  => $hash,
		);
		$error = null;
		if ( isset( $before['hash'] ) && is_string( $before['hash'] ) && hash_equals( $before['hash'], $hash ) ) {
			$state = 'rejected';
		} elseif ( ! $read['failed'] ) {
			$state = 'saved';
		} else {
			$state               = 'partial';
			$after['failed_ids'] = $read['failed'];
			$error               = array(
				'code'   => 'cleo_save_failed',
				'reason' => 'altered',
			);
		}
		return array(
			'state'         => $state,
			'after'         => $after,
			'affected_urls' => self::affected_urls( $post_id ),
			'error'         => $error,
		);
	}

	public function undoable(): bool {
		return $this->post_id > 0;
	}

	/**
	 * An adapter that puts back what a saved or partial receipt changed. One
	 * that cannot (history cleared, not a post) is not undoable.
	 *
	 * @param array $receipt The receipt, in the public shape.
	 */
	public static function for_undo( array $receipt ): Cleo_Change_Adapter {
		$target = isset( $receipt['target'] ) && is_array( $receipt['target'] ) ? $receipt['target'] : array();
		$before = isset( $receipt['before'] ) ? (array) $receipt['before'] : array();
		$after  = isset( $receipt['after'] ) ? (array) $receipt['after'] : array();
		$ready  = isset( $target['kind'], $target['id'] ) && 'post' === $target['kind'] && (int) $target['id'] > 0
			&& isset( $before['hash'], $before['added'], $before['removed'], $after['hash'] )
			&& is_array( $before['added'] ) && is_array( $before['removed'] );
		if ( ! $ready ) {
			return new self( 0, null, null );
		}
		return new self(
			(int) $target['id'],
			null,
			null,
			array(
				'before' => $before,
				'after'  => $after,
			)
		);
	}

	// -------------------------------------------------------------------------
	// Undo
	// -------------------------------------------------------------------------

	/**
	 * The change that reverses the receipt being undone: the page as it is now,
	 * with each node the save changed set back to its settings before, each
	 * node it added taken out, and each subtree it removed and each node it
	 * moved put back under its old parent at its old position (at most at the
	 * end, if the parent has fewer children now). The receipt it records is the
	 * mirror image, so an undo can itself be undone.
	 *
	 * The page must still hold what the save left in every node it touched,
	 * hold none of the nodes it removed, have every node it moved where the
	 * save left it (a client's own later move is never reversed), and hold
	 * nothing inside a block it added that it did not add or move there;
	 * otherwise 409, and nothing is written.
	 *
	 * @param array $stored The page's tree now.
	 * @return array|WP_Error The shape of Cleo_Elementor_Validator::diff() plus moved.
	 */
	private function reverse( array $stored ) {
		$was   = self::split( (array) $this->undoing['before'] );
		$left  = self::split( (array) $this->undoing['after'] );
		$nodes = self::nodes( $stored );
		$stale = Cleo_REST::error( 'cleo_stale_value', 409 );

		foreach ( $left['nodes'] as $id => $touched ) {
			$now = isset( $nodes[ $id ] ) ? Cleo_Elementor_Validator::touched( $nodes[ $id ]['node'] ) : null;
			if ( self::plain( $now ) !== self::plain( $touched ) ) {
				return $stale;
			}
		}
		foreach ( $was['removed'] as $id ) {
			if ( isset( $nodes[ $id ] ) ) {
				return $stale;
			}
		}
		foreach ( $was['moved'] as $id => $place ) {
			$id = (string) $id;
			if ( ! isset( $left['moved'][ $id ], $nodes[ $id ] ) || ! self::same_place( self::place( $nodes[ $id ] ), $left['moved'][ $id ] ) ) {
				return $stale;
			}
		}

		// Take the moved nodes out first (with what is left under each), so a
		// block the save added holds only what it added when it is taken out.
		$moved_out = array();
		$tree      = self::extract( $stored, $was['moved'], $moved_out );
		$added     = array_flip( $was['added'] );
		$changed   = array_intersect_key( $was['nodes'], $left['nodes'] );
		$fault     = false;
		$tree      = self::rebuild( $tree, $added, $changed, $fault );
		$entries   = array();
		foreach ( $moved_out as $id => $node ) {
			$kept      = self::rebuild( array( $node ), $added, $changed, $fault );
			$entries[] = $kept ? self::entry( $was['moved'][ $id ], $kept[0] ) : null;
		}
		if ( $fault ) {
			return $stale;
		}
		foreach ( $was['removed_at'] as $at ) {
			$entries[] = is_array( $at ) && isset( $at['node'] ) && is_array( $at['node'] ) ? self::entry( $at, $at['node'] ) : null;
		}
		if ( in_array( null, $entries, true ) || ! self::put_back( $tree, $entries ) ) {
			return $stale;
		}

		// The page put back must be one Elementor's save keeps as it is.
		if ( ! self::within_limits( $tree ) ) {
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'size' ) );
		}
		$fault = Cleo_Elementor_Validator::unregistered( $tree, self::env( $this->post_id ) );
		if ( null === $fault && ! current_user_can( 'unfiltered_html' ) ) {
			$fault = self::kses_strips( $tree );
		}
		if ( null !== $fault ) {
			return $fault;
		}

		// The mirror image: what this undo changes, adds back and takes out.
		$put_back       = self::nodes( $tree );
		$touched_before = array();
		$touched_after  = array();
		$changed_ids    = array();
		foreach ( array_keys( $changed ) as $id ) {
			$id = (string) $id;
			if ( isset( $nodes[ $id ], $put_back[ $id ] ) ) {
				$changed_ids[]         = $id;
				$touched_before[ $id ] = Cleo_Elementor_Validator::touched( $nodes[ $id ]['node'] );
				$touched_after[ $id ]  = Cleo_Elementor_Validator::touched( $put_back[ $id ]['node'] );
			}
		}
		$removed    = array();
		$removed_at = array();
		foreach ( $was['added'] as $id ) {
			if ( ! isset( $nodes[ $id ] ) ) {
				continue;
			}
			$removed[]             = $id;
			$touched_before[ $id ] = Cleo_Elementor_Validator::touched( $nodes[ $id ]['node'] );
			$parent                = $nodes[ $id ]['parent'];
			if ( null === $parent || ! isset( $added[ $parent ] ) ) {
				$removed_at[ $id ] = array(
					'parent' => $parent,
					'index'  => $nodes[ $id ]['index'],
					'node'   => self::prune( $nodes[ $id ]['node'], $put_back ),
				);
			}
		}
		$readded = array();
		foreach ( $was['removed'] as $id ) {
			if ( isset( $put_back[ $id ] ) ) {
				$readded[]            = $id;
				$touched_after[ $id ] = Cleo_Elementor_Validator::touched( $put_back[ $id ]['node'] );
			}
		}
		return array(
			'tree'           => $tree,
			'changed'        => $changed_ids,
			'added'          => $readded,
			'removed'        => $removed,
			'touched_before' => $touched_before,
			'touched_after'  => $touched_after,
			'removed_at'     => $removed_at,
			'moved'          => self::moves( $stored, $tree ),
		);
	}

	/**
	 * A list without the nodes named in $ids, wherever they are. Each one taken
	 * out lands in $out by id, with any named node under it taken out too.
	 *
	 * @param array $list Elements.
	 * @param array $ids  Ids as keys.
	 * @param array $out  Id => node, filled in.
	 */
	private static function extract( array $list, array $ids, array &$out ): array {
		$kept = array();
		foreach ( $list as $node ) {
			if ( is_array( $node ) && isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$node['elements'] = self::extract( $node['elements'], $ids, $out );
			}
			if ( is_array( $node ) && isset( $node['id'] ) && is_string( $node['id'] ) && array_key_exists( $node['id'], $ids ) ) {
				$out[ $node['id'] ] = $node;
				continue;
			}
			$kept[] = $node;
		}
		return $kept;
	}

	/**
	 * A node without the descendants a tree still holds elsewhere.
	 *
	 * @param array $node  A node.
	 * @param array $nodes The tree's nodes by id.
	 */
	private static function prune( array $node, array $nodes ): array {
		if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
			$kept = array();
			foreach ( $node['elements'] as $child ) {
				if ( ! is_array( $child ) || ! isset( $child['id'] ) || ! isset( $nodes[ $child['id'] ] ) ) {
					$kept[] = is_array( $child ) ? self::prune( $child, $nodes ) : $child;
				}
			}
			$node['elements'] = $kept;
		}
		return $node;
	}

	/**
	 * Where to put a node back, from a stored {parent, index}; null when the
	 * place cannot be read.
	 *
	 * @param mixed $place {parent: id|null, index}.
	 * @param array $node  The node.
	 */
	private static function entry( $place, array $node ) {
		if ( ! is_array( $place ) || ! isset( $place['index'] ) || ! is_int( $place['index'] ) ) {
			return null;
		}
		return array(
			'parent' => isset( $place['parent'] ) && is_string( $place['parent'] ) ? $place['parent'] : null,
			'index'  => $place['index'],
			'node'   => $node,
		);
	}

	/**
	 * Put nodes back at their old places. Each round puts back, lowest index
	 * first, every node whose parent is in the tree at the start of the round;
	 * a node whose parent comes back with another node waits for the next.
	 * With every node that stayed still in its old order, that rebuilds each
	 * parent's old order exactly.
	 *
	 * @param array $tree    Elements, changed in place.
	 * @param array $entries {parent, index, node} each.
	 * @return bool False when a parent is gone.
	 */
	private static function put_back( array &$tree, array $entries ): bool {
		while ( $entries ) {
			$present = self::nodes( $tree );
			$ready   = array();
			$waiting = array();
			foreach ( $entries as $entry ) {
				if ( null === $entry['parent'] || isset( $present[ $entry['parent'] ] ) ) {
					$ready[] = $entry;
				} else {
					$waiting[] = $entry;
				}
			}
			if ( ! $ready ) {
				return false;
			}
			usort(
				$ready,
				function ( $a, $b ) {
					return $a['index'] - $b['index'];
				}
			);
			foreach ( $ready as $entry ) {
				self::insert( $tree, $entry['parent'], $entry['index'], $entry['node'] );
			}
			$entries = $waiting;
		}
		return true;
	}

	/**
	 * A list without the nodes the save added and with the changed nodes'
	 * settings put back. $fault is set when a node to take out holds one the
	 * save did not add: someone's content, which an undo never removes.
	 *
	 * @param array $list     Elements.
	 * @param array $added    Added ids as keys.
	 * @param array $settings Changed id => touched before.
	 * @param bool  $fault    Set when the undo would remove someone else's content.
	 */
	private static function rebuild( array $list, array $added, array $settings, bool &$fault ): array {
		$out = array();
		foreach ( $list as $node ) {
			$id = is_array( $node ) && isset( $node['id'] ) && is_string( $node['id'] ) ? $node['id'] : '';
			if ( isset( $added[ $id ] ) ) {
				foreach ( array_keys( self::nodes( array( $node ) ) ) as $inner ) {
					$fault = $fault || ! isset( $added[ $inner ] );
				}
				continue;
			}
			if ( isset( $settings[ $id ]['settings'] ) && is_array( $settings[ $id ]['settings'] ) ) {
				$node['settings'] = $settings[ $id ]['settings'];
			}
			if ( is_array( $node ) && isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$node['elements'] = self::rebuild( $node['elements'], $added, $settings, $fault );
			}
			$out[] = $node;
		}
		return $out;
	}

	/**
	 * Put a node under the parent with this id (the top level for null) at
	 * $index, or at the end when there are fewer children now.
	 *
	 * @param array       $list   Elements, changed in place.
	 * @param string|null $parent Parent id.
	 * @param int         $index  Position.
	 * @param array       $node   The node.
	 * @return bool Whether the parent was found.
	 */
	private static function insert( array &$list, $parent, int $index, array $node ): bool {
		if ( null === $parent ) {
			$list = array_values( $list );
			array_splice( $list, min( max( 0, $index ), count( $list ) ), 0, array( $node ) );
			return true;
		}
		foreach ( $list as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$children = isset( $item['elements'] ) && is_array( $item['elements'] ) ? $item['elements'] : array();
			if ( isset( $item['id'] ) && (string) $item['id'] === $parent ) {
				self::insert( $children, null, $index, $node );
			} elseif ( ! $children || ! self::insert( $children, $parent, $index, $node ) ) {
				continue;
			}
			$list[ $key ]['elements'] = $children;
			return true;
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * What the validator asks of this request, answered by Elementor's own managers
	 * and, for cleo_added, by this page's change log (read once, only when asked).
	 *
	 * @param int $post_id The page being saved.
	 */
	private static function env( int $post_id ): array {
		$elementor = \Elementor\Plugin::$instance;
		$added     = null;
		return array(
			'cleo_added'          => function ( $id ) use ( $post_id, &$added ) {
				if ( null === $added ) {
					$added = array_flip( Cleo_Change_Log::added_ids( self::FEATURE, 'post', $post_id ) );
				}
				return isset( $added[ (string) $id ] );
			},
			'registered_widget'   => function ( $type ) use ( $elementor ) {
				return null !== $elementor->widgets_manager->get_widget_types( $type );
			},
			'registered_element'  => function ( $type ) use ( $elementor ) {
				return null !== $elementor->elements_manager->get_element_types( $type );
			},
			'attachment_editable' => function ( $id ) {
				return 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id );
			},
		);
	}

	/**
	 * The first node a kses pass would take a tag, attribute or style from, as
	 * a 422 naming it; null when there is none. A string with no "<" has no
	 * markup to lose, so kses is not run on it.
	 *
	 * @param array $elements Top-level elements.
	 * @return WP_Error|null
	 */
	private static function kses_strips( array $elements ) {
		$stack = array_reverse( array_values( $elements ) );
		while ( $stack ) {
			$node = array_pop( $stack );
			if ( ! is_array( $node ) ) {
				continue;
			}
			$children = isset( $node['elements'] ) && is_array( $node['elements'] ) ? array_values( $node['elements'] ) : array();
			unset( $node['elements'] );
			$markup = array();
			array_walk_recursive(
				$node,
				function ( $value ) use ( &$markup ) {
					if ( is_string( $value ) && false !== strpos( $value, '<' ) ) {
						$markup[] = $value;
					}
				}
			);
			foreach ( $markup as $value ) {
				if ( Cleo_Elementor_Validator::html_removed( $value, wp_kses_post( $value ) ) ) {
					return self::refuse_at( isset( $node['id'] ) ? $node['id'] : null, 'target' );
				}
			}
			foreach ( array_reverse( $children ) as $child ) {
				$stack[] = $child;
			}
		}
		return null;
	}

	/**
	 * What the page holds now in each node a change meant to set, and the ids
	 * that do not hold it (or, removed, are still there).
	 *
	 * @param mixed $tree     The page's tree now.
	 * @param array $intended Id => the node as the change meant it (touched shape), or null.
	 * @param array $removed  Ids the change removed.
	 * @param array $places   Id of each moved node => where the change meant it to sit, or null when not known.
	 * @return array {after: id => touched|null, moved: id => {parent, index}|null, failed: ids}
	 */
	private static function compare( $tree, array $intended, array $removed, array $places ): array {
		$nodes  = self::nodes( is_array( $tree ) ? $tree : array() );
		$after  = array();
		$moved  = array();
		$failed = array();
		foreach ( $intended as $id => $touched ) {
			$id           = (string) $id;
			$now          = isset( $nodes[ $id ] ) ? Cleo_Elementor_Validator::touched( $nodes[ $id ]['node'] ) : null;
			$after[ $id ] = $now;
			if ( null === $now || ! self::holds( $now, $touched ) ) {
				$failed[] = $id;
			}
		}
		foreach ( $removed as $id ) {
			if ( isset( $nodes[ $id ] ) ) {
				$failed[] = $id;
			}
		}
		foreach ( $places as $id => $place ) {
			$id           = (string) $id;
			$moved[ $id ] = isset( $nodes[ $id ] ) ? self::place( $nodes[ $id ] ) : null;
			if ( null !== $place && ! self::same_place( $moved[ $id ], $place ) && ! in_array( $id, $failed, true ) ) {
				$failed[] = $id;
			}
		}
		return array(
			'after'  => $after,
			'moved'  => $moved,
			'failed' => $failed,
		);
	}

	/**
	 * Whether a node read back holds what was saved: exactly or, for a user
	 * without unfiltered_html, as Elementor's kses pass rewrote it (quotes,
	 * entities, a style's last semicolon). A pass that would have removed
	 * markup was refused before the save.
	 *
	 * @param array $now      The node read back, touched shape.
	 * @param mixed $intended What was saved, touched shape.
	 */
	private static function holds( array $now, $intended ): bool {
		if ( self::plain( $now ) === self::plain( $intended ) ) {
			return true;
		}
		return ! current_user_can( 'unfiltered_html' ) && self::plain( $now ) === self::plain( self::kses_deep( $intended ) );
	}

	/**
	 * What this adapter meant a node to hold: from the request for a save, from
	 * the undone receipt's before for an undo.
	 *
	 * @param string $id Element id.
	 * @return array|null Touched shape.
	 */
	private function intended( string $id ) {
		if ( null !== $this->undoing ) {
			$was = self::split( (array) $this->undoing['before'] )['nodes'];
			return isset( $was[ $id ] ) && is_array( $was[ $id ] ) ? $was[ $id ] : null;
		}
		if ( null === $this->incoming_nodes ) {
			$this->incoming_nodes = self::nodes( null === $this->incoming ? array() : $this->incoming );
		}
		return isset( $this->incoming_nodes[ $id ] ) ? Cleo_Elementor_Validator::touched( $this->incoming_nodes[ $id ]['node'] ) : null;
	}

	/**
	 * Where a moved node should sit, for reconcile(): where the request put it
	 * for a save, its place before for an undo; null when not known.
	 *
	 * @param string $id Element id.
	 * @return array|null {parent, index}
	 */
	private function intended_place( string $id ) {
		if ( null !== $this->undoing ) {
			$was = self::split( (array) $this->undoing['before'] )['moved'];
			return isset( $was[ $id ] ) && is_array( $was[ $id ] ) ? $was[ $id ] : null;
		}
		if ( null === $this->incoming_nodes ) {
			$this->incoming_nodes = self::nodes( null === $this->incoming ? array() : $this->incoming );
		}
		return isset( $this->incoming_nodes[ $id ] ) ? self::place( $this->incoming_nodes[ $id ] ) : null;
	}

	/**
	 * The stored nodes a new tree moves: each whose parent changed, and each
	 * whose rank among the siblings that keep their parent changed. Every other
	 * kept node keeps its order, so taking these out and putting each back at
	 * its old index, lowest first, rebuilds the old order exactly.
	 *
	 * @param array $old The tree before.
	 * @param array $new The tree after.
	 * @return array id => {from: {parent, index}, to: {parent, index}}, in the old tree's order.
	 */
	private static function moves( array $old, array $new ): array {
		$was      = self::nodes( $old );
		$now      = self::nodes( $new );
		$moved    = array();
		$siblings = array();
		foreach ( $was as $id => $entry ) {
			$id = (string) $id;
			if ( ! isset( $now[ $id ] ) ) {
				continue;
			}
			if ( $entry['parent'] !== $now[ $id ]['parent'] ) {
				$moved[ $id ] = true;
			} else {
				$siblings[ (string) $entry['parent'] ][] = $id;
			}
		}
		foreach ( $siblings as $ids ) {
			$order = $ids;
			usort(
				$order,
				function ( $a, $b ) use ( $now ) {
					return $now[ $a ]['index'] - $now[ $b ]['index'];
				}
			);
			foreach ( $ids as $rank => $id ) {
				if ( $order[ $rank ] !== $id ) {
					$moved[ $id ] = true;
				}
			}
		}
		$out = array();
		foreach ( $was as $id => $entry ) {
			$id = (string) $id;
			if ( isset( $moved[ $id ] ) ) {
				$out[ $id ] = array(
					'from' => self::place( $entry ),
					'to'   => self::place( $now[ $id ] ),
				);
			}
		}
		return $out;
	}

	/**
	 * A node's place, from nodes().
	 *
	 * @param array $entry {node, parent, index}.
	 * @return array {parent, index}
	 */
	private static function place( array $entry ): array {
		return array(
			'parent' => $entry['parent'],
			'index'  => $entry['index'],
		);
	}

	/**
	 * Whether two places are the same, after a JSON round trip.
	 *
	 * @param mixed $a A place or null.
	 * @param mixed $b A place or null.
	 */
	private static function same_place( $a, $b ): bool {
		return is_array( $a ) && is_array( $b ) && self::plain( $a ) === self::plain( $b );
	}

	/**
	 * One key of each value in a map, keyed as the map is.
	 *
	 * @param array  $map Id => array.
	 * @param string $key The key.
	 */
	private static function column( array $map, string $key ): array {
		$out = array();
		foreach ( $map as $id => $value ) {
			$out[ $id ] = $value[ $key ];
		}
		return $out;
	}

	/**
	 * Every node of a tree by id, in document order, with its parent id (null
	 * at the top) and its position there. The first node with an id wins;
	 * nodes without one are skipped. Walks without recursion.
	 *
	 * @param array $tree Top-level elements.
	 * @return array id => {node, parent, index}
	 */
	private static function nodes( array $tree ): array {
		$nodes = array();
		$stack = array();
		foreach ( array_reverse( array_values( $tree ), true ) as $index => $node ) {
			$stack[] = array( $node, null, $index );
		}
		while ( $stack ) {
			list( $node, $parent, $index ) = array_pop( $stack );
			if ( ! is_array( $node ) || ! isset( $node['id'] ) || ! is_string( $node['id'] ) || isset( $nodes[ $node['id'] ] ) ) {
				continue;
			}
			$nodes[ $node['id'] ] = array(
				'node'   => $node,
				'parent' => $parent,
				'index'  => $index,
			);
			if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
				foreach ( array_reverse( array_values( $node['elements'] ), true ) as $child_index => $child ) {
					$stack[] = array( $child, $node['id'], $child_index );
				}
			}
		}
		return $nodes;
	}

	/**
	 * A receipt's before or after as its parts: touched nodes by id, the added
	 * and removed id lists, where removed subtrees sat, and where moved nodes
	 * sit ({} in a receipt from before moves were recorded).
	 *
	 * @param array $side Receipt before or after.
	 */
	private static function split( array $side ): array {
		$nodes = array();
		foreach ( $side as $key => $value ) {
			if ( ! in_array( (string) $key, self::RECEIPT_KEYS, true ) ) {
				$nodes[ (string) $key ] = $value;
			}
		}
		return array(
			'nodes'      => $nodes,
			'added'      => self::ids( isset( $side['added'] ) ? $side['added'] : array() ),
			'removed'    => self::ids( isset( $side['removed'] ) ? $side['removed'] : array() ),
			'removed_at' => isset( $side['removed_at'] ) && is_array( $side['removed_at'] ) ? $side['removed_at'] : array(),
			'moved'      => isset( $side['moved'] ) && is_array( $side['moved'] ) ? $side['moved'] : array(),
		);
	}

	/**
	 * The strings in a list of ids.
	 *
	 * @param mixed $list Stored list.
	 * @return string[]
	 */
	private static function ids( $list ): array {
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}

	/** The page's own address: what a cache purge after the save needs. */
	private static function affected_urls( int $post_id ): array {
		$link = get_permalink( $post_id );
		return is_string( $link ) && '' !== $link ? array( $link ) : array();
	}

	/**
	 * A 422 cleo_unsupported with the element it is about. An id that does not
	 * look like one is not echoed back.
	 *
	 * @param mixed  $element_id Element id.
	 * @param string $reason     data.reason.
	 */
	private static function refuse_at( $element_id, string $reason ): WP_Error {
		return Cleo_REST::error(
			'cleo_unsupported',
			422,
			array(
				'reason'     => $reason,
				'element_id' => is_string( $element_id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $element_id ) ? $element_id : null,
			)
		);
	}

	/**
	 * A value after a JSON round trip, the form trees and receipts compare in.
	 *
	 * @param mixed $value Any value.
	 * @return mixed
	 */
	private static function plain( $value ) {
		return json_decode( (string) wp_json_encode( $value ), true );
	}

	/**
	 * Every string run through wp_kses_post(), as Elementor's save does for a
	 * user without unfiltered_html (Utils::kses_post_deep()).
	 *
	 * @param mixed $value Any value.
	 * @return mixed
	 */
	private static function kses_deep( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'kses_deep' ), $value );
		}
		return is_string( $value ) ? wp_kses_post( $value ) : $value;
	}
}
