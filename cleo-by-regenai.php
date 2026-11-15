<?php
/**
 * Plugin Name:  CLEO by RegenAI
 * Description:  Installs the Cleo visitor tag and reports AI crawler activity
 *               (ChatGPT, Claude, Perplexity, Gemini) back to your Cleo GEO
 *               dashboard. One key, no code changes.
 * Version:      1.6.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author:       Regenerative AI
 * Author URI:   https://regencleo.ai/
 * License:      GPL-2.0-or-later
 * License URI:  https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:  cleo-by-regenai
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * SAFETY POSTURE — read this before changing anything in here
 * ─────────────────────────────────────────────────────────────────────────────
 * This plugin runs on live commercial websites belonging to paying clients.
 * Nothing it does is worth breaking one of those sites for. Concretely:
 *
 *   1. Every hook callback is wrapped in cleo_safely(). A fatal error in an
 *      analytics plugin is a white screen on someone's homepage.
 *   2. No cleo-originated HTTP call happens during a visitor's request. Capture
 *      writes one row to a local table; all networking happens in cron.
 *      (WordPress's own spawn_cron() loopback is pre-existing behaviour we
 *      neither add nor control — the settings screen recommends real cron,
 *      which removes it.)
 *   3. The local queue is bounded. A cleo outage must never grow the client's
 *      database without limit.
 *   4. The circuit breaker means a cleo outage is invisible to their visitors.
 *   5. cleo can pause crawler reporting remotely, and the kill directive rides
 *      on the flush response so it lands in minutes rather than on the daily
 *      poll. That pause covers crawler reporting only. The visitor tag is
 *      governed by the site admin's switches on the settings screen, which the
 *      server can never turn back on.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHAT IT SENDS
 * ─────────────────────────────────────────────────────────────────────────────
 * Per request: time, method, host, path (query string stripped), status code,
 * client IP, user-agent, referer (query string stripped), duration. No cookies, no post bodies, no
 * usernames, no page content. The IP is used server-side to verify a crawler is
 * really who it claims and is never written to disk there.
 *
 * That is what the plugin reports on its own. The remote helpers are separate
 * and each is off until an administrator turns it on: with the Elementor switch
 * on, CLEO can read a page's stored Elementor layout and text over the REST API
 * and change it; with the term switch on, it can read and change category and tag
 * descriptions; with the SEO switch on, it can read and change a page's SEO
 * title, meta description and canonical link (never its content). The plugin
 * never sends those to CLEO by itself.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

define( 'CLEO_WP_VERSION', '1.6.0' );
// CLEO's Application Password identifier. Core stores it with each password a
// CLEO user approves, which is how the Connection panel finds them.
define( 'CLEO_APP_ID', '9bd4fcea-b9f8-54f3-bf49-7f76be31d2cb' );
// Where the "Connect to CLEO" link points. A plain link; the plugin makes no request.
define( 'CLEO_APP_CONNECT_URL', 'https://app.regencleo.ai/connect/wordpress' );
// Bumped when the plugin's own tables change; cleo_maybe_upgrade_db() acts on it.
define( 'CLEO_DB_VERSION', '1' );
define( 'CLEO_WP_FILE', __FILE__ );
define( 'CLEO_WP_DIR', plugin_dir_path( __FILE__ ) );
define( 'CLEO_CRON_HOOK', 'cleo_flush_queue' );
define( 'CLEO_QUEUE_TABLE_SUFFIX', 'cleo_queue' );
// Script handle for the visitor tag. A named handle is what lets a site owner
// dequeue it without deactivating the plugin.
define( 'CLEO_TAG_HANDLE', 'cleo-tag' );

require_once CLEO_WP_DIR . 'includes/class-cleo-store.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-record.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-queue.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-config.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-cache.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-sender.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-capabilities.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-connection.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-schema.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-values.php';
require_once CLEO_WP_DIR . 'includes/seo/interface-cleo-seo-adapter.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-targets.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-core.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-yoast.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-rank-math.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-aioseo.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-seopress.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-tsf.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-owners.php';
require_once CLEO_WP_DIR . 'includes/interface-cleo-change-adapter.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-change-log.php';
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-change.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-seo-service.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-seo-rest.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-seo-render.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-site-settings.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-site-setting-change.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-site-settings-render.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-site-settings-routes.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-url-resolver.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-cache-purge.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-term-description.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-elementor-documents.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-elementor-validator.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-helper-routes.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-changes-screen.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-rest.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-llms.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-settings.php';

/**
 * Run a callback, swallowing anything it throws.
 *
 * The single most important function in this plugin. See the safety posture
 * above: an uncaught error here is a broken website, and no analytics feature
 * justifies that.
 */
