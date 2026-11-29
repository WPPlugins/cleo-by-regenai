<?php
/**
 * Turns a page's rendered content (the_content output) into plain Markdown.
 *
 * Kept inside the plugin rather than bundled from Composer: another plugin on
 * the same site may load a different version of a shared HTML-to-Markdown
 * library first, and two copies of one class name cannot coexist.
 *
 * Only what carries meaning survives: headings, paragraphs, lists, links,
 * images, emphasis, quotes, code, tables and rules. Scripts, styles, forms,
 * embeds and page-builder wrappers are dropped or passed through as text.
 * Pure: no WordPress calls, so every rule is unit tested.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Html_To_Markdown {

	/** Elements whose whole subtree is dropped. */
	const DROP = array(
		'script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'object', 'embed',
		'form', 'input', 'button', 'select', 'textarea', 'label', 'video', 'audio', 'source',
		'track', 'map', 'head', 'title', 'meta', 'link', 'nav', 'dialog',
	);

	/** Elements that start their own block. Anything else is inline. */
	const BLOCKS = array(
		'address', 'article', 'aside', 'blockquote', 'dd', 'details', 'div', 'dl', 'dt', 'figcaption',
		'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'ol',
		'p', 'pre', 'section', 'summary', 'table', 'ul', 'body', 'html', 'center',
	);

	/** Above this many bytes of HTML the page is not converted. */
	const MAX_HTML_BYTES = 2000000;

	/** Base for relative links and images. */
	private $base = '';

	/**
	 * @param string $html Rendered content.
	 * @param string $base Absolute URL that relative links resolve against (the page URL).
	 * @return string Markdown, trimmed, ending in one newline; '' when there is nothing to say.
	 */
	public static function convert( string $html, string $base = '' ): string {
		if ( '' === trim( $html ) || strlen( $html ) > self::MAX_HTML_BYTES ) {
			return '';
		}
		$self       = new self();
		$self->base = $base;
		$dom        = new DOMDocument();
		$previous   = libxml_use_internal_errors( true );
		// The XML declaration makes libxml read the bytes as UTF-8 rather than Latin-1.
		$dom->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$body = $dom->getElementsByTagName( 'body' )->item( 0 );
		if ( null === $body ) {
			return '';
		}
		$out = $self->blocks( $body );
		$out = preg_replace( "/\n{3,}/", "\n\n", $out );
		$out = trim( (string) $out );
		return '' === $out ? '' : $out . "\n";
	}

	/** The children of a block-level node, as Markdown blocks separated by blank lines. */
	private function blocks( DOMNode $node ): string {
		$out    = '';
		$inline = '';
		foreach ( $node->childNodes as $child ) {
			$name = $child instanceof DOMElement ? strtolower( $child->nodeName ) : '';
			if ( $child instanceof DOMElement && in_array( $name, self::DROP, true ) ) {
				continue;
			}
			if ( $child instanceof DOMElement && in_array( $name, self::BLOCKS, true ) ) {
				$out   .= $this->flush( $inline );
				$inline = '';
				$block  = $this->block( $child, $name );
				if ( '' !== trim( $block ) ) {
					$out .= $block . "\n\n";
				}
				continue;
			}
			$inline .= $this->inline( $child );
		}
		return $out . $this->flush( $inline );
	}

	private function flush( string $inline ): string {
		$text = self::tidy( $inline );
		return '' === $text ? '' : $text . "\n\n";
	}

	private function block( DOMElement $el, string $name ): string {
		switch ( $name ) {
			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$text = self::one_line( $this->inline_children( $el ) );
				return '' === $text ? '' : str_repeat( '#', (int) $name[1] ) . ' ' . $text;
			case 'p':
			case 'dt':
			case 'summary':
			case 'figcaption':
				return self::tidy( $this->inline_children( $el ) );
			case 'hr':
				return '---';
			case 'ul':
			case 'ol':
				return $this->list_block( $el, 'ol' === $name );
			case 'blockquote':
				$inner = trim( $this->blocks( $el ) );
				return '' === $inner ? '' : preg_replace( '/^> $/m', '>', preg_replace( '/^/m', '> ', $inner ) );
			case 'pre':
				return $this->pre( $el );
			case 'table':
				return $this->table( $el );
			case 'li':
				// A list item outside a list: treat it as a one-item list.
				return '- ' . self::indent( trim( $this->blocks( $el ) ), 2 );
			default:
				return trim( $this->blocks( $el ) );
		}
	}

	private function list_block( DOMElement $list_el, bool $ordered ): string {
		$lines  = array();
		$number = 1;
		if ( $ordered && $list_el->hasAttribute( 'start' ) && is_numeric( $list_el->getAttribute( 'start' ) ) ) {
			$number = max( 0, (int) $list_el->getAttribute( 'start' ) );
		}
		foreach ( $list_el->childNodes as $child ) {
			if ( ! $child instanceof DOMElement || 'li' !== strtolower( $child->nodeName ) ) {
				continue;
			}
			$marker = $ordered ? $number . '. ' : '- ';
			// One item's blocks (its text, a nested list) stay on consecutive lines, so the list stays tight.
			$body    = preg_replace( "/\n{2,}/", "\n", trim( $this->blocks( $child ) ) );
			$lines[] = $marker . self::indent( $body, strlen( $marker ) );
			++$number;
		}
		return implode( "\n", $lines );
	}

	private function pre( DOMElement $el ): string {
		$code = $el->textContent;
		$code = rtrim( str_replace( "\r\n", "\n", $code ), "\n" );
		if ( '' === trim( $code ) ) {
			return '';
		}
		// A fence longer than any run of backticks inside, so the code cannot close it.
		preg_match_all( '/`+/', $code, $runs );
		$longest = 0;
		foreach ( $runs[0] as $run ) {
			$longest = max( $longest, strlen( $run ) );
		}
		$fence = str_repeat( '`', max( 3, $longest + 1 ) );
		return $fence . "\n" . $code . "\n" . $fence;
	}

	private function table( DOMElement $table ): string {
		$rows = array();
		foreach ( $table->getElementsByTagName( 'tr' ) as $tr ) {
			$cells = array();
			foreach ( $tr->childNodes as $cell ) {
				if ( $cell instanceof DOMElement && in_array( strtolower( $cell->nodeName ), array( 'td', 'th' ), true ) ) {
					$cells[] = str_replace( '|', '\\|', self::one_line( $this->inline_children( $cell ) ) );
				}
			}
			if ( array() !== $cells ) {
				$rows[] = $cells;
			}
		}
		if ( array() === $rows ) {
			return '';
		}
		$width = max( array_map( 'count', $rows ) );
		$lines = array();
		foreach ( $rows as $i => $cells ) {
			$cells   = array_pad( $cells, $width, '' );
			$lines[] = '| ' . implode( ' | ', $cells ) . ' |';
			if ( 0 === $i ) {
				$lines[] = '|' . str_repeat( ' --- |', $width );
			}
		}
		return implode( "\n", $lines );
	}

	private function inline_children( DOMNode $node ): string {
		$out = '';
		foreach ( $node->childNodes as $child ) {
			$out .= $this->inline( $child );
		}
		return $out;
	}

	private function inline( DOMNode $node ): string {
		if ( $node instanceof DOMText ) {
			return self::escape( preg_replace( '/[\s\x{00A0}]+/u', ' ', $node->nodeValue ) );
		}
		if ( ! $node instanceof DOMElement ) {
			return '';
		}
		$name = strtolower( $node->nodeName );
		if ( in_array( $name, self::DROP, true ) ) {
			return '';
		}
		if ( in_array( $name, self::BLOCKS, true ) ) {
			// A block inside inline content (a div in a link, say): keep its text on its own line.
			return "\n" . trim( $this->blocks( $node ) ) . "\n";
		}
		// Elementor's counter prints its starting number and animates to this one.
		if ( $node->hasAttribute( 'data-to-value' ) ) {
			return self::escape( $node->getAttribute( 'data-to-value' ) );
		}
		switch ( $name ) {
			case 'br':
				return "  \n";
			case 'strong':
			case 'b':
				return self::wrap( $this->inline_children( $node ), '**' );
			case 'em':
			case 'i':
				return self::wrap( $this->inline_children( $node ), '*' );
			case 'del':
			case 's':
			case 'strike':
				return self::wrap( $this->inline_children( $node ), '~~' );
			case 'code':
			case 'kbd':
			case 'samp':
				return self::code( $node->textContent );
			case 'a':
				return $this->link( $node );
			case 'img':
				return $this->image( $node );
			default:
				return $this->inline_children( $node );
		}
	}

	private function link( DOMElement $a ): string {
		$text = trim( $this->inline_children( $a ) );
		$href = $this->url( $a->getAttribute( 'href' ) );
		if ( null === $href || 0 === strpos( $href, '#' ) ) {
			return $text;
		}
		if ( '' === $text ) {
			return '';
		}
		return '[' . $text . '](' . $href . ')';
	}

	private function image( DOMElement $img ): string {
		$src = $this->url( $img->getAttribute( 'src' ) );
		if ( null === $src || 0 === strpos( $src, 'data:' ) ) {
			return '';
		}
		$alt = self::escape( self::one_line( $img->getAttribute( 'alt' ) ) );
		return '![' . $alt . '](' . $src . ')';
	}

	/**
	 * A link target safe to print inside (...): absolute http(s), a site-relative
	 * path resolved against the base, a fragment, or mailto/tel. Anything else
	 * (javascript:, data: links) is null and the link is printed as text only.
	 */
	private function url( string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}
		if ( 0 === strpos( $raw, '#' ) ) {
			return $raw;
		}
		if ( 1 === preg_match( '#^(https?:)?//#i', $raw ) ) {
			$url = 0 === strpos( $raw, '//' ) ? 'https:' . $raw : $raw;
		} elseif ( 1 === preg_match( '#^(mailto|tel):#i', $raw ) ) {
			$url = $raw;
		} elseif ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $raw ) ) {
			return null;
		} else {
			$url = self::resolve( $this->base, $raw );
			if ( null === $url ) {
				return null;
			}
		}
		// Spaces and parentheses would end the Markdown link early.
		return str_replace( array( ' ', '(', ')' ), array( '%20', '%28', '%29' ), $url );
	}

	/** A relative reference resolved against an absolute base, or null without one. */
	private static function resolve( string $base, string $ref ): ?string {
		$parts = wp_parse_url( $base );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		if ( 0 === strpos( $ref, '/' ) ) {
			return $origin . $ref;
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		$dir  = substr( $path, 0, (int) strrpos( $path, '/' ) + 1 );
		return $origin . ( '' === $dir ? '/' : $dir ) . $ref;
	}

	private static function wrap( string $text, string $mark ): string {
		$trimmed = trim( $text );
		if ( '' === $trimmed ) {
			return $text;
		}
		// Keep the surrounding spaces outside the markers, or Markdown ignores them.
		$lead  = ( '' !== $text && ' ' === $text[0] ) ? ' ' : '';
		$trail = ( '' !== $text && ' ' === substr( $text, -1 ) ) ? ' ' : '';
		return $lead . $mark . $trimmed . $mark . $trail;
	}

	private static function code( string $text ): string {
		$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
		if ( '' === trim( $text ) ) {
			return '';
		}
		$fence = false !== strpos( $text, '`' ) ? '`` ' : '`';
		return $fence . $text . strrev( $fence );
	}

	/** Backslash the characters that would otherwise turn plain text into Markdown. */
	private static function escape( string $text ): string {
		return preg_replace( '/([\\\\`*_\[\]<>])/', '\\\\$1', $text );
	}

	/** Inline content as tidy lines: no stray spaces, block markers at a line start escaped. */
	private static function tidy( string $text ): string {
		$lines = explode( "\n", $text );
		$out   = array();
		foreach ( $lines as $line ) {
			$hard = '  ' === substr( $line, -2 );
			$line = trim( preg_replace( '/[ \t]+/', ' ', $line ) );
			if ( '' === $line ) {
				continue;
			}
			// "1. ", "# ", "- ", "+ " or "> " at the start of a paragraph line would become a list, heading or quote.
			$line  = preg_replace( '/^(\d+)\. /', '$1\\. ', $line );
			$line  = preg_replace( '/^([#+\-])( |$)/', '\\\\$1$2', $line );
			$out[] = $line . ( $hard ? '  ' : '' );
		}
		return rtrim( implode( "\n", $out ) );
	}

	private static function one_line( string $text ): string {
		return trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
	}

	private static function indent( string $text, int $width ): string {
		return str_replace( "\n", "\n" . str_repeat( ' ', $width ), $text );
	}
}
