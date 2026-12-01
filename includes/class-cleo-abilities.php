<?php
/**
 * Read-only WordPress abilities, for AI agents on the site (CLEO-966).
 *
 * WordPress 6.9 added the Abilities API: named actions an AI agent on the site
 * can call through the MCP Adapter or the agents inside Elementor, Rank Math
 * and SEOPress. These three let an admin ask that agent how the site is doing
 * and get CLEO's answer.
 *
 * Two rules hold for every ability here:
 *
 * - Read-only. None of them changes anything on the site.
 * - Free to run. None of them makes a request. CLEO's numbers arrive with the
 *   settings check the plugin already does (Cleo_Config::insights()), and an
 *   ability answers from that stored copy. The rest is read from WordPress.
 *
 * Admins only (manage_options). Registered only where the API exists, because
 * the plugin still supports WordPress 6.0.
 *
 * The builders are pure and take what they need as arguments; gather_*()
 * reads WordPress and the plugin's options to feed them.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Abilities {

	const CATEGORY = 'cleo-by-regenai';

	const SITE_STATUS = 'cleo-by-regenai/site-status';
	const CRAWLERS    = 'cleo-by-regenai/ai-crawler-summary';
	const AI_SEARCH   = 'cleo-by-regenai/ai-search-score';

	// --- registration -------------------------------------------------------

	/** On wp_abilities_api_categories_init. */
	public static function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'CLEO', 'cleo-by-regenai' ),
				'description' => __( 'Read-only answers from CLEO about this site: connection, AI crawler visits and the AI Search score.', 'cleo-by-regenai' ),
			)
		);
	}

	/** On wp_abilities_api_init. */
	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::definitions() as $name => $args ) {
			wp_register_ability( $name, $args );
		}
	}

	/** Name => wp_register_ability() arguments. */
	public static function definitions(): array {
		$shared = array(
			'category'            => self::CATEGORY,
			'input_schema'        => array(),
			'permission_callback' => array( __CLASS__, 'can_read' ),
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'show_in_rest' => true,
				// 7.1's single exposure flag, and the key MCP Adapter
				// releases before it read. Neither grants access:
				// permission_callback still decides who may call.
				'public'       => true,
				'mcp'          => array( 'public' => true ),
			),
		);

		return array(
			self::SITE_STATUS => array_merge(
				$shared,
				array(
					'label'            => __( 'CLEO status on this site', 'cleo-by-regenai' ),
					'description'      => __( 'Whether this site is connected to CLEO, when it last synced, whether AI crawler visits behind the page cache are counted, who serves llms.txt, and which SEO plugin CLEO writes titles and descriptions into.', 'cleo-by-regenai' ),
					'output_schema'    => self::site_status_schema(),
					'execute_callback' => array( __CLASS__, 'execute_site_status' ),
				)
			),
			self::CRAWLERS    => array_merge(
				$shared,
				array(
					'label'            => __( 'AI crawler visits', 'cleo-by-regenai' ),
					'description'      => __( 'How many times AI crawlers (answer engines, search indexers and model trainers) visited this site in the last 7 and 28 days, and which crawlers visited most, as counted by CLEO. Counts run to the "through" date.', 'cleo-by-regenai' ),
					'output_schema'    => self::crawlers_schema(),
					'execute_callback' => array( __CLASS__, 'execute_crawlers' ),
				)
			),
			self::AI_SEARCH   => array_merge(
				$shared,
				array(
					'label'            => __( 'AI Search score', 'cleo-by-regenai' ),
					'description'      => __( "CLEO's AI Search score for this site, out of 100: how often AI answer engines recommend and cite it when people ask questions that do not name the brand, over the last 28 days. Includes the grade (Weak, Building, Strong or Leading), whether it is rated or provisional, and the change over 7 days.", 'cleo-by-regenai' ),
					'output_schema'    => self::ai_search_schema(),
					'execute_callback' => array( __CLASS__, 'execute_ai_search' ),
				)
			),
		);
	}

	public static function can_read(): bool {
		return current_user_can( 'manage_options' );
	}

	// --- execute callbacks: read WordPress, then the pure builders -----------

	public static function execute_site_status() {
		return self::safely(
			function () {
				return self::site_status( self::gather_site_status() );
			}
		);
	}

	public static function execute_crawlers() {
		return self::safely(
			function () {
				$config = cleo_config();
				return self::crawler_summary( $config->insights(), (int) $config->fetched_at() );
			}
		);
	}

	public static function execute_ai_search() {
		return self::safely(
			function () {
				$config = cleo_config();
				return self::ai_search_score( $config->insights(), (int) $config->fetched_at() );
			}
		);
	}

	/**
	 * An error inside an ability is a fixed message, never the exception text.
	 * cleo_safely() writes the detail to the debug log when the site owner has
	 * one on, and returns null, which no ability answers with.
	 */
	private static function safely( callable $read ) {
		$out = cleo_safely( $read );
		return null === $out
			? new WP_Error( 'cleo_ability_failed', __( 'CLEO could not read this right now.', 'cleo-by-regenai' ) )
			: $out;
	}

	/** What site_status() needs, read from WordPress and the plugin's options. */
	public static function gather_site_status(): array {
		$store    = cleo_store();
		$config   = cleo_config();
		$copy     = $store->get( Cleo_Llms::OPTION_COPY, null );
		$copy     = is_array( $copy ) ? $copy : null;
		$owner    = Cleo_Llms::owner( Cleo_Llms::detect_env() );
		$switch   = cleo_llms_switch_on();
		$writer   = Cleo_SEO_Owners::adapter();
		$coverage = $store->get( 'cleo_coverage', null );

		return array(
			'key_saved'     => $config->is_ready(),
			'key_rejected'  => (bool) $store->get( 'cleo_auth_failed', 0 ),
			'fetched_at'    => (int) $config->fetched_at(),
			'coverage'      => is_array( $coverage ) ? $coverage : null,
			'llms_owner'    => $owner,
			'llms_switch'   => $switch,
			'llms_serving'  => Cleo_Llms::should_serve( 'txt', $switch, $copy, $owner ),
			'seo_owner'     => Cleo_SEO_Owners::owner(),
			'seo_detected'  => Cleo_SEO_Owners::detected(),
			'seo_writer_id' => $writer ? $writer->id() : null,
		);
	}

	// --- pure builders --------------------------------------------------------

	public static function site_status( array $f ): array {
		if ( empty( $f['key_saved'] ) ) {
			$connection = 'not_connected';
		} elseif ( ! empty( $f['key_rejected'] ) ) {
			$connection = 'key_rejected';
		} elseif ( empty( $f['fetched_at'] ) ) {
			$connection = 'waiting_for_first_sync';
		} else {
			$connection = 'connected';
		}

		$coverage = isset( $f['coverage']['coverage'] ) && in_array( $f['coverage']['coverage'], array( 'full', 'partial', 'unknown' ), true )
			? $f['coverage']['coverage'] : 'unknown';
		$layer    = isset( $f['coverage']['layer'] ) && is_string( $f['coverage']['layer'] ) && '' !== $f['coverage']['layer']
			? $f['coverage']['layer'] : null;

		if ( 'none' !== $f['llms_owner'] ) {
			$served_by = $f['llms_owner'];
		} elseif ( ! empty( $f['llms_serving'] ) ) {
			$served_by = 'cleo';
		} else {
			$served_by = 'none';
		}

		$detected = array();
		foreach ( (array) $f['seo_detected'] as $d ) {
			$detected[] = array(
				'id'        => (string) $d['id'],
				'version'   => isset( $d['version'] ) ? (string) $d['version'] : null,
				'supported' => (bool) $d['supported'],
			);
		}

		return array(
			'connection'  => $connection,
			'last_synced' => self::iso( $f['fetched_at'] ),
			'cache'       => array(
				'layer'    => $layer,
				'coverage' => $coverage,
			),
			'llms_txt'    => array(
				'served_by'        => $served_by,
				'cleo_switched_on' => (bool) $f['llms_switch'],
			),
			'seo_plugin'  => array(
				'detected'         => $detected,
				'owner'            => (string) $f['seo_owner'],
				'cleo_writes_into' => self::writer( $f['seo_writer_id'] ),
			),
		);
	}

	/**
	 * The core adapter's id is 'none' (no SEO plugin owns the fields), which
	 * means CLEO keeps them itself: say 'cleo' so an agent does not read it
	 * as "nowhere". Null means CLEO cannot write (two SEO plugins, or a
	 * version it does not support).
	 */
	private static function writer( $id ): ?string {
		if ( null === $id ) {
			return null;
		}
		return 'none' === $id ? 'cleo' : (string) $id;
	}

	public static function crawler_summary( ?array $insights, int $fetched_at ): array {
		if ( null === $insights ) {
			return self::unavailable( $fetched_at, __( 'CLEO has not sent crawler visits to this site yet. They arrive with the next daily sync.', 'cleo-by-regenai' ) );
		}
		$windows = array();
		foreach ( array( '7d', '28d' ) as $key ) {
			if ( isset( $insights['crawlers'][ $key ] ) && is_array( $insights['crawlers'][ $key ] ) ) {
				$windows[ $key ] = self::window( $insights['crawlers'][ $key ] );
			}
		}
		if ( ! $windows ) {
			return self::unavailable( $fetched_at, __( 'CLEO has not sent crawler visits to this site yet. They arrive with the next daily sync.', 'cleo-by-regenai' ) );
		}
		return array(
			'available'   => true,
			'through'     => $insights['through'],
			'last_synced' => self::iso( $fetched_at ),
			'windows'     => $windows,
		);
	}

	public static function ai_search_score( ?array $insights, int $fetched_at ): array {
		$score = null === $insights ? null : $insights['ai_search'];
		if ( null === $score || ! isset( $score['day'] ) ) {
			return self::unavailable( $fetched_at, __( 'CLEO has not published an AI Search score for this site.', 'cleo-by-regenai' ) );
		}
		$value = self::number_or_null( $score, 'value' );
		if ( null === $value ) {
			// "unrated": too few AI answers in the 28-day window to score yet.
			return self::unavailable( $fetched_at, __( 'CLEO does not have enough AI answers for this site yet to give an AI Search score.', 'cleo-by-regenai' ) );
		}
		$change = isset( $score['change_7d'] ) && is_array( $score['change_7d'] ) ? $score['change_7d'] : null;
		return array(
			'available'   => true,
			'day'         => (string) $score['day'],
			'value'       => $value,
			'out_of'      => 100,
			'grade'       => isset( $score['grade'] ) && is_string( $score['grade'] ) ? $score['grade'] : null,
			'status'      => isset( $score['status'] ) && is_string( $score['status'] ) ? $score['status'] : null,
			'change_7d'   => null === $change || null === self::number_or_null( $change, 'delta' ) ? null : array(
				'delta'       => self::number_or_null( $change, 'delta' ),
				'significant' => ! empty( $change['significant'] ),
			),
			'last_synced' => self::iso( $fetched_at ),
		);
	}

	private static function window( array $w ): array {
		$top = array();
		foreach ( isset( $w['top'] ) && is_array( $w['top'] ) ? $w['top'] : array() as $c ) {
			if ( ! is_array( $c ) || ! isset( $c['name'] ) ) {
				continue;
			}
			$top[] = array(
				'name'   => (string) $c['name'],
				'vendor' => isset( $c['vendor'] ) && is_string( $c['vendor'] ) ? $c['vendor'] : null,
				'visits' => (int) ( isset( $c['hits'] ) ? $c['hits'] : 0 ),
			);
		}
		return array(
			'days'            => (int) ( isset( $w['days'] ) ? $w['days'] : 0 ),
			'ai_visits'       => (int) ( isset( $w['ai_total'] ) ? $w['ai_total'] : 0 ),
			'answer_engines'  => (int) ( isset( $w['ai_answer'] ) ? $w['ai_answer'] : 0 ),
			'search_indexers' => (int) ( isset( $w['indexing'] ) ? $w['indexing'] : 0 ),
			'model_trainers'  => (int) ( isset( $w['training'] ) ? $w['training'] : 0 ),
			'suspicious'      => (int) ( isset( $w['suspicious'] ) ? $w['suspicious'] : 0 ),
			'top_crawlers'    => $top,
		);
	}

	private static function unavailable( int $fetched_at, string $reason ): array {
		return array(
			'available'   => false,
			'reason'      => $reason,
			'last_synced' => self::iso( $fetched_at ),
		);
	}

	private static function number_or_null( array $a, string $key ) {
		return isset( $a[ $key ] ) && is_numeric( $a[ $key ] ) ? $a[ $key ] + 0 : null;
	}

	private static function iso( $ts ): ?string {
		return $ts ? gmdate( 'c', (int) $ts ) : null;
	}

	// --- output schemas ---------------------------------------------------------
	// Core validates each result against these, so every nullable field says so.

	private static function site_status_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'connection'  => array(
					'type' => 'string',
					'enum' => array( 'connected', 'not_connected', 'key_rejected', 'waiting_for_first_sync' ),
				),
				'last_synced' => array( 'type' => array( 'string', 'null' ) ),
				'cache'       => array(
					'type'       => 'object',
					'properties' => array(
						'layer'    => array(
							'type'        => array( 'string', 'null' ),
							'description' => 'The page cache detected, or null when none is.',
						),
						'coverage' => array(
							'type'        => 'string',
							'enum'        => array( 'full', 'partial', 'unknown' ),
							'description' => 'Whether AI crawler visits served from the page cache are still counted.',
						),
					),
				),
				'llms_txt'    => array(
					'type'       => 'object',
					'properties' => array(
						'served_by'        => array(
							'type'        => 'string',
							'description' => "Who answers /llms.txt: 'cleo', 'none', or what else does (a file, a subfolder install, or an SEO or llms.txt plugin).",
						),
						'cleo_switched_on' => array( 'type' => 'boolean' ),
					),
				),
				'seo_plugin'  => array(
					'type'       => 'object',
					'properties' => array(
						'detected'         => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'        => array( 'type' => 'string' ),
									'version'   => array( 'type' => array( 'string', 'null' ) ),
									'supported' => array( 'type' => 'boolean' ),
								),
							),
						),
						'owner'            => array( 'type' => 'string' ),
						'cleo_writes_into' => array(
							'type'        => array( 'string', 'null' ),
							'description' => "The SEO plugin CLEO writes titles and descriptions into, 'cleo' for CLEO's own fields when no SEO plugin is active, or null when CLEO cannot write (two SEO plugins, or a version it does not support).",
						),
					),
				),
			),
		);
	}

	private static function unavailable_properties(): array {
		return array(
			'available'   => array( 'type' => 'boolean' ),
			'reason'      => array( 'type' => 'string' ),
			'last_synced' => array( 'type' => array( 'string', 'null' ) ),
		);
	}

	private static function crawlers_schema(): array {
		$count  = array( 'type' => 'integer' );
		$window = array(
			'type'       => 'object',
			'properties' => array(
				'days'            => $count,
				'ai_visits'       => $count,
				'answer_engines'  => $count,
				'search_indexers' => $count,
				'model_trainers'  => $count,
				'suspicious'      => $count,
				'top_crawlers'    => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'name'   => array( 'type' => 'string' ),
							'vendor' => array( 'type' => array( 'string', 'null' ) ),
							'visits' => $count,
						),
					),
				),
			),
		);
		return array(
			'type'       => 'object',
			'properties' => array_merge(
				self::unavailable_properties(),
				array(
					'through' => array( 'type' => 'string' ),
					'windows' => array(
						'type'       => 'object',
						'properties' => array(
							'7d'  => $window,
							'28d' => $window,
						),
					),
				)
			),
		);
	}

	private static function ai_search_schema(): array {
		$number = array( 'type' => array( 'number', 'null' ) );
		return array(
			'type'       => 'object',
			'properties' => array_merge(
				self::unavailable_properties(),
				array(
					'day'       => array( 'type' => 'string' ),
					'value'     => $number,
					'out_of'    => array( 'type' => 'integer' ),
					'grade'     => array( 'type' => array( 'string', 'null' ) ),
					'status'    => array( 'type' => array( 'string', 'null' ) ),
					'change_7d' => array(
						'type'       => array( 'object', 'null' ),
						'properties' => array(
							'delta'       => array( 'type' => 'number' ),
							'significant' => array( 'type' => 'boolean' ),
						),
					),
				)
			),
		);
	}
}