function cleo_safely( callable $fn ) {
	try {
		return $fn();
	} catch ( \Throwable $e ) {
		// Debug-only, and guarded twice: WP_DEBUG_LOG as well as WP_DEBUG, so
		// nothing is written on a production site where WP_DEBUG was left on
		// without a log destination configured.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostics for site owners who have explicitly enabled debug logging; never reached otherwise.
			error_log( '[cleo] ' . $e->getMessage() );
		}
		return null;
	}
}

function cleo_store() {
	static $store = null;
	if ( null === $store ) {
		$store = new Cleo_Store();
	}
	return $store;
}

/**
 * Install or upgrade the plugin's own tables when the stored DB version is
 * behind. A no-op until the change log exists, and cheap otherwise: one option
 * read on an option WordPress has already loaded.
 */
function cleo_maybe_upgrade_db() {
	if ( ! class_exists( 'Cleo_Change_Log' ) ) {
		return;
	}
	if ( get_option( 'cleo_db_version' ) !== CLEO_DB_VERSION ) {
		Cleo_Change_Log::maybe_install();
	}
}

add_action(
	'plugins_loaded',
	function () {
		cleo_safely( 'cleo_maybe_upgrade_db' );
	}
);

function cleo_http() {
	return function ( $url, $args ) {
		return 'GET' === ( isset( $args['method'] ) ? $args['method'] : 'POST' )
			? wp_remote_get( $url, $args )
			: wp_remote_post( $url, $args );
	};
}

function cleo_config() {
	static $config = null;
	if ( null === $config ) {
		$config = new Cleo_Config( cleo_store(), cleo_http() );
		$config->set_state_header_provider( 'cleo_llms_state_header' );
	}
	return $config;
}

/**
 * Whether the site admin turned on "Serve llms.txt and llms-full.txt from
 * CLEO". Only the wp-admin form writes this switch (Spec 1, SC5).
 */
function cleo_llms_switch_on() {
	$switches = Cleo_Capabilities::read_switches( cleo_store() );
	return ! empty( $switches[ Cleo_Llms::FEATURE ] );
}

/** The X-Cleo-Llms-State value sent with each check-in. */
function cleo_llms_state_header() {
	$copy = cleo_store()->get( Cleo_Llms::OPTION_COPY, null );
	return Cleo_Llms::state_header(
		cleo_llms_switch_on(),
		is_array( $copy ) ? $copy : null,
		Cleo_Llms::owner( Cleo_Llms::detect_env() ),
		CLEO_WP_VERSION
	);
}

/** Collect CLEO's llms.txt now. Scheduled task and settings save only. */
function cleo_llms_sync() {
	$config     = cleo_config();
	$descriptor = $config->llms_descriptor();
	if ( false === $descriptor && cleo_llms_switch_on() ) {
		// CLEO did not say (field missing or malformed): keep serving what we have.
		return 'unchanged';
	}
	return Cleo_Llms::sync(
		cleo_store(),
		cleo_http(),
		$config->api_base(),
		$config->secret_key(),
		false === $descriptor ? null : $descriptor,
		cleo_llms_switch_on(),
		time()
	);
}

/** The rewrite state our llms.txt rules should be in right now. */
function cleo_llms_wanted_state() {
	$copy = cleo_store()->get( Cleo_Llms::OPTION_COPY, null );
	$copy = is_array( $copy ) ? $copy : null;
	return Cleo_Llms::rules_state( cleo_llms_switch_on(), $copy, cleo_llms_owner_if_relevant( $copy ), CLEO_WP_VERSION );
}

/**
 * Called from the scheduled task and a settings save. If the wanted state
 * changed, forget the stored one so the next ordinary request recomputes and
 * flushes. It never flushes here: under WP-CLI or cron some plugins do not
 * register their rewrite rules, and a flush there would drop theirs.
 */
