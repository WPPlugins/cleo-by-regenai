<?php
/**
 * Serves /llms.txt and /llms-full.txt from text the site owner published in CLEO.
 *
 * No file is written. The scheduled task downloads CLEO's text, checks it, and
 * keeps one copy in an option; a visitor's request is answered from that copy
 * and never waits on the network.
 *
 * The plugin is a guest at /llms.txt. A real file wins at the web server before
 * WordPress runs, and when an SEO plugin or another rewrite rule claims the
 * address the plugin steps aside instead of competing on load order.
 *
 * Everything in the first half of this class is pure, so the rules that protect
 * a client's public site are unit tested without WordPress.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Llms {

	/** Feature key in cleo_wp_features (Spec 1, SC2 and SC5). */
	const FEATURE = 'llms_txt';

	/** The served copy: txt and full bodies with their hashes. Not autoloaded. */
	const OPTION_COPY = 'cleo_llms_copy';

	/** Download bookkeeping (last failure), so a broken download backs off. Not autoloaded. */
	const OPTION_SYNC = 'cleo_llms_sync';

	/** "{plugin version}:on|off", the rewrite state last flushed. Autoloaded, read on init. */
	const OPTION_RULES = 'cleo_llms_rules';

	/** Size caps in bytes, matched by CLEO's own publish check. */
	const MAX_BYTES = array(
		'txt'  => 100000,
		'full' => 1000000,
	);

	/** Who answers /llms.txt, in the order the first true fact wins. */
	const OWNERS = array( 'none', 'yoast', 'rank_math', 'aioseo', 'website_llms_txt', 'other_rule', 'file', 'subfolder' );

	const PRECEDENCE = array( 'subfolder', 'file', 'yoast', 'aioseo', 'rank_math', 'website_llms_txt', 'other_rule' );

	/**
	 * Who owns /llms.txt on this site, from facts gathered by detect_env().
	 *
	 * @param array $env Fact name => bool. Only a strict true counts.
	 * @return string One of OWNERS.
	 */
	public static function owner( array $env ): string {
		foreach ( self::PRECEDENCE as $fact ) {
			if ( isset( $env[ $fact ] ) && true === $env[ $fact ] ) {
				return $fact;
			}
		}
		return 'none';
	}

	/**
	 * Facts about who else answers /llms.txt on this site. Reads WordPress.
	 *
	 * @return array Fact name => bool, the input owner() expects.
	 */
	public static function detect_env(): array {
		$env = array();
		foreach ( self::PRECEDENCE as $fact ) {
			$env[ $fact ] = false;
		}
		$checks = array(
			'subfolder'        => array( __CLASS__, 'home_in_subfolder' ),
			'file'             => array( __CLASS__, 'real_file_present' ),
			'yoast'            => array( __CLASS__, 'yoast_llms_on' ),
			'aioseo'           => array( __CLASS__, 'aioseo_llms_on' ),
			'rank_math'        => array( __CLASS__, 'rank_math_llms_on' ),
			'website_llms_txt' => array( __CLASS__, 'website_llms_txt_active' ),
			'other_rule'       => array( __CLASS__, 'foreign_rule_registered' ),
		);
		foreach ( $checks as $fact => $check ) {
			try {
				$env[ $fact ] = true === call_user_func( $check );
			} catch ( \Throwable $e ) {
				$env[ $fact ] = false;
			}
		}
		return $env;
	}

	/*
	 * Each check below only READS another plugin's public state, through the
	 * class or function that plugin documents. Nothing here changes another
	 * plugin's settings, files or rules.
	 */

	private static function home_in_subfolder(): bool {
		$path = wp_parse_url( home_url(), PHP_URL_PATH );
		return is_string( $path ) && '' !== trim( $path, '/' );
	}

	private static function real_file_present(): bool {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$dirs = array( get_home_path() );
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$dirs[] = sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) );
		}
		foreach ( $dirs as $dir ) {
			if ( '' !== $dir && file_exists( trailingslashit( $dir ) . 'llms.txt' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function yoast_llms_on(): bool {
		return class_exists( 'WPSEO_Options' ) && true === WPSEO_Options::get( 'enable_llms_txt', false );
	}

	private static function aioseo_llms_on(): bool {
		if ( ! function_exists( 'aioseo' ) ) {
			return false;
		}
		$llms = aioseo()->options->sitemap->llms->all();
		return is_array( $llms ) && ! empty( $llms['enable'] );
	}

	private static function rank_math_llms_on(): bool {
		return class_exists( '\\RankMath\\Helper' ) && true === \RankMath\Helper::is_module_active( 'llms-txt' );
	}

	private static function website_llms_txt_active(): bool {
		return defined( 'WEBSITE_LLMS_TXT_VERSION' );
	}

	private static function foreign_rule_registered(): bool {
		global $wp_rewrite;
		return isset( $wp_rewrite->extra_rules_top ) && is_array( $wp_rewrite->extra_rules_top )
			&& self::foreign_rule( $wp_rewrite->extra_rules_top );
	}

	/** Our two rewrite rules, regex => query, registered at the top. */
	public static function rewrite_rules(): array {
		return array(
			'^llms\\.txt$'      => 'index.php?cleo_llms=txt',
			'^llms-full\\.txt$' => 'index.php?cleo_llms=full',
		);
	}

	/**
	 * Whether a rewrite rule that is not ours answers /llms.txt or
	 * /llms-full.txt. Rank Math and Website LLMs.txt register such rules; so
	 * may plugins we do not know by name.
	 *
	 * @param array $rules Regex => query, as in WP_Rewrite::$extra_rules_top.
	 */
	public static function foreign_rule( array $rules ): bool {
		foreach ( $rules as $regex => $query ) {
			if ( is_string( $query ) && false !== strpos( $query, 'cleo_llms=' ) ) {
				continue;
			}
			foreach ( array( 'llms.txt', 'llms-full.txt' ) as $path ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- another plugin's regex may not compile.
				if ( 1 === @preg_match( '#' . str_replace( '#', '\\#', (string) $regex ) . '#', $path ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether the stored rewrite state was computed by this plugin version.
	 * Anything else (activation deleted it, an upgrade, garbage) means init
	 * recomputes it once and flushes.
	 *
	 * @param mixed $stored The cleo_llms_rules option.
	 */
	public static function state_is_current( $stored, string $version ): bool {
		return is_string( $stored ) && ( $version . ':on' === $stored || $version . ':off' === $stored );
	}

	/** Whether a stored rewrite state wants our rules registered. */
	public static function state_on( $stored ): bool {
		return is_string( $stored ) && ':on' === substr( $stored, -3 );
	}

	/**
	 * The rewrite state to keep flushed: "{version}:on" when our rules should
	 * exist, otherwise "{version}:off". Rules are flushed once when it changes.
	 */
	public static function rules_state( bool $switch_on, ?array $copy, string $owner, string $version ): string {
		$on = $switch_on && 'none' === $owner && isset( $copy['txt']['body'] );
		return $version . ( $on ? ':on' : ':off' );
	}

	/**
	 * Whether a downloaded body may replace the stored copy.
	 */
	public static function valid_body( string $kind, string $body, string $sha256, int $bytes ): bool {
		if ( ! isset( self::MAX_BYTES[ $kind ] ) ) {
			return false;
		}
		$length = strlen( $body );
		if ( 0 === $length || $length !== $bytes || $length > self::MAX_BYTES[ $kind ] ) {
			return false;
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $sha256 ) || ! hash_equals( $sha256, hash( 'sha256', $body ) ) ) {
			return false;
		}
		if ( false !== strpos( $body, "\0" ) ) {
			return false;
		}
		return 1 === preg_match( '//u', $body );
	}

	/**
	 * The X-Cleo-Llms-State value sent with each check-in. No content, only
	 * the switch, the hashes being served, who else owns the address and the
	 * plugin version.
	 */
	public static function state_header( bool $switch_on, ?array $copy, string $owner, string $version ): string {
		if ( ! in_array( $owner, self::OWNERS, true ) ) {
			$owner = 'other_rule';
		}
		return sprintf(
			'switch=%s;txt=%s;full=%s;owner=%s;plugin=%s',
			$switch_on ? 'on' : 'off',
			self::copy_hash( $copy, 'txt' ),
			self::copy_hash( $copy, 'full' ),
			$owner,
			preg_match( '/^\d+\.\d+\.\d+$/', $version ) ? $version : '0.0.0'
		);
	}

	private static function copy_hash( ?array $copy, string $kind ): string {
		return isset( $copy[ $kind ]['sha256'] ) && is_string( $copy[ $kind ]['sha256'] )
			? $copy[ $kind ]['sha256']
			: '-';
	}

	/**
	 * Whether a request for this kind is answered from our copy.
	 */
	public static function should_serve( string $kind, bool $switch_on, ?array $copy, string $owner ): bool {
		return $switch_on
			&& 'none' === $owner
			&& isset( self::MAX_BYTES[ $kind ] )
			&& isset( $copy[ $kind ]['body'], $copy[ $kind ]['sha256'] )
			&& is_string( $copy[ $kind ]['body'] );
	}

	/** Seconds to wait after a failed download before trying again. */
	const RETRY_AFTER = 900;

	/**
	 * Whether the check-in reply's `llms` value has the agreed shape:
	 * {txt: {sha256, bytes}, full: {sha256, bytes} | null}.
	 */
	public static function valid_descriptor( $descriptor ): bool {
		if ( ! is_array( $descriptor ) || ! array_key_exists( 'txt', $descriptor ) || ! self::valid_entry( $descriptor['txt'] ) ) {
			return false;
		}
		$full = array_key_exists( 'full', $descriptor ) ? $descriptor['full'] : null;
		return null === $full || self::valid_entry( $full );
	}

	private static function valid_entry( $entry ): bool {
		return is_array( $entry )
			&& isset( $entry['sha256'], $entry['bytes'] )
			&& is_string( $entry['sha256'] )
			&& 1 === preg_match( '/^[0-9a-f]{64}$/', $entry['sha256'] )
			&& is_int( $entry['bytes'] )
			&& $entry['bytes'] > 0;
	}

	/**
	 * Bring the stored copy in line with what CLEO publishes. Runs on the
	 * scheduled task or a settings save, never during a visitor's request.
	 *
	 * The copy is replaced in one write, and only when every file it needs
	 * downloaded and passed valid_body(). Anything less leaves the site
	 * serving exactly what it served before.
	 *
	 * @param object   $store      Cleo_Store or a test double.
	 * @param callable $http       wp_remote_request-compatible transport.
	 * @param array    $descriptor The `llms` value from the check-in reply, or null.
	 * @return string updated | unchanged | cleared | failed | backoff
	 */
	public static function sync( $store, callable $http, string $api_base, string $secret_key, ?array $descriptor, bool $switch_on, int $now ): string {
		$old = $store->get( self::OPTION_COPY, null );
		$old = is_array( $old ) ? $old : null;

		if ( ! $switch_on || null === $descriptor ) {
			if ( null === $old ) {
				return 'unchanged';
			}
			$store->delete( self::OPTION_COPY );
			$store->delete( self::OPTION_SYNC );
			return 'cleared';
		}

		if ( ! self::valid_descriptor( $descriptor ) ) {
			return 'failed';
		}

		$new     = array();
		$needed  = array();
		$changed = false;
		foreach ( array_keys( self::MAX_BYTES ) as $kind ) {
			$want = isset( $descriptor[ $kind ] ) ? $descriptor[ $kind ] : null;
			if ( null === $want ) {
				$new[ $kind ] = null;
				$changed      = $changed || isset( $old[ $kind ] );
			} elseif ( self::intact( isset( $old[ $kind ] ) ? $old[ $kind ] : null ) && $old[ $kind ]['sha256'] === $want['sha256'] ) {
				// Reused only while the stored body still hashes to its own
				// fingerprint; a damaged copy is downloaded again.
				$new[ $kind ] = $old[ $kind ];
			} else {
				$needed[ $kind ] = $want;
			}
		}

		if ( empty( $needed ) ) {
			if ( ! $changed ) {
				return 'unchanged';
			}
			$new['fetched_at'] = $now;
			$store->set( self::OPTION_COPY, $new, false );
			return 'updated';
		}

		$sync = $store->get( self::OPTION_SYNC, array() );
		if ( is_array( $sync ) && isset( $sync['last_failure_at'] ) && $now - (int) $sync['last_failure_at'] < self::RETRY_AFTER ) {
			return 'backoff';
		}

		foreach ( $needed as $kind => $want ) {
			$body = self::download( $http, $api_base, $secret_key, $kind );
			if ( null === $body || ! self::valid_body( $kind, $body, $want['sha256'], $want['bytes'] ) ) {
				$store->set( self::OPTION_SYNC, array( 'last_failure_at' => $now ), false );
				return 'failed';
			}
			$new[ $kind ] = array(
				'sha256' => $want['sha256'],
				'body'   => $body,
			);
		}

		$new['fetched_at'] = $now;
		$store->set( self::OPTION_COPY, $new, false );
		$store->delete( self::OPTION_SYNC );
		return 'updated';
	}

	/** A stored entry whose body still hashes to its recorded sha256. */
	private static function intact( $entry ): bool {
		return is_array( $entry )
			&& isset( $entry['sha256'], $entry['body'] )
			&& is_string( $entry['sha256'] )
			&& is_string( $entry['body'] )
			&& hash_equals( $entry['sha256'], hash( 'sha256', $entry['body'] ) );
	}

	private static function download( callable $http, string $api_base, string $secret_key, string $kind ): ?string {
		try {
			$response = call_user_func(
				$http,
				rtrim( $api_base, '/' ) . '/c/llms/' . $kind,
				array(
					'method'              => 'GET',
					'timeout'             => 15,
					'blocking'            => true,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_BYTES[ $kind ] + 1,
					'headers'             => array( 'X-Cleo-Key' => $secret_key ),
				)
			);
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		return is_string( $body ) ? $body : null;
	}

	/**
	 * The settings page's status line.
	 *
	 * @param callable $format Turns a timestamp into the site's date and time.
	 */
	public static function status_line( bool $switch_on, ?array $copy, string $owner, callable $format ): string {
		if ( ! $switch_on ) {
			return __( 'Off', 'cleo-by-regenai' );
		}
		$owners = array(
			'subfolder'        => __( 'Not available: WordPress runs in a subfolder, so it cannot answer /llms.txt at the domain root', 'cleo-by-regenai' ),
			'file'             => __( "Not serving: a file named llms.txt is in your site's root folder", 'cleo-by-regenai' ),
			'yoast'            => __( "Not serving: Yoast SEO's llms.txt setting is on", 'cleo-by-regenai' ),
			'aioseo'           => __( "Not serving: All in One SEO's llms.txt setting is on", 'cleo-by-regenai' ),
			'rank_math'        => __( "Not serving: Rank Math's llms.txt module is on", 'cleo-by-regenai' ),
			'website_llms_txt' => __( 'Not serving: the Website LLMs.txt plugin serves it', 'cleo-by-regenai' ),
			'other_rule'       => __( 'Not serving: another plugin serves llms.txt', 'cleo-by-regenai' ),
		);
		if ( isset( $owners[ $owner ] ) ) {
			return $owners[ $owner ];
		}
		if ( ! isset( $copy['txt']['body'] ) ) {
			return __( 'Waiting for you to publish in CLEO', 'cleo-by-regenai' );
		}
		/* translators: %s: date and time the text was collected from CLEO. */
		return sprintf( __( "Serving CLEO's version, collected %s", 'cleo-by-regenai' ), call_user_func( $format, (int) $copy['fetched_at'] ) );
	}

	/**
	 * Turning the switch off removes the copy, so /llms.txt behaves as it did
	 * before. Turning it back on collects a fresh copy straight away.
	 */
	public static function on_switch_change( $store, bool $was_on, bool $now_on ): void {
		if ( $was_on && ! $now_on ) {
			$store->delete( self::OPTION_COPY );
			$store->delete( self::OPTION_SYNC );
		}
	}

	/**
	 * Headers and body for a served file. The text came from a remote server,
	 * so it goes out as plain text that a browser will not sniff into HTML.
	 */
	public static function response( string $kind, array $copy ): array {
		return array(
			'headers' => array(
				'Content-Type'           => 'text/plain; charset=utf-8',
				'X-Content-Type-Options' => 'nosniff',
				'X-Cleo-Llms'            => (string) $copy[ $kind ]['sha256'],
				'Cache-Control'          => 'public, max-age=300',
			),
			'body'    => (string) $copy[ $kind ]['body'],
		);
	}
}
