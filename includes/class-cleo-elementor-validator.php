<?php
/**
 * Which parts of a new Elementor tree CLEO may change.
 *
 * The backend sends the whole new tree, and only the parts that differ from
 * the stored tree are trusted, within a fixed list. A node whose id is stored
 * and whose elType, widgetType and settings are unchanged is replaced by its
 * stored copy: it may move, but nothing in it can change. Every changed or new
 * node is checked against the lists below, and a stored node may disappear
 * only when it, or a stored ancestor, carries a CLEO mark. So that a later
 * removal cannot take a client's content, a client node never gains a CLEO
 * mark or moves under one. Every node must sit where Elementor saves it as it
 * is, since Elementor rewrites a node it finds under the wrong parent.
 *
 * Nothing here calls Elementor or writes. The caller supplies, through $env,
 * whether a widget or element type is registered in this request and whether
 * the user may edit an attachment, and saves the returned tree itself.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Elementor_Validator {

	/** The keys a changed or new node may have. */
	const NODE_KEYS = array( 'id', 'elType', 'settings', 'elements', 'widgetType', 'isInner', 'isLocked' );

	const EL_TYPES = array( 'container', 'section', 'column', 'widget' );

	/** The settings each widget type may change or add, besides COMMON_KEYS. */
	const WIDGET_KEYS = array(
		'heading'     => array( 'title', 'header_size', 'link' ),
		'text-editor' => array( 'editor' ),
		'image'       => array( 'image', 'caption', 'link', 'caption_source', 'link_to' ),
		'button'      => array( 'text', 'link' ),
		'html'        => array( 'html' ),
		'icon-list'   => array( 'icon_list' ),
	);

	/**
	 * Settings any of those widgets may change: the id and classes, and the
	 * typed keys the page editor writes (wp_page_editor_service.py's
	 * _BARE_VALUE_SUFFIXES: font size, align, margins). A font colour goes
	 * into the printed text as an inline style: a bare `color` key is stored
	 * but no core widget prints it, so it may only be removed.
	 */
	const COMMON_KEYS = array( '_element_id', '_css_classes', 'typography_typography', 'typography_font_size', 'align', '_margin' );

	/** Keys a change may remove: stray values no widget prints. */
	const REMOVABLE_KEYS = array( 'color' );

	/**
	 * Image settings Elementor prints only when a switch beside them says so:
	 * setting => [switch, the value that prints it].
	 */
	const IMAGE_SWITCHES = array(
		'caption' => array( 'caption_source', 'custom' ),
		'link'    => array( 'link_to', 'custom' ),
	);

	const CAPTION_SOURCES = array( 'none', 'attachment', 'custom' );
	const LINK_TOS        = array( 'none', 'file', 'custom' );

	/** The settings a new layout node may carry and a changed one may change: the GEO injectors' templates. */
	const LAYOUT_KEYS = array( 'structure', '_column_size', '_inline_size', 'content_width', 'flex_direction', '_element_id', '_css_classes' );

	/** Settings Elementor prints as HTML or text: each changed one goes through html_rules(). */
	const HTML_KEYS = array( 'title', 'editor', 'caption', 'text', 'html' );

	const HEADER_SIZES    = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' );
	const ALIGNS          = array( 'left', 'center', 'right', 'justify' );
	const CONTENT_WIDTHS  = array( 'boxed', 'full' );
	const FLEX_DIRECTIONS = array( 'row', 'column', 'row-reverse', 'column-reverse' );

	/** A node is marked CLEO's when its _element_id starts with this or equals ENTITY_SCHEMA_ID. */
	const CLEO_PREFIX      = 'cleo-';
	const ENTITY_SCHEMA_ID = 'geo-entity-schema';

	/**
	 * wp_kses_split()'s tokens: comments and bogus markup (group 1), then
	 * tag-like spans (group 2).
	 */
	const TOKEN_PATTERN = '~(<!--.*?(?:-->|$)|</[^a-zA-Z][^>]*>|<![^>]*>)|(<[^>]*(?:>|$)|>)~';

	/** The name a comment or bogus-markup token has in tags(); no tag can have it. */
	const COMMENT = '#comment';

	/**
	 * Where a node may sit in a tree Elementor can save: its parent's elType
	 * ('' for the top level) => the child elTypes Elementor keeps. A section's
	 * children are always saved as columns and a widget's as sections, so a
	 * widget under a section would lose its widgetType.
	 */
	const NESTING = array(
		''          => array( 'section', 'container' ),
		'section'   => array( 'column' ),
		'column'    => array( 'widget', 'section', 'container' ),
		'container' => array( 'container', 'widget' ),
	);

	/**
	 * Check a new tree against the stored one.
	 *
	 * Map keys below are element ids. PHP turns an all-digit id into an integer
	 * key, so read them back with (string); the lists hold strings.
	 *
	 * @param array $stored   Stored top-level elements.
	 * @param array $incoming New top-level elements, as decoded from the request.
	 * @param array $env      registered_widget: callable(string): bool,
	 *                        registered_element: callable(string): bool,
	 *                        attachment_editable: callable(int): bool.
	 * @return array|WP_Error {
	 *     tree:           the tree to save, unchanged nodes replaced by their stored copies;
	 *     changed:        ids of stored nodes whose elType, widgetType or settings changed;
	 *     added:          ids of new nodes;
	 *     removed:        ids of stored nodes no longer in the tree, whole subtrees, stored order;
	 *     touched_before: {id: {elType, widgetType (widgets only), settings}} from the store, for changed and removed nodes;
	 *     touched_after:  the same from the request, for changed and added nodes;
	 *     removed_at:     {id: {parent: id|null, index, node}} for each removed subtree's top node, so an undo can
	 *                     put it back at its old parent and index (node is the stored subtree without any
	 *                     descendant the new tree still has elsewhere).
	 * }
	 */
	public static function diff( array $stored, array $incoming, array $env ) {
		// 1. Index stored nodes by id at any depth.
		$index = array();
		$fault = self::index( $stored, null, false, $index );
		if ( null !== $fault ) {
			return $fault;
		}

		// 2-3. Unchanged nodes become stored copies; changed and new nodes must be well formed.
		$seen = array();
		$work = array();
		$tree = self::build( $incoming, null, $index, $seen, $work );
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}

		// 4-5. What each changed or new node changes.
		$changed        = array();
		$added          = array();
		$touched_before = array();
		$touched_after  = array();
		foreach ( $work as $item ) {
			$fault = self::check_change( $item['node'], $item['stored'], $item['cleo'], $env );
			if ( null !== $fault ) {
				return $fault;
			}
			$id = $item['node']['id'];
			if ( null === $item['stored'] ) {
				$added[] = $id;
			} else {
				$changed[]             = $id;
				$touched_before[ $id ] = self::touched( $item['stored'] );
			}
			$touched_after[ $id ] = self::touched( $item['node'] );
		}

		// Where nodes sit: client nodes stay out of CLEO's blocks, and every node sits where Elementor saves it as it is.
		$fault = self::placement( $tree, null, '', false, $index );
		if ( null !== $fault ) {
			return $fault;
		}

		// 6. Every removed node must be CLEO's own: it carries the mark itself, or CLEO's
		// change log shows CLEO added it. Sitting inside a CLEO block is not enough: a
		// client may drop a widget into one, or name a section of their own cleo-*.
		$removed    = array();
		$removed_at = array();
		foreach ( $index as $entry ) {
			$id = $entry['id'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			if ( ! self::cleo_mark( $entry['node'] ) && ! self::ask( $env, 'cleo_added', $id ) ) {
				return self::refuse( 'cleo_unsupported', $id, 'change' );
			}
			$removed[]             = $id;
			$touched_before[ $id ] = self::touched( $entry['node'] );
			if ( null === $entry['parent'] || isset( $seen[ $entry['parent'] ] ) ) {
				$removed_at[ $id ] = array(
					'parent' => $entry['parent'],
					'index'  => $entry['index'],
					'node'   => self::prune( $entry['node'], $seen ),
				);
			}
		}

		// 7. Elementor deletes a node whose widget or element type is not registered in this request.
		$fault = self::unregistered( $tree, $env );
		if ( null !== $fault ) {
			return $fault;
		}

		return array(
			'tree'           => $tree,
			'changed'        => $changed,
			'added'          => $added,
			'removed'        => $removed,
			'touched_before' => $touched_before,
			'touched_after'  => $touched_after,
			'removed_at'     => $removed_at,
		);
	}

	/**
	 * Whether kses lost something from the HTML: a tag, an attribute, an href
	 * or src value, a style declaration, or anything in a comment. Reformatting
	 * a tag is not a loss: quotes, entities, a style's spacing and trailing
	 * semicolon, and <br>, <br/> and <br /> are all the same. Text outside
	 * tags and comments is not compared. A comment must come back byte for
	 * byte: kses filters inside it, and a browser ends a comment early at
	 * <!-->, <!---> or --!>, so what kses removed there would run.
	 *
	 * @param string $original The HTML as sent.
	 * @param string $filtered The same HTML after kses.
	 */
	public static function html_removed( string $original, string $filtered ): bool {
		$before = self::tags( $original );
		$after  = self::tags( $filtered );
		if ( count( $before ) !== count( $after ) ) {
			return true;
		}
		foreach ( $before as $position => $tag ) {
			$kept = $after[ $position ];
			if ( $tag['name'] !== $kept['name'] ) {
				return true;
			}
			if ( self::COMMENT === $tag['name'] && $tag['raw'] !== $kept['raw'] ) {
				return true;
			}
			foreach ( $tag['attrs'] as $name => $value ) {
				if ( 'style' === $name ) {
					$kept_style = array_key_exists( 'style', $kept['attrs'] ) ? self::style( $kept['attrs']['style'] ) : array();
					if ( array_diff( self::style( $value ), $kept_style ) ) {
						return true;
					}
					continue;
				}
				if ( ! array_key_exists( $name, $kept['attrs'] ) ) {
					return true;
				}
				if ( ( 'href' === $name || 'src' === $name ) && self::uri( $value ) !== self::uri( $kept['attrs'][ $name ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The rules every changed HTML or text setting must pass, whatever the
	 * user's unfiltered_html: kses removes nothing, every comment closes, and
	 * no registered shortcode.
	 *
	 * @param string $html The value.
	 * @return true|WP_Error 422 cleo_unsafe_html.
	 */
	public static function html_rules( string $html ) {
		if ( self::html_removed( $html, wp_kses_post( $html ) ) || self::has_unclosed_comment( $html ) || self::has_shortcode( $html ) ) {
			return Cleo_REST::error( 'cleo_unsafe_html', Cleo_REST::status( 'cleo_unsafe_html' ) );
		}
		return true;
	}

	// -------------------------------------------------------------------------
	// The tree
	// -------------------------------------------------------------------------

	/**
	 * Index stored nodes by id, with each one's parent, position and whether it
	 * or an ancestor carries a CLEO mark. A stored node without an id, or with
	 * an id used twice, makes the page one CLEO cannot edit safely.
	 *
	 * @param array       $list   Stored elements.
	 * @param string|null $parent Parent id.
	 * @param bool        $cleo   Whether an ancestor carries a CLEO mark.
	 * @param array       $index  The index, filled in.
	 * @return WP_Error|null
	 */
	private static function index( array $list, $parent, bool $cleo, array &$index ) {
		foreach ( array_values( $list ) as $position => $node ) {
			$id = is_array( $node ) && isset( $node['id'] ) && is_string( $node['id'] ) && '' !== $node['id'] ? $node['id'] : null;
			if ( null === $id || isset( $index[ $id ] ) ) {
				return self::refuse( 'cleo_unsupported', $id, 'target' );
			}
			$mine         = $cleo || self::cleo_mark( $node );
			$index[ $id ] = array(
				'id'     => $id,
				'node'   => $node,
				'parent' => $parent,
				'index'  => $position,
				'cleo'   => $mine,
			);
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$fault = self::index( $node['elements'], $id, $mine, $index );
				if ( null !== $fault ) {
					return $fault;
				}
			}
		}
		return null;
	}

	/**
	 * The tree to save, built from the incoming structure. Each changed or new
	 * node is queued in $work, in document order, for the change rules.
	 *
	 * @param array       $list   Incoming elements.
	 * @param string|null $parent Parent id, for an error about the list itself.
	 * @param array       $index  Stored index.
	 * @param array       $seen   Incoming ids, filled in.
	 * @param array       $work   Changed and new nodes, filled in.
	 * @return array|WP_Error
	 */
	private static function build( array $list, $parent, array $index, array &$seen, array &$work ) {
		if ( ! self::is_list( $list ) ) {
			return self::refuse( 'cleo_invalid_request', $parent );
		}
		$tree = array();
		foreach ( $list as $node ) {
			if ( ! is_array( $node ) ) {
				return self::refuse( 'cleo_invalid_request', null );
			}
			$id = isset( $node['id'] ) && is_string( $node['id'] ) ? $node['id'] : null;
			if ( null !== $id && isset( $seen[ $id ] ) ) {
				return self::refuse( 'cleo_invalid_request', $id );
			}
			if ( null !== $id ) {
				$seen[ $id ] = true;
			}
			$stored    = null !== $id && isset( $index[ $id ] ) ? $index[ $id ]['node'] : null;
			$unchanged = null !== $stored && self::same( $stored, $node );
			if ( ! $unchanged ) {
				if ( ! self::well_formed( $node, null === $stored ) ) {
					return self::refuse( 'cleo_invalid_request', $id );
				}
				$work[] = array(
					'node'   => $node,
					'stored' => $stored,
					'cleo'   => null !== $stored && $index[ $id ]['cleo'],
				);
			}

			$children = array();
			if ( array_key_exists( 'elements', $node ) ) {
				if ( ! is_array( $node['elements'] ) ) {
					return self::refuse( 'cleo_invalid_request', $id );
				}
				$children = self::build( $node['elements'], $id, $index, $seen, $work );
				if ( is_wp_error( $children ) ) {
					return $children;
				}
			}

			if ( $unchanged ) {
				$built = $stored;
				if ( array_key_exists( 'elements', $stored ) || $children ) {
					$built['elements'] = $children;
				}
			} elseif ( null === $stored ) {
				$built             = $node;
				$built['elements'] = $children;
			} else {
				// A changed node keeps everything stored but what the change rules check.
				$built             = $stored;
				$built['elType']   = $node['elType'];
				$built['settings'] = $node['settings'];
				if ( array_key_exists( 'widgetType', $node ) ) {
					$built['widgetType'] = $node['widgetType'];
				}
				$built['elements'] = $children;
			}
			$tree[] = $built;
		}
		return $tree;
	}

	/**
	 * Whether a node's elType, widgetType and settings are deep-equal, strictly,
	 * to the stored node's after a JSON round trip.
	 *
	 * @param array $stored Stored node.
	 * @param array $node   Incoming node.
	 */
	private static function same( array $stored, array $node ): bool {
		foreach ( array( 'elType', 'widgetType', 'settings' ) as $key ) {
			$before = array_key_exists( $key, $stored ) ? self::plain( $stored[ $key ] ) : null;
			$after  = array_key_exists( $key, $node ) ? self::plain( $node[ $key ] ) : null;
			if ( $before !== $after ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The shape a changed or new node must have. A new node's id is new and
	 * must look like Elementor's; a changed node keeps its stored id whatever
	 * its shape.
	 *
	 * @param array $node   Incoming node.
	 * @param bool  $is_new Whether the id is not stored.
	 */
	private static function well_formed( array $node, bool $is_new ): bool {
		if ( array_diff( array_keys( $node ), self::NODE_KEYS ) ) {
			return false;
		}
		if ( $is_new && ! ( isset( $node['id'] ) && is_string( $node['id'] ) && 1 === preg_match( '/^[a-z0-9]{1,32}$/D', $node['id'] ) ) ) {
			return false;
		}
		$type = isset( $node['elType'] ) ? $node['elType'] : null;
		if ( ! in_array( $type, self::EL_TYPES, true ) ) {
			return false;
		}
		if ( 'widget' === $type ) {
			if ( ! isset( $node['widgetType'] ) || ! is_string( $node['widgetType'] ) || '' === $node['widgetType'] ) {
				return false;
			}
		} elseif ( array_key_exists( 'widgetType', $node ) ) {
			return false;
		}
		// An empty settings list is how PHP stores {}.
		if ( ! array_key_exists( 'settings', $node ) || ! is_array( $node['settings'] ) || ( array() !== $node['settings'] && self::is_list( $node['settings'] ) ) ) {
			return false;
		}
		// A widget may leave elements out; a layout node may not.
		if ( array_key_exists( 'elements', $node ) ? ! is_array( $node['elements'] ) : 'widget' !== $type ) {
			return false;
		}
		foreach ( array( 'isInner', 'isLocked' ) as $flag ) {
			if ( array_key_exists( $flag, $node ) && ! is_bool( $node[ $flag ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Rules 4 and 5: the settings a changed or new node changes, compared key by
	 * key with the stored settings (a new node compares with {}).
	 *
	 * @param array      $node   Incoming node, well formed.
	 * @param array|null $stored Stored node, or null for a new one.
	 * @param bool       $cleo   Whether the stored node or a stored ancestor carries a CLEO mark.
	 * @param array      $env    The environment.
	 * @return WP_Error|null
	 */
	private static function check_change( array $node, $stored, bool $cleo, array $env ) {
		$id = $node['id'];
		// Retyping a stored node would replace what it prints.
		if ( null !== $stored && ( self::field( $stored, 'elType' ) !== $node['elType'] || self::field( $stored, 'widgetType' ) !== self::field( $node, 'widgetType' ) ) ) {
			return self::refuse( 'cleo_unsupported', $id, 'change' );
		}
		// A client node marked as CLEO's now could be removed by the next request.
		if ( null !== $stored && ! $cleo && self::cleo_mark( $node ) ) {
			return self::refuse( 'cleo_unsupported', $id, 'change' );
		}
		if ( 'widget' === $node['elType'] ) {
			if ( ! array_key_exists( $node['widgetType'], self::WIDGET_KEYS ) ) {
				return self::refuse( 'cleo_unsupported', $id, 'change' );
			}
			$allowed = array_merge( self::WIDGET_KEYS[ $node['widgetType'] ], self::COMMON_KEYS );
		} else {
			$allowed = self::LAYOUT_KEYS;
		}

		$before = null === $stored ? array() : self::settings( $stored );
		$after  = self::settings( $node );
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
			$was = array_key_exists( $key, $before );
			$is  = array_key_exists( $key, $after );
			if ( $was && $is && $before[ $key ] === $after[ $key ] ) {
				continue;
			}
			if ( ! $is && in_array( $key, self::REMOVABLE_KEYS, true ) ) {
				continue;
			}
			if ( ! $is || ! in_array( $key, $allowed, true ) ) {
				return self::refuse( 'cleo_unsupported', $id, 'change' );
			}
			if ( in_array( $key, self::HTML_KEYS, true ) ) {
				if ( ! is_string( $after[ $key ] ) ) {
					return self::refuse( 'cleo_unsupported', $id, 'change' );
				}
				if ( is_wp_error( self::html_rules( $after[ $key ] ) ) ) {
					return self::refuse( 'cleo_unsafe_html', $id );
				}
				continue;
			}
			if ( ! self::value_ok( $key, $after[ $key ], $was ? $before[ $key ] : null, $env ) ) {
				return self::refuse( 'cleo_unsupported', $id, 'change' );
			}
		}
		if ( 'widget' === $node['elType'] && 'image' === $node['widgetType'] ) {
			foreach ( self::IMAGE_SWITCHES as $key => $switch ) {
				$changed = array_key_exists( $key, $after ) && ( ! array_key_exists( $key, $before ) || $before[ $key ] !== $after[ $key ] );
				if ( $changed && ( ! isset( $after[ $switch[0] ] ) || $switch[1] !== $after[ $switch[0] ] ) ) {
					// Saved, but Elementor would never print it: refuse rather than report "saved".
					return self::refuse( 'cleo_unsupported', $id, 'not_rendered' );
				}
			}
		}
		return null;
	}

	/**
	 * Whether a changed setting's new value is one CLEO may write. Every value
	 * that reaches CSS is a closed list, a number or a hex colour, so no free
	 * CSS gets through.
	 *
	 * @param string $key   Setting key, already in the node's allowed list.
	 * @param mixed  $value New value.
	 * @param mixed  $prior Stored value, or null.
	 * @param array  $env   The environment.
	 */
	private static function value_ok( string $key, $value, $prior, array $env ): bool {
		switch ( $key ) {
			case 'header_size':
				return in_array( $value, self::HEADER_SIZES, true );
			case 'link':
				return self::link_ok( $value, $prior );
			case 'icon_list':
				return self::icon_list_ok( $value, $prior );
			case 'image':
				return self::has_keys( $value, array( 'id', 'url', 'alt' ) )
					&& is_int( $value['id'] ) && $value['id'] >= 1
					&& self::http_url( $value['url'] )
					&& is_string( $value['alt'] )
					&& self::ask( $env, 'attachment_editable', $value['id'] );
			case '_element_id':
				return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_-]*$/D', $value );
			case '_css_classes':
				return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_\- ]*$/D', $value );
			case 'typography_typography':
				return 'custom' === $value;
			case 'typography_font_size':
				return self::has_keys( $value, array( 'unit', 'size' ) )
					&& 'px' === $value['unit']
					&& is_int( $value['size'] ) && $value['size'] >= 1 && $value['size'] <= 200;
			case 'align':
				return in_array( $value, self::ALIGNS, true );
			case '_margin':
				return self::margin_ok( $value );
			case 'caption_source':
				return in_array( $value, self::CAPTION_SOURCES, true );
			case 'link_to':
				return in_array( $value, self::LINK_TOS, true );
			case 'structure':
				return is_string( $value ) && 1 === preg_match( '/^[0-9]{2}$/D', $value );
			case '_column_size':
				return ( is_int( $value ) || is_float( $value ) ) && $value > 0 && $value <= 100;
			case '_inline_size':
				return null === $value || is_int( $value ) || is_float( $value );
			case 'content_width':
				return in_array( $value, self::CONTENT_WIDTHS, true );
			case 'flex_direction':
				return in_array( $value, self::FLEX_DIRECTIONS, true );
		}
		return false;
	}

	/**
	 * Only link.url may change, and only to an http or https address.
	 *
	 * @param mixed $value New link.
	 * @param mixed $prior Stored link, or null.
	 */
	private static function link_ok( $value, $prior ): bool {
		if ( ! is_array( $value ) || ! isset( $value['url'] ) || ! self::http_url( $value['url'] ) ) {
			return false;
		}
		$prior = is_array( $prior ) ? $prior : array();
		unset( $value['url'], $prior['url'] );
		ksort( $value );
		ksort( $prior );
		return $value === $prior;
	}

	/**
	 * An icon list may change only its items' links: the same items in the same
	 * order, each identical but for a link that passes link_ok(). A link's url
	 * may also become "" (Orbit removing a dead link). An item without a stored
	 * link may not gain one, and a list with no stored list (a new widget) fails.
	 *
	 * @param mixed $value New icon_list.
	 * @param mixed $prior Stored icon_list, or null.
	 */
	private static function icon_list_ok( $value, $prior ): bool {
		if ( ! is_array( $value ) || ! is_array( $prior ) || ! self::is_list( $value ) || ! self::is_list( $prior ) || count( $value ) !== count( $prior ) ) {
			return false;
		}
		foreach ( $prior as $i => $old ) {
			$new = $value[ $i ];
			if ( ! is_array( $new ) || ! is_array( $old ) ) {
				return false;
			}
			$new_link = array_key_exists( 'link', $new ) ? $new['link'] : null;
			$old_link = array_key_exists( 'link', $old ) ? $old['link'] : null;
			$both     = array_key_exists( 'link', $new ) === array_key_exists( 'link', $old );
			unset( $new['link'], $old['link'] );
			if ( $new !== $old || ! $both ) {
				return false;
			}
			if ( $new_link === $old_link ) {
				continue;
			}
			// A url of exactly "" removes the link: check the rest as if it were a valid address.
			$probe = is_array( $new_link ) && isset( $new_link['url'] ) && '' === $new_link['url']
				? array_merge( $new_link, array( 'url' => 'https://example.com/' ) )
				: $new_link;
			if ( ! self::link_ok( $probe, $old_link ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Elementor's dimensions value as the page editor writes it: pixels, four
	 * numeric sides (an empty side is Elementor's own "unset") and isLinked.
	 *
	 * @param mixed $value New margin.
	 */
	private static function margin_ok( $value ): bool {
		if ( ! self::has_keys( $value, array( 'unit', 'top', 'right', 'bottom', 'left', 'isLinked' ) ) || 'px' !== $value['unit'] || ! is_bool( $value['isLinked'] ) ) {
			return false;
		}
		foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
			if ( ! is_string( $value[ $side ] ) || 1 !== preg_match( '/^(-?[0-9]+(\.[0-9]+)?)?$/D', $value[ $side ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Where each node of the tree to save sits.
	 *
	 * A client node (no CLEO mark on it or on a stored ancestor) may not end up
	 * under a CLEO-marked node, or removing that block later would take it too.
	 * Every node must sit where Elementor saves it as it is (NESTING). A node of
	 * any other elType (an Elementor 4 atomic element, or unknown), and a child
	 * of one or of a widget (nested tabs and accordions hold containers), may
	 * only stay under its stored parent.
	 *
	 * @param array       $list        Elements of the tree to save.
	 * @param string|null $parent      Parent id, null at the top level.
	 * @param string      $parent_type Parent elType, '' at the top level.
	 * @param bool        $cleo_above  Whether a node above carries a CLEO mark in the new tree.
	 * @param array       $index       Stored index.
	 * @return WP_Error|null
	 */
	private static function placement( array $list, $parent, string $parent_type, bool $cleo_above, array $index ) {
		foreach ( $list as $node ) {
			$id    = $node['id'];
			$entry = isset( $index[ $id ] ) ? $index[ $id ] : null;
			if ( null !== $entry && ! $entry['cleo'] && $cleo_above ) {
				return self::refuse( 'cleo_unsupported', $id, 'change' );
			}
			$type = self::field( $node, 'elType' );
			$type = in_array( $type, self::EL_TYPES, true ) ? $type : '#other';
			if ( array_key_exists( $parent_type, self::NESTING ) && '#other' !== $type ) {
				$fits = in_array( $type, self::NESTING[ $parent_type ], true );
			} else {
				$fits = null !== $entry && $entry['parent'] === $parent;
			}
			if ( ! $fits ) {
				return self::refuse( 'cleo_unsupported', $id, 'change' );
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$fault = self::placement( $node['elements'], $id, $type, $cleo_above || self::cleo_mark( $node ), $index );
				if ( null !== $fault ) {
					return $fault;
				}
			}
		}
		return null;
	}

	/**
	 * Rule 6's mark: a node is CLEO's own when its _element_id starts with
	 * cleo- or is Entity Schema's.
	 *
	 * @param array $node Stored node.
	 */
	private static function cleo_mark( array $node ): bool {
		$mark = isset( $node['settings']['_element_id'] ) && is_string( $node['settings']['_element_id'] ) ? $node['settings']['_element_id'] : '';
		return 0 === strpos( $mark, self::CLEO_PREFIX ) || self::ENTITY_SCHEMA_ID === $mark;
	}

	/**
	 * A removed stored subtree without the descendants the new tree still has.
	 *
	 * @param array $node Stored node.
	 * @param array $seen Incoming ids.
	 */
	private static function prune( array $node, array $seen ): array {
		if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
			$kept = array();
			foreach ( $node['elements'] as $child ) {
				if ( ! isset( $seen[ $child['id'] ] ) ) {
					$kept[] = self::prune( $child, $seen );
				}
			}
			$node['elements'] = $kept;
		}
		return $node;
	}

	/**
	 * Rule 7: the first node in the tree Elementor would drop on save, because
	 * its widget type, or for any other node its element type (a container with
	 * the container experiment off, say), is not registered in this request.
	 * An undo checks the tree it puts back with this too.
	 *
	 * @param array $list Elements of the tree to save.
	 * @param array $env  The environment.
	 * @return WP_Error|null
	 */
	public static function unregistered( array $list, array $env ) {
		foreach ( $list as $node ) {
			$el_type = self::field( $node, 'elType' );
			if ( 'widget' === $el_type ) {
				$type = self::field( $node, 'widgetType' );
				$ok   = is_string( $type ) && self::ask( $env, 'registered_widget', $type );
			} else {
				$ok = is_string( $el_type ) && self::ask( $env, 'registered_element', $el_type );
			}
			if ( ! $ok ) {
				return self::refuse( 'cleo_unsupported', self::field( $node, 'id' ), 'target' );
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$fault = self::unregistered( $node['elements'], $env );
				if ( null !== $fault ) {
					return $fault;
				}
			}
		}
		return null;
	}

	/**
	 * What a receipt records of a node: elType, widgetType (widgets only) and
	 * settings as plain JSON values. The save's read-back and undo compare nodes
	 * in this form.
	 *
	 * @param array $node A node.
	 */
	public static function touched( array $node ): array {
		$out = array( 'elType' => self::field( $node, 'elType' ) );
		if ( array_key_exists( 'widgetType', $node ) ) {
			$out['widgetType'] = $node['widgetType'];
		}
		$out['settings'] = self::settings( $node );
		return $out;
	}

	// -------------------------------------------------------------------------
	// HTML
	// -------------------------------------------------------------------------

	/**
	 * Every comment or bogus-markup token, verbatim, and every opening and
	 * self-closing tag, with lower-case name and attributes, as kses splits them.
	 *
	 * @param string $html HTML.
	 * @return array[] Each {name, attrs, raw}; raw only for a comment.
	 */
	private static function tags( string $html ): array {
		$tags = array();
		preg_match_all( self::TOKEN_PATTERN, $html, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			if ( '' !== $match[1] ) {
				$tags[] = array(
					'name'  => self::COMMENT,
					'attrs' => array(),
					'raw'   => $match[1],
				);
				continue;
			}
			if ( empty( $match[2] ) ) {
				continue;
			}
			// kses reads \" in a tag as ".
			$span = preg_replace( '%\\\\"%', '"', $match[2] );
			if ( ! preg_match( '%^<\s*(/\s*)?([a-zA-Z0-9-]+)([^>]*)>?$%', $span, $parts ) || '' !== $parts[1] ) {
				continue;
			}
			$tags[] = array(
				'name'  => strtolower( $parts[2] ),
				'attrs' => self::attributes( $parts[3] ),
			);
		}
		return $tags;
	}

	/**
	 * A tag's attributes: lower-case names, the first of a repeated name, and
	 * values unquoted with entities decoded. A slash between attributes or at
	 * the end is not an attribute, so <br/> and <br /> read alike.
	 *
	 * @param string $list The attribute text after the tag name.
	 * @return array name => value.
	 */
	private static function attributes( string $list ): array {
		$attrs = array();
		preg_match_all( '%([^\s/>=]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]*))?%', $list, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$name = strtolower( $match[1] );
			if ( array_key_exists( $name, $attrs ) ) {
				continue;
			}
			$value = isset( $match[2] ) ? $match[2] : '';
			if ( '' !== $value && ( '"' === $value[0] || "'" === $value[0] ) ) {
				$value = substr( $value, 1, -1 );
			}
			$attrs[ $name ] = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $attrs;
	}

	/**
	 * A style attribute as its declarations, each trimmed, with empty ones
	 * dropped. kses drops tabs and line breaks before it reads a style.
	 *
	 * @param string $style Decoded style value.
	 * @return string[] prop:value pairs in order.
	 */
	private static function style( string $style ): array {
		$pairs = array();
		foreach ( explode( ';', str_replace( array( "\n", "\r", "\t" ), '', $style ) ) as $item ) {
			$item = trim( $item );
			if ( '' === $item ) {
				continue;
			}
			$parts   = explode( ':', $item, 2 );
			$pairs[] = isset( $parts[1] ) ? trim( $parts[0] ) . ':' . trim( $parts[1] ) : $item;
		}
		return $pairs;
	}

	/**
	 * An href or src as kses writes it back: trimmed, with a lower-case scheme.
	 *
	 * @param string $value Decoded value.
	 */
	private static function uri( string $value ): string {
		$value = trim( $value );
		if ( preg_match( '/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $value, $scheme ) ) {
			$value = strtolower( $scheme[1] ) . substr( $value, strlen( $scheme[1] ) );
		}
		return $value;
	}

	/**
	 * Whether a comment opens and never closes, hiding everything after it.
	 *
	 * @param string $html HTML.
	 */
	private static function has_unclosed_comment( string $html ): bool {
		$at = 0;
		while ( false !== ( $open = strpos( $html, '<!--', $at ) ) ) {
			$close = strpos( $html, '-->', $open + 4 );
			if ( false === $close ) {
				return true;
			}
			$at = $close + 3;
		}
		return false;
	}

	/**
	 * Whether the text holds a registered shortcode. Brackets are only text
	 * when no shortcode is registered, as in do_shortcode().
	 *
	 * @param string $html HTML.
	 */
	private static function has_shortcode( string $html ): bool {
		global $shortcode_tags;
		if ( false === strpos( $html, '[' ) || empty( $shortcode_tags ) || ! is_array( $shortcode_tags ) ) {
			return false;
		}
		return 1 === preg_match( '/' . get_shortcode_regex() . '/', $html );
	}

	// -------------------------------------------------------------------------
	// Small helpers
	// -------------------------------------------------------------------------

	/**
	 * A 422 or 400 with the element it is about. An id that does not look like
	 * one is not echoed back.
	 *
	 * @param string $code       Error code.
	 * @param mixed  $element_id The element's id.
	 * @param string $reason     data.reason, or '' for none.
	 */
	private static function refuse( string $code, $element_id, string $reason = '' ): WP_Error {
		$data = array(
			'element_id' => is_string( $element_id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $element_id ) ? $element_id : null,
		);
		if ( '' !== $reason ) {
			$data['reason'] = $reason;
		}
		return Cleo_REST::error( $code, Cleo_REST::status( $code ), $data );
	}

	/**
	 * A value after a JSON round trip, the form both trees are compared in.
	 *
	 * @param mixed $value Any value.
	 * @return mixed
	 */
	private static function plain( $value ) {
		return json_decode( (string) wp_json_encode( $value ), true );
	}

	/**
	 * A node's settings as a plain array; anything else is {}.
	 *
	 * @param array $node A node.
	 */
	private static function settings( array $node ): array {
		$settings = array_key_exists( 'settings', $node ) ? self::plain( $node['settings'] ) : null;
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * A node's field, or null.
	 *
	 * @param array  $node A node.
	 * @param string $key  Field.
	 * @return mixed
	 */
	private static function field( array $node, string $key ) {
		return array_key_exists( $key, $node ) ? $node[ $key ] : null;
	}

	/**
	 * Whether a value is an object with exactly these keys.
	 *
	 * @param mixed    $value Value.
	 * @param string[] $keys  Keys.
	 */
	private static function has_keys( $value, array $keys ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		$actual = array_keys( $value );
		sort( $actual );
		sort( $keys );
		return $actual === $keys;
	}

	/**
	 * Whether an array is a list: keys 0, 1, 2 and so on.
	 *
	 * @param array $value Array.
	 */
	private static function is_list( array $value ): bool {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * An absolute http or https address with no whitespace or control characters.
	 *
	 * @param mixed $url Value.
	 */
	private static function http_url( $url ): bool {
		if ( ! is_string( $url ) || preg_match( '/[\s\x00-\x1f\x7f]/', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && ! empty( $parts['host'] ) && isset( $parts['scheme'] ) && in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true );
	}

	/**
	 * Ask the environment; anything but true, or a missing callable, is no.
	 *
	 * @param array  $env  The environment.
	 * @param string $name registered_widget, registered_element, attachment_editable or cleo_added.
	 * @param mixed  $arg  Its argument.
	 */
	private static function ask( array $env, string $name, $arg ): bool {
		return isset( $env[ $name ] ) && is_callable( $env[ $name ] ) && true === call_user_func( $env[ $name ], $arg );
	}
}