function cleo_llms_mark_rules() {
	if ( get_option( Cleo_Llms::OPTION_RULES ) !== cleo_llms_wanted_state() ) {
		delete_option( Cleo_Llms::OPTION_RULES );
	}
}

/**
 * Recompute whether our llms.txt rewrite rules should exist, register or
 * remove them on this request, and flush once if that changed. Runs on init
 * only when the stored state is missing or from another version: after
 * activation, an upgrade, or cleo_llms_mark_rules(). Never flushes under cron
 * or WP-CLI.
 */
function cleo_llms_refresh_rules() {
	global $wp_rewrite;
	$state = cleo_llms_wanted_state();
	foreach ( Cleo_Llms::rewrite_rules() as $regex => $query ) {
		if ( Cleo_Llms::state_on( $state ) ) {
			add_rewrite_rule( $regex, $query, 'top' );
		} elseif ( isset( $wp_rewrite->extra_rules_top[ $regex ] ) && $wp_rewrite->extra_rules_top[ $regex ] === $query ) {
			unset( $wp_rewrite->extra_rules_top[ $regex ] );
		}
	}
	// Under cron or WP-CLI some plugins do not register their rules, so a flush
	// there would drop theirs: keep this request's rules in memory and leave
	// the state stale for the next ordinary request to flush.
	if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	if ( get_option( Cleo_Llms::OPTION_RULES ) !== $state ) {
		update_option( Cleo_Llms::OPTION_RULES, $state, true );
		flush_rewrite_rules( false );
	}
}

function cleo_queue() {
	static $queue = null;
	if ( null === $queue ) {
		global $wpdb;
		$max   = (int) apply_filters( 'cleo_queue_max_rows', Cleo_Queue::DEFAULT_MAX );
		$queue = new Cleo_Queue( $wpdb, $wpdb->prefix . CLEO_QUEUE_TABLE_SUFFIX, $max );
	}
	return $queue;
}

// ---------------------------------------------------------------------------
// Activation / deactivation
// ---------------------------------------------------------------------------

register_activation_hook(
	__FILE__,
	function () {
		cleo_safely(
			function () {
				global $wpdb;
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				dbDelta(
					Cleo_Queue::create_table_sql(
						$wpdb->prefix . CLEO_QUEUE_TABLE_SUFFIX,
						$wpdb->get_charset_collate()
					)
				);

				cleo_maybe_upgrade_db();

				if ( ! wp_next_scheduled( CLEO_CRON_HOOK ) ) {
					wp_schedule_event( time() + 60, 'cleo_minute', CLEO_CRON_HOOK );
				}

				// The next init decides the llms.txt rules and flushes once.
				delete_option( Cleo_Llms::OPTION_RULES );
			}
		);
	}
);

register_deactivation_hook(
	__FILE__,
	function ( $network_wide = false ) {
		cleo_safely(
			function () use ( $network_wide ) {
				$timestamp = wp_next_scheduled( CLEO_CRON_HOOK );
				if ( $timestamp ) {
					wp_unschedule_event( $timestamp, CLEO_CRON_HOOK );
				}

				// Take our llms.txt rules out, so /llms.txt behaves as it did
				// before the plugin. They were added on this request's init.
				global $wp_rewrite;
				foreach ( array_keys( Cleo_Llms::rewrite_rules() ) as $regex ) {
					unset( $wp_rewrite->extra_rules_top[ $regex ] );
				}
				delete_option( Cleo_Llms::OPTION_RULES );
				flush_rewrite_rules( false );

				// Network deactivation: every other blog may still hold our rules,
				// which would answer /llms.txt with the front page once the plugin's
				// query var is gone. Delete each blog's stored rules so WordPress
				// rebuilds them without ours on its next request.
				if ( $network_wide && is_multisite() ) {
					$current = get_current_blog_id();
					$offset  = 0;
					do {
						$ids = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
						foreach ( $ids as $blog_id ) {
							if ( (int) $blog_id === (int) $current ) {
								continue;
							}
							switch_to_blog( $blog_id );
							delete_option( Cleo_Llms::OPTION_RULES );
							delete_option( 'rewrite_rules' );
							restore_current_blog();
						}
						$offset += 100;
					} while ( count( $ids ) === 100 );
				}
			}
		);
	}
);

