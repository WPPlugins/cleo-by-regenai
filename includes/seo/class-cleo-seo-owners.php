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

	/**
	 * Detected owners as [{id, version, supported}], sorted by id.
	 */
	public static function detected(): array {
		$env = static::environment();
		ksort( $env );
		$out = array();
		foreach ( $env as $id => $version ) {
			$class = self::ADAPTERS[ $id ];
			$out[] = array(
				'id'        => $id,
				'version'   => $version,
				'supported' => $class::supported_version( $version ),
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
	 * The adapter to write through, or null on a conflict, an untested version,
	 * or SEOPress with its Titles module off.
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

	/** The seo_fields facts for Cleo_Capabilities. */
	public static function facts(): array {
		$found   = static::detected();
		$owner   = static::owner();
		$adapter = static::adapter();
		$vendor  = 'none' !== $owner && 'conflict' !== $owner;
		return array(
			'implemented'  => true,
			'dependency'   => true,
			'version'      => ! $vendor || $found[0]['supported'],
			// Only SEOPress with its Titles module off lands here (no adapter, tested version, one owner).
			'api'          => ! ( $vendor && null === $adapter && $found[0]['supported'] ),
			'owner'        => 'conflict' !== $owner,
			'permission'   => true,
			'integrations' => $found,
			'details'      => array(
				'owner'     => $owner,
				// An object when empty, so the wire form is {} and never [].
				'supported' => $adapter ? static::supported_matrix( $adapter ) : new stdClass(),
			),
		);
	}
}
