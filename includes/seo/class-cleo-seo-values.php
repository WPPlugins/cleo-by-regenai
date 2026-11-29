<?php
/**
 * Literal-value rules for SEO field writes.
 *
 * Titles and descriptions are stored exactly as CLEO sent them or refused:
 * nothing here rewrites a value, and nothing a SEO plugin could expand as a
 * template variable gets through. Messages are fixed text, never the input.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Values {

	const OWNERS = array( 'yoast', 'rank_math', 'aioseo', 'seopress', 'the_seo_framework', 'none' );

	const MAX_LENGTH = array(
		'title'       => 512,
		'description' => 2048,
	);

	const MAX_CANONICAL_BYTES = 2048;

	/**
	 * Check a title or description.
	 *
	 * @param string $field title or description.
	 * @param string $value Candidate value.
	 * @return true|WP_Error
	 */
	public static function check_text( string $field, string $value ) {
		if ( ! isset( self::MAX_LENGTH[ $field ] ) ) {
			return Cleo_REST::error( 'cleo_invalid_request', 400 );
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
		if ( '' === trim( $value ) || $length > self::MAX_LENGTH[ $field ] ) {
			return Cleo_REST::error( 'cleo_invalid_request', 400 );
		}
		if ( false !== strpos( $value, '%%' )
			|| false !== strpos( $value, '%|%' )
			// A variable name between percent signs (%title%, %customfield(x)%), never "20%-30%".
			|| 1 === preg_match( '/%[A-Za-z_][A-Za-z0-9_]*(\([^()%]*\))?%/', $value )
			|| 1 === preg_match( '/#[A-Za-z_]/', $value ) ) {
			return Cleo_REST::error( 'cleo_invalid_request', 400, array( 'reason' => 'template_syntax' ) );
		}
		if ( sanitize_text_field( $value ) !== $value ) {
			return Cleo_REST::error( 'cleo_invalid_request', 400, array( 'reason' => 'would_change' ) );
		}
		return true;
	}

	/**
	 * Check a canonical URL: absolute http(s), no user info or fragment, and on
	 * this site's host unless the host is allow-listed.
	 *
	 * @param string   $url           Candidate URL.
	 * @param string[] $allowed_hosts Extra hosts that may be canonical targets.
	 * @return true|WP_Error
	 */
	public static function check_canonical( string $url, array $allowed_hosts ) {
		if ( strlen( $url ) > self::MAX_CANONICAL_BYTES || false !== strpos( $url, '#' ) ) {
			return Cleo_REST::error( 'cleo_invalid_request', 400 );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] )
			|| ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return Cleo_REST::error( 'cleo_invalid_request', 400 );
		}
		$host = strtolower( $parts['host'] );
		$home = wp_parse_url( home_url() );
		$own  = is_array( $home ) && isset( $home['host'] ) ? strtolower( $home['host'] ) : '';
		// The site's own address is its host with its scheme and port: another scheme or port is another site.
		if ( $host === $own && self::same_origin( $parts, $home ) ) {
			return true;
		}
		if ( $host !== $own && in_array( $host, array_map( 'strtolower', $allowed_hosts ), true ) ) {
			return true;
		}
		return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'external_canonical' ) );
	}

	/**
	 * Whether two parsed URLs share a scheme and an effective port (an absent
	 * port is the scheme's default).
	 */
	private static function same_origin( array $a, array $b ): bool {
		$scheme_a = isset( $a['scheme'] ) ? strtolower( $a['scheme'] ) : '';
		$scheme_b = isset( $b['scheme'] ) ? strtolower( $b['scheme'] ) : '';
		if ( $scheme_a !== $scheme_b ) {
			return false;
		}
		$default = 'https' === $scheme_a ? 443 : 80;
		$port_a  = isset( $a['port'] ) ? (int) $a['port'] : $default;
		$port_b  = isset( $b['port'] ) ? (int) $b['port'] : $default;
		return $port_a === $port_b;
	}

	/**
	 * Request body schema for an SEO field patch. Closed at every depth.
	 */
	public static function patch_schema(): array {
		$hash  = array(
			'type'    => 'string',
			'pattern' => '^[a-f0-9]{64}$',
		);
		$value = array(
			'type'     => 'string',
			'nullable' => true,
		);
		return array(
			'type'       => 'object',
			'required'   => array( 'operation_id', 'expected', 'fields' ),
			'properties' => array(
				'operation_id' => array(
					'type'    => 'string',
					'pattern' => '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$',
				),
				'expected'     => array(
					'type'       => 'object',
					'required'   => array( 'permalink', 'owner', 'hashes' ),
					'properties' => array(
						'permalink' => array( 'type' => 'string' ),
						'owner'     => array(
							'type' => 'string',
							'enum' => self::OWNERS,
						),
						'hashes'    => array(
							'type'       => 'object',
							'properties' => array(
								'title'       => $hash,
								'description' => $hash,
								'canonical'   => $hash,
							),
						),
					),
				),
				'fields'       => array(
					'type'          => 'object',
					'minProperties' => 1,
					'maxProperties' => 3,
					'properties'    => array(
						'title'       => $value,
						'description' => $value,
						'canonical'   => $value,
					),
				),
			),
		);
	}

	/**
	 * Fingerprint of one field's stored state, for stale-write detection.
	 *
	 * @param int         $blog_id Blog id.
	 * @param string      $kind    Target kind.
	 * @param int|null    $id      Target id, null for the home page.
	 * @param string      $field   title, description or canonical.
	 * @param bool        $exists  Whether a stored value exists.
	 * @param string|null $value   The stored value.
	 */
	public static function field_hash( int $blog_id, string $kind, ?int $id, string $field, bool $exists, ?string $value ): string {
		return hash( 'sha256', wp_json_encode( array( $blog_id, $kind, $id, $field, $exists, $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}