add_filter(
	'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval
	function ( $schedules ) {
		$schedules['cleo_minute'] = array(
			'interval' => 60,
			'display'  => __( 'Every minute (Cleo)', 'cleo-by-regenai' ),
		);
		return $schedules;
	}
);

/**
 * Re-schedule the flush event if it has gone missing.
 *
 * The activation hook schedules it once, and that is not enough. A scheduled
 * event can disappear for reasons entirely outside this plugin: a WP-CLI run
 * that fails to reschedule, another plugin clearing the cron array, a site
 * migration that restores an older options table, a host's cron cleanup.
 *
 * The failure mode when that happens is the worst kind — completely silent.
 * Capture keeps working, so rows pile up in the queue and the settings screen
 * still says "Active", but nothing is ever sent again. Checking on every load is
 * one cheap array lookup against an option WordPress has already loaded, which
 * is a trivial price for a failure that would otherwise be invisible until a
 * client asked why their dashboard had been empty for a month.
 *
 * Found by running the plugin against a real WordPress install; the unit tests
 * could not have caught it, because the scheduler is WordPress itself.
 */
add_action(
	'init',
	function () {
		cleo_safely(
			function () {
				if ( ! wp_next_scheduled( CLEO_CRON_HOOK ) ) {
					wp_schedule_event( time() + 60, 'cleo_minute', CLEO_CRON_HOOK );
				}
			}
		);
	},
	20
);

// ---------------------------------------------------------------------------
// Capture
// ---------------------------------------------------------------------------

/**
 * Marks the start of the request, so duration can be reported.
 *
 * Read from WordPress's own timestamp where available rather than measuring
 * from plugin load, which would under-report by however long the bootstrap took.
 */
function cleo_request_started() {
	static $started = null;
	if ( null === $started ) {
		$started = isset( $_SERVER['REQUEST_TIME_FLOAT'] )
			? (float) $_SERVER['REQUEST_TIME_FLOAT']
			: microtime( true );
	}
	return $started;
}
cleo_request_started();

/**
 * Should this particular request be recorded?
 *
 * Sampling is applied here rather than at the server so a high-volume site can
 * be throttled without us storing what we then discard. Browser traffic is
 * sampled preferentially when a rate is set, because crawler traffic is the
 * point of the feature — but browser traffic is never dropped entirely, since
 * stealth crawlers hide inside it.
 */
function cleo_should_record( $user_agent, $sample_rate ) {
	if ( $sample_rate >= 1.0 ) {
		return true;
	}
	if ( $sample_rate <= 0.0 ) {
		return false;
	}
	if ( ! Cleo_Record::looks_like_browser( $user_agent ) ) {
		// Never sample away something that might be a crawler.
		return true;
	}
	return ( wp_rand( 1, 1000 ) / 1000 ) <= $sample_rate;
}

/**
 * The request fields the crawler record needs, read one by one from $_SERVER.
 *
 * Each value is unslashed first: WordPress backslash-escapes $_SERVER during
 * bootstrap, so a path or user-agent containing a quote would otherwise carry a
 * spurious backslash, splitting one URL into two rows in the top-paths report.
 * URLs go through esc_url_raw() because sanitize_text_field() would strip their
 * percent-encoded characters. Cleo_Record then validates the IP addresses and
 * the method and caps every length.
 */
function cleo_request_fields() {
	$text_fields = array(
		'REQUEST_METHOD',
		'HTTP_HOST',
		'HTTP_USER_AGENT',
		'REMOTE_ADDR',
		'HTTP_X_FORWARDED_FOR',
		'HTTP_CF_CONNECTING_IP',
		'HTTP_X_REAL_IP',
	);
	$fields = array();
	foreach ( $text_fields as $key ) {
		if ( isset( $_SERVER[ $key ] ) ) {
			$fields[ $key ] = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
		}
	}
	foreach ( array( 'REQUEST_URI', 'HTTP_REFERER' ) as $key ) {
		if ( isset( $_SERVER[ $key ] ) ) {
			$fields[ $key ] = esc_url_raw( wp_unslash( $_SERVER[ $key ] ) );
		}
	}
	return $fields;
}

