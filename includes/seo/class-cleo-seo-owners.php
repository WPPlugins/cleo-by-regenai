<?php
/**
 * Which SEO plugin owns titles on this blog.
 *
 * Detection reads loaded code only (constants, classes, functions), so it is
 * correct for network-active and must-use plugins and is meant to run after
 * plugins_loaded. A free plugin and its premium add-on are one owner. The
 * plugin never picks a winner: two owners is a conflict and nothing is written.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Owners {

	/** Owner id => adapter class. Ids are lower_snake and sorted in reports. */
	const ADAPTERS = array(
		'aioseo'            => 'Cleo_SEO_AIOSEO',
		'rank_math'         => 'Cleo_SEO_Rank_Math',
		'seopress'          => 'Cleo_SEO_SEOPress',
		'the_seo_framework' => 'Cleo_SEO_TSF',
		'yoast'             => 'Cleo_SEO_Yoast',
	);

	/**
	 * The owners active right now as id => version (null when it exposes none).
	 * Tests override this to choose the environment.
	 *
	 * @return array<string,?string>
	 */
	protected static function environment(): array {
		$present = array(
			'yoast'             => defined( 'WPSEO_VERSION' ) && class_exists( 'WPSEO_Meta', false ),
			'rank_math'         => defined( 'RANK_MATH_VERSION' ) && class_exists( 'RankMath\\Helper', false ),
			// All in One SEO and The SEO Framework load their model classes on
			// first use, so a class probe misses them on a real site (and CLEO
			// would print beside them). Their main file's constant and function are
			// always there once the plugin is active.
			'aioseo'            => defined( 'AIOSEO_VERSION' ) && function_exists( 'aioseo' ),
			'seopress'          => defined( 'SEOPRESS_VERSION' ),
			'the_seo_framework' => defined( 'THE_SEO_FRAMEWORK_VERSION' ) && function_exists( 'tsf' ),
		);
		$out     = array();
		foreach ( self::ADAPTERS as $id => $class ) {
			if ( $present[ $id ] ) {
				$out[ $id ] = ( new $class() )->version();
			}
		}
		return $out;
	}

	/** The vendor names an adapter class calls that this install lacks. Tests override this. */
	protected static function api_missing( string $class ): array {
		return $class::api_missing();
	}

	/**
	 * Why CLEO may or may not write through an owner at this version: 'ok',
	 * 'untested' (outside the adapter's bounds), 'refused' (CLEO's server
	 * asked this site to refuse it) or 'api_missing' (a call it makes is gone).
	 */
	public static function state( string $id, ?string $version ): string {
		if ( ! isset( self::ADAPTERS[ $id ] ) ) {
			// A neighbour printing every field (Cleo_SEO_Neighbours): CLEO has no adapter for it.
			return 'no_adapter';
		}
		$class = self::ADAPTERS[ $id ];
		if ( ! $class::supported_version( $version ) ) {
			return 'untested';
		}
		if ( Cleo_Vendor_Gate::refused( $id, $version ) ) {
			return 'refused';
		}
		return array() === static::api_missing( $class ) ? 'ok' : 'api_missing';
	}

	/**
	 * Detected owners as [{id, version, supported}], sorted by id. A neighbour
	 * printing every field counts as an owner without an adapter.
	 */
	public static function detected(): array {
		$env = static::environment();
		foreach ( Cleo_SEO_Neighbours::full() as $id ) {
			$env[ $id ] = null;
		}
		ksort( $env );
		$out = array();
		foreach ( $env as $id => $version ) {
			$out[] = array(
				'id'        => $id,
				'version'   => $version,
				'supported' => 'ok' === static::state( $id, $version ),
			);
		}
		return $out;
	}

	/** An owner id, 'none' or 'conflict'. */
	public static function owner(): string {
		$found = static::detected();
		if ( count( $found ) > 1 ) {
			return 'conflict';
		}
		return $found ? $found[0]['id'] : 'none';
	}

	/**
	 * The adapter to write through, or null on a conflict, a version that is
	 * not 'ok' (state()), or SEOPress with its Titles module off.
	 */
	public static function adapter(): ?Cleo_SEO_Adapter {
		$owner = static::owner();
		if ( 'none' === $owner ) {
			return new Cleo_SEO_Core();
		}
		if ( 'conflict' === $owner ) {
			return null;
		}
		$found = static::detected();
		if ( ! $found[0]['supported'] ) {
			return null;
		}
		if ( 'seopress' === $owner && ! Cleo_SEO_SEOPress::titles_enabled() ) {
			return null;
		}
		$class = self::ADAPTERS[ $owner ];
		return new $class();
	}

	/**
	 * Fields the adapter can write per kind: a post is probed as a page, a term
	 * as a category, the home page on its own.
	 *
	 * @return array{post:string[],term:string[],home:string[]}
	 */
	public static function supported_matrix( Cleo_SEO_Adapter $a ): array {
		$probes = array(
			'post' => array( 'post', 'page' ),
			'term' => array( 'term', 'category' ),
			'home' => array( 'home', null ),
		);
		$out    = array();
		foreach ( $probes as $name => $probe ) {
			$out[ $name ] = array();
			foreach ( Cleo_SEO_Core::FIELDS as $field ) {
				if ( $a->supports( $probe[0], $probe[1], $field ) ) {
					$out[ $name ][] = $field;
				}
			}
		}
		return $out;
	}

	/**
	 * The detected owners plus each neighbour that prints only some fields,
	 * so the report names every plugin whose output CLEO stepped around.
	 */
	private static function with_partial_neighbours( array $found ): array {
		foreach ( Cleo_SEO_Neighbours::partial() as $id ) {
			$found[] = array(
				'id'        => $id,
				'version'   => null,
				'supported' => false,
			);
		}
		usort(
			$found,
			function ( $a, $b ) {
				return strcmp( $a['id'], $b['id'] );
			}
		);
		return $found;
	}

	/** The seo_fields facts for Cleo_Capabilities. */
	public static function facts(): array {
		$found   = static::detected();
		$owner   = static::owner();
		$adapter = static::adapter();
		$vendor  = 'none' !== $owner && 'conflict' !== $owner;
		$state   = $vendor ? static::state( $owner, $found[0]['version'] ) : 'ok';
		// An owner CLEO has no adapter for is someone else's output: an owner conflict.
		$foreign = 'no_adapter' === $state;
		return array(
			'implemented'  => true,
			'dependency'   => true,
			'version'      => $foreign || 'ok' === $state || 'api_missing' === $state,
			// A missing vendor call, or SEOPress with its Titles module off (no adapter for a usable version).
			'api'          => ! $vendor || $foreign || ( 'api_missing' !== $state && ! ( 'ok' === $state && null === $adapter ) ),
			'owner'        => 'conflict' !== $owner && ! $foreign,
			'permission'   => true,
			'integrations' => static::with_partial_neighbours( $found ),
			'details'      => array(
				'owner'     => $owner,
				// An object when empty, so the wire form is {} and never [].
				'supported' => $adapter ? static::supported_matrix( $adapter ) : new stdClass(),
			),
		);
	}
}