add_action(
	'shutdown',
	function () {
		cleo_safely(
			function () {
				// Later than 'init' on purpose: by shutdown the final status
				// code and elapsed time are known, and neither is available to
				// an earlier hook.
				if ( ( defined( 'DOING_CRON' ) && DOING_CRON )
					|| ( defined( 'DOING_AJAX' ) && DOING_AJAX )
					|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
					|| is_admin() ) {
					return;
				}

				$config = cleo_config();
				if ( ! $config->is_ready() || ! $config->tracking_enabled() ) {
					return;
				}

				$server = cleo_request_fields();
				$uri    = isset( $server['REQUEST_URI'] ) ? $server['REQUEST_URI'] : '';
				if ( Cleo_Record::should_skip( $uri, $config->exclude_paths() ) ) {
					return;
				}

				$user_agent = isset( $server['HTTP_USER_AGENT'] ) ? $server['HTTP_USER_AGENT'] : '';
				if ( ! cleo_should_record( $user_agent, $config->sample_rate() ) ) {
					return;
				}

				$status = function_exists( 'http_response_code' ) ? (int) http_response_code() : 200;
				$record = Cleo_Record::from_server(
					$server,
					$status ? $status : 200,
					microtime( true ) - cleo_request_started()
				);

				cleo_queue()->push( $record );
			}
		);
	},
	PHP_INT_MAX
);

// ---------------------------------------------------------------------------
// The LEADS tag
// ---------------------------------------------------------------------------

/*
 * Enqueued rather than printed into wp_head.
 *
 * Two reasons, and the second is the one that matters. It is what WordPress
 * requires, so it clears the EnqueuedResources standard; and it puts the tag in
 * the dependency system, so a site owner or another plugin can dequeue it by
 * handle. A tag echoed straight into the head cannot be turned off by anyone
 * except by deactivating this plugin.
 *
 * Only the URL comes from the server, and it is escaped and checked. The server
 * still decides WHERE the script lives among CLEO's domains and the site's own
 * subdomains, which is what keeps the custom-domain switch automatic, but it
 * cannot decide what HTML runs on a client's page, point the tag at anyone
 * else's server, or override the admin's switches. See Cleo_Config::tag_src().
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		cleo_safely(
			function () {
				// is_ready() as well as the src check: the cached config is
				// cleared when the key is removed, and this is the second lock
				// on the same door. A site with no key must put nothing on a
				// visitor's page, no matter what is in the options table.
				$config = cleo_config();
				if ( ! $config->is_ready() ) {
					return;
				}
				$src = $config->tag_src();
				if ( '' === $src ) {
					return;
				}
				// Versioned by the plugin release so a browser cannot serve a
				// stale tag across an upgrade that changed the endpoint.
				wp_enqueue_script( CLEO_TAG_HANDLE, $src, array(), CLEO_WP_VERSION, false );
			}
		);
	},
	5
);

/*
 * async, added by filter rather than by wp_enqueue_script's `strategy` argument.
 *
 * `strategy` landed in WordPress 6.3 and this plugin supports 6.0, so using it
 * would silently drop the attribute on the three releases in between — the tag
 * would still work, but it would block rendering on exactly the older sites
 * least able to afford it.
 */
add_filter(
	'script_loader_tag',
	function ( $tag, $handle ) {
		if ( CLEO_TAG_HANDLE !== $handle || false !== strpos( $tag, ' async' ) ) {
			return $tag;
		}
		return str_replace( ' src=', ' async src=', $tag );
	},
	10,
	2
);

// ---------------------------------------------------------------------------
// Cache exclusion
// ---------------------------------------------------------------------------

add_action(
	'init',
	function () {
		cleo_safely(
			function () {
				$config = cleo_config();
				if ( ! $config->is_ready() || ! $config->cache_exclusion_enabled() ) {
					return;
				}

				$layer = Cleo_Cache::detect(
					array(
						'WP_ROCKET_VERSION' => defined( 'WP_ROCKET_VERSION' ),
						'LSCWP_V'           => defined( 'LSCWP_V' ),
						'W3TC'              => defined( 'W3TC' ),
						'WPCACHEHOME'       => defined( 'WPCACHEHOME' ),
						'WPE_APIKEY'        => defined( 'WPE_APIKEY' ),
						'KINSTAMU_VERSION'  => defined( 'KINSTAMU_VERSION' ),
					)
				);

				$applied = Cleo_Cache::apply( $layer );

				cleo_store()->set(
					'cleo_coverage',
					array(
						'layer'    => $layer,
						'applied'  => $applied,
						'coverage' => Cleo_Cache::coverage( $layer, $applied ),
					)
				);
			}
		);
	},
	1
);

// ---------------------------------------------------------------------------
// llms.txt: answered from the stored copy, never from the network
// ---------------------------------------------------------------------------

/**
 * The llms.txt owner, computed only when our rules could matter. Most sites
 * never turn the switch on, and they pay nothing here.
 */
function cleo_llms_owner_if_relevant( $copy ) {
	if ( ! cleo_llms_switch_on() || ! isset( $copy['txt']['body'] ) ) {
		return 'none';
	}
	return Cleo_Llms::owner( Cleo_Llms::detect_env() );
}

/*
 * Registered last on init, so every other plugin has added its own rules
 * first and a rule claiming llms.txt is seen. Rules are flushed only when the
 * wanted state or the plugin version changes, never on every load and never
 * inside upgrader_process_complete (which runs the previous version's code).
 * A visitor's request for /llms.txt still re-checks the owner before serving.
 */
add_action(
	'init',
	function () {
		cleo_safely(
			function () {
				// One autoloaded option on an ordinary page view. The real
				// decision (copy, switch, other owners) is made here only when
				// the scheduled task or a settings save marked it stale, or
				// after activation or an upgrade.
				$state = get_option( Cleo_Llms::OPTION_RULES );
				if ( ! Cleo_Llms::state_is_current( $state, CLEO_WP_VERSION ) ) {
					cleo_llms_refresh_rules();
					return;
				}
				if ( Cleo_Llms::state_on( $state ) ) {
					foreach ( Cleo_Llms::rewrite_rules() as $regex => $query ) {
						add_rewrite_rule( $regex, $query, 'top' );
					}
				}
			}
		);
	},
	PHP_INT_MAX
);

add_filter(
	'query_vars',
	function ( $vars ) {
		$vars[] = 'cleo_llms';
		return $vars;
	}
);

/*
 * Priority 0: before core's canonical redirect, which would otherwise add a
 * trailing slash to /llms.txt. The owner is checked again here, so a file or
 * plugin that appeared since the rules were flushed wins on this request.
 */
add_action(
	'template_redirect',
	function () {
		$kind = get_query_var( 'cleo_llms' );
		if ( 'txt' !== $kind && 'full' !== $kind ) {
			return;
		}
		$response = null;
		cleo_safely(
			function () use ( $kind, &$response ) {
				$copy = cleo_store()->get( Cleo_Llms::OPTION_COPY, null );
				$copy = is_array( $copy ) ? $copy : null;
				if ( Cleo_Llms::should_serve( $kind, cleo_llms_switch_on(), $copy, cleo_llms_owner_if_relevant( $copy ) ) ) {
					$response = Cleo_Llms::response( $kind, $copy );
				}
			}
		);
		if ( null === $response ) {
			// Our rule matched but there is nothing of ours to serve (llms-full.txt not
			// published, or another owner appeared since the rules were flushed). Without
			// this WordPress would answer the front page or a canonical redirect; the
			// address should simply not exist, as it did before the plugin.
			global $wp_query;
			remove_action( 'template_redirect', 'redirect_canonical' );
			if ( $wp_query instanceof WP_Query ) {
				$wp_query->set_404();
			}
			status_header( 404 );
			nocache_headers();
			return;
		}
		status_header( 200 );
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text, sent as text/plain with nosniff.
		exit;
	},
	0
);

// ---------------------------------------------------------------------------
// Cron: poll config, ship the queue
// ---------------------------------------------------------------------------

add_action(
	CLEO_CRON_HOOK,
	function () {
		cleo_safely(
			function () {
				$config = cleo_config();

				if ( $config->is_stale() ) {
					$config->refresh();
				}

				// Cheap when nothing changed: a hash comparison, no request.
				if ( $config->is_ready() ) {
					cleo_llms_sync();
				}
				cleo_llms_mark_rules();

				$sender = new Cleo_Sender( cleo_queue(), $config, cleo_http(), cleo_store() );

				// Up to five batches per run. Bounded so one cron tick cannot
				// run for minutes on a site working through a backlog, but
				// enough to drain 5,000 rows a minute once service returns.
				for ( $i = 0; $i < 5; $i++ ) {
					$result = $sender->flush();
					// Stop on anything that is not a clean hand-off. Retrying a
					// 429 immediately is the opposite of backing off, and five
					// consecutive network timeouts would hold the cron request
					// open for over a minute — which on a spawn_cron site is a
					// loopback request kept open for that whole time.
					if ( in_array(
						$result,
						array(
							'empty',
							'circuit_open',
							'unauthorized',
							'not_configured',
							'rate_limited',
							'network_error',
							'server_error',
							'exception',
						),
						true
					) ) {
						break;
					}
				}
			}
		);
	}
);

// ---------------------------------------------------------------------------
// Forms: [cleo_form] shortcode and the cleo/form block
// ---------------------------------------------------------------------------

/*
 * Both print a placeholder div; the Leads tag above finds it and renders the
 * form. The id is checked strictly, so nothing but a UUID can reach the page.
 */
function cleo_form_markup( $id ) {
	$id = is_string( $id ) ? strtolower( trim( $id ) ) : '';
	if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id ) ) {
		return '';
	}
	return '<div data-cleo-form="' . esc_attr( $id ) . '"></div>';
}

add_shortcode(
	'cleo_form',
	function ( $atts ) {
		$atts = shortcode_atts( array( 'id' => '' ), $atts, 'cleo_form' );
		return cleo_form_markup( $atts['id'] );
	}
);

add_action(
	'init',
	function () {
		cleo_safely(
			function () {
				if ( ! function_exists( 'register_block_type' ) ) {
					return;
				}
				wp_register_script(
					'cleo-form-block',
					plugins_url( 'assets/cleo-form-block.js', CLEO_WP_FILE ),
					array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor' ),
					CLEO_WP_VERSION,
					true
				);
				register_block_type(
					'cleo/form',
					array(
						'api_version'     => 2,
						'title'           => 'CLEO form',
						'category'        => 'widgets',
						'attributes'      => array(
							'formId' => array(
								'type'    => 'string',
								'default' => '',
							),
						),
						'editor_script'   => 'cleo-form-block',
						'render_callback' => function ( $attributes ) {
							return cleo_form_markup( isset( $attributes['formId'] ) ? $attributes['formId'] : '' );
						},
					)
				);
			}
		);
	}
);

// ---------------------------------------------------------------------------
// REST: every route lives under cleo-wp/v1 and is registered in Cleo_REST
// ---------------------------------------------------------------------------

add_action(
	'rest_api_init',
	function () {
		cleo_safely(
			function () {
				Cleo_REST::register();
			}
		);
	}
);

// ---------------------------------------------------------------------------
// Front end: with no SEO plugin active, print CLEO's stored SEO fields
// ---------------------------------------------------------------------------

if ( ! is_admin() ) {
	cleo_safely(
		function () {
			Cleo_SEO_Render::register();
		}
	);
}

// ---------------------------------------------------------------------------
// Front end: apply the site-wide settings an administrator allowed
// ---------------------------------------------------------------------------

if ( ! is_admin() ) {
	cleo_safely(
		function () {
			Cleo_Site_Settings_Render::register();
		}
	);
}

// ---------------------------------------------------------------------------
// Admin
// ---------------------------------------------------------------------------

add_action(
	'admin_menu',
	function () {
		cleo_safely(
			function () {
				Cleo_Settings::register();
			}
		);
	}
);

// The SEO fields export: a JSON download for administrators (Settings → Cleo).
add_action(
	'admin_post_' . Cleo_Settings::EXPORT_ACTION,
	function () {
		cleo_safely(
			function () {
				Cleo_Settings::handle_seo_export();
			}
		);
	}
);

add_action(
	'admin_notices',
	function () {
		cleo_safely(
			function () {
				Cleo_Settings::maybe_render_auth_notice( cleo_store() );
			}
		);
	}
);
