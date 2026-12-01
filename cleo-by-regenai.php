<?php
/**
 * Plugin Name:  CLEO by RegenAI
 * Description:  Installs the Cleo visitor tag and reports AI crawler activity
 *               (ChatGPT, Claude, Perplexity, Gemini) back to your Cleo GEO
 *               dashboard. One key, no code changes.
 * Version:      1.8.0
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

define( 'CLEO_WP_VERSION', '1.8.0' );
// CLEO's Application Password identifier. Core stores it with each password a
// CLEO user approves, which is how the Connection panel finds them.
define( 'CLEO_APP_ID', '9bd4fcea-b9f8-54f3-bf49-7f76be31d2cb' );
// Where the "Connect to CLEO" link points. A plain link; the plugin makes no request.
define( 'CLEO_APP_CONNECT_URL', 'https://app.regencleo.ai/connect/wordpress' );
// Bumped when the plugin's own tables change; Cleo_Lifecycle::maybe_upgrade_db()
// acts on it on each blog. 2: the queue table moved there from activation.
define( 'CLEO_DB_VERSION', '2' );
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
require_once CLEO_WP_DIR . 'includes/class-cleo-vendor-gate.php';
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
require_once CLEO_WP_DIR . 'includes/seo/class-cleo-seo-neighbours.php';
require_once CLEO_WP_DIR . 'includes/interface-cleo-change-adapter.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-change-log.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-lifecycle.php';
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
require_once CLEO_WP_DIR . 'includes/class-cleo-html-to-markdown.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-markdown.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-settings.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-site-health.php';
require_once CLEO_WP_DIR . 'includes/class-cleo-abilities.php';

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

// Creates this blog's tables on its first request after activation or an
// upgrade, which is what gives every blog of a network its own queue.
add_action(
	'plugins_loaded',
	function () {
		cleo_safely( array( 'Cleo_Lifecycle', 'maybe_upgrade_db' ) );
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
		$queue = new Cleo_Queue( $wpdb, $wpdb->prefix . CLEO_QUEUE_TABLE_SUFFIX, $max, cleo_store() );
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
				// This blog only, even on network activation: every other blog
				// creates its tables on its own first request (plugins_loaded
				// above) and schedules the task once it has a key (init below).
				Cleo_Lifecycle::install_tables();
				Cleo_Lifecycle::sync_schedule( cleo_config()->is_ready() );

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

				// Take our llms.txt rules out, so /llms.txt behaves as it did
				// before the plugin. They were added on this request's init.
				global $wp_rewrite;
				foreach ( array_keys( Cleo_Llms::rewrite_rules() ) as $regex ) {
					unset( $wp_rewrite->extra_rules_top[ $regex ] );
				}
				delete_option( Cleo_Llms::OPTION_RULES );
				flush_rewrite_rules( false );

				// Take our names out of WP Rocket's config file and .htaccess,
				// so nothing of ours outlives the plugin.
				Cleo_Cache::release_rocket( cleo_store() );

				// Clear the every-minute task here and, on network
				// deactivation, on every other blog. Those blogs may also still
				// hold our rules, which would answer /llms.txt with the front
				// page once the plugin's query var is gone, so delete their
				// stored rules and WordPress rebuilds them without ours, and
				// take our names out of WP Rocket's files for each of them.
				Cleo_Lifecycle::deactivate(
					$network_wide,
					function () {
						delete_option( Cleo_Llms::OPTION_RULES );
						delete_option( 'rewrite_rules' );
						Cleo_Cache::release_rocket( cleo_store() );
					}
				);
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
 * Schedule the flush event while this blog has a key, and remove it while it
 * has none.
 *
 * The activation hook is not enough on its own. A scheduled event can disappear
 * for reasons entirely outside this plugin: a WP-CLI run that fails to
 * reschedule, another plugin clearing the cron array, a site migration that
 * restores an older options table, a host's cron cleanup. When that happens
 * capture keeps working, rows pile up and the settings screen still says
 * "Active", but nothing is ever sent again. Checking on every load is one cheap
 * array lookup against an option WordPress has already loaded.
 *
 * The same check removes the task from a site with no key (never connected, or
 * the admin cleared it), and is what schedules it on each blog of a network.
 */
add_action(
	'init',
	function () {
		cleo_safely(
			function () {
				Cleo_Lifecycle::sync_schedule( cleo_config()->is_ready() );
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
				// REST_REQUEST catches every REST address, whatever the
				// permalink setting; should_skip() below covers the same by path.
				// A WP-CLI command is not a visit either, though WP-CLI sets
				// REQUEST_URI to "/".
				if ( ( defined( 'DOING_CRON' ) && DOING_CRON )
					|| ( defined( 'DOING_AJAX' ) && DOING_AJAX )
					|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
					|| ( defined( 'WP_CLI' ) && WP_CLI )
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
// Cloudflare purge after CLEO's edits
// ---------------------------------------------------------------------------

/*
 * Cloudflare's loader reads these two filters once, while its own file loads,
 * and hooks each action name in them to its purge (a post's URLs, or the
 * zone), so the names are added here, at file load, not on a hook. That
 * reaches Cloudflare when CLEO loads first, as it does in WordPress's sorted
 * active_plugins; when Cloudflare loaded first, Cleo_Cache_Purge calls its
 * Hooks object directly. Cleo_Cache_Purge fires them after a write: an SEO
 * field change only touches post meta, which Cloudflare never purges on.
 */
add_filter(
	'cloudflare_purge_url_actions',
	function ( $actions ) {
		return Cleo_Cache_Purge::cloudflare_actions( $actions, Cleo_Cache_Purge::CLOUDFLARE_POSTS_ACTION );
	}
);
add_filter(
	'cloudflare_purge_everything_actions',
	function ( $actions ) {
		return Cleo_Cache_Purge::cloudflare_actions( $actions, Cleo_Cache_Purge::CLOUDFLARE_ALL_ACTION );
	}
);

// ---------------------------------------------------------------------------
// Cache exclusion and coverage
// ---------------------------------------------------------------------------

/** The page cache in front of this site, if any (Cleo_Cache::detect). */
function cleo_cache_layer() {
	return Cleo_Cache::detect(
		array(
			'WP_ROCKET_VERSION' => defined( 'WP_ROCKET_VERSION' ),
			'LSCWP_V'           => defined( 'LSCWP_V' ),
			'W3TC'              => defined( 'W3TC' ),
			'WPCACHEHOME'       => defined( 'WPCACHEHOME' ),
			'WPE_APIKEY'        => defined( 'WPE_APIKEY' ),
			'KINSTAMU_VERSION'  => defined( 'KINSTAMU_VERSION' ),
		)
	);
}

/**
 * Register the crawler list from the current config, and bring WP Rocket's
 * files in line with it. Called in wp-admin and after each check-in, so a
 * changed list or switch reaches WP Rocket without a visitor paying for it.
 */
function cleo_cache_sync() {
	$config  = cleo_config();
	$ready   = $config->is_ready();
	$agents  = $config->cache_bypass_agents();
	$exclude = $ready && $config->cache_exclusion_enabled();
	Cleo_Cache::register( $agents, $exclude );
	$want = ( $exclude && 'wp-rocket' === cleo_cache_layer() ) ? $agents : array();
	Cleo_Cache::sync_rocket( cleo_store(), $want );
}

add_action(
	'init',
	function () {
		cleo_safely(
			function () {
				$config = cleo_config();
				if ( ! $config->is_ready() ) {
					return;
				}
				// Early, so a WP Rocket rebuild anywhere on this request keeps
				// our names.
				Cleo_Cache::register( $config->cache_bypass_agents(), $config->cache_exclusion_enabled() );
			}
		);
	},
	1
);

/*
 * Coverage, after every plugin has loaded, because LiteSpeed Cache and
 * W3 Total Cache answer for their settings only once they have. Written only
 * when it changes (update_option compares), and sent to CLEO on the next
 * check-in. Not from scheduled tasks or WP-CLI: they reach the origin
 * directly, not through a CDN such as QUIC.cloud the way visitors do.
 */
add_action(
	'wp_loaded',
	function () {
		cleo_safely(
			function () {
				$config = cleo_config();
				if ( ! $config->is_ready() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
					return;
				}
				$layer   = cleo_cache_layer();
				$agents  = $config->cache_bypass_agents();
				$exclude = $config->cache_exclusion_enabled();
				$rocket  = Cleo_Cache::rocket_state( cleo_store() );
				$state   = Cleo_Cache::layer_state( $layer, $agents, $exclude, $rocket['held'] );
				// Autoloaded, like cleo_cache_rocket, so a page view reads
				// both from memory and update_option writes only on change.
				cleo_store()->set(
					'cleo_coverage',
					array(
						'layer'      => $layer,
						'page_cache' => $state['page_cache'],
						'coverage'   => Cleo_Cache::coverage( $layer, $state, $agents ),
					),
					true
				);
			}
		);
	}
);

// admin_init also runs for anonymous admin-ajax.php requests, which must not
// rewrite WP Rocket's files.
add_action(
	'admin_init',
	function () {
		if ( current_user_can( 'manage_options' ) ) {
			cleo_safely( 'cleo_cache_sync' );
		}
	}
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
// Markdown copies of posts and pages for AI agents (1.7.0)
// ---------------------------------------------------------------------------

/**
 * Whether the site admin turned on "Serve a Markdown copy of each published
 * post and page". Only the wp-admin form writes this switch.
 */
function cleo_markdown_switch_on() {
	$switches = Cleo_Capabilities::read_switches( cleo_store() );
	return ! empty( $switches[ Cleo_Markdown::FEATURE ] );
}

/** Why copies are not served right now, or 'none' (Cleo_Markdown::state()). */
function cleo_markdown_state() {
	return Cleo_Markdown::state( Cleo_Markdown::detect_env() );
}

/**
 * The facts Cleo_Markdown::eligible() reads, for one post.
 *
 * @param WP_Post $post The post.
 */
function cleo_markdown_post_facts( WP_Post $post ) {
	return array(
		'status'        => $post->post_status,
		'type'          => $post->post_type,
		'has_password'  => '' !== (string) $post->post_password,
		'viewable'      => is_post_publicly_viewable( $post ),
		'is_posts_page' => (int) get_option( 'page_for_posts' ) === (int) $post->ID,
	);
}

/**
 * The post a request for a copy names, set on parse_request, read on template_include.
 *
 * @param int|null $set The post id to remember, or null to read it.
 */
function cleo_markdown_request_post( $set = null ) {
	static $post_id = 0;
	if ( null !== $set ) {
		$post_id = (int) $set;
	}
	return $post_id;
}

/*
 * A request for /about.md: find the page it names and point the main query at
 * that page, so WordPress, the theme and every plugin see an ordinary view of
 * it. Left alone when another plugin's rewrite rule claimed the address or the
 * path names no page, so the request stays the 404 it was before.
 */
add_action(
	'parse_request',
	function ( $wp ) {
		if ( ! $wp instanceof WP || ! is_string( $wp->request ) ) {
			return;
		}
		$plain = Cleo_Markdown::requested_path( $wp->request );
		// WP::$request drops a trailing slash, so /about.md/ is told apart on the raw path.
		$raw = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		if ( null === $plain || '.md' !== substr( $raw, -3 ) ) {
			return;
		}
		cleo_safely(
			function () use ( $wp, $plain ) {
				if ( ! Cleo_Markdown::core_matched( (string) $wp->matched_query )
					|| Cleo_Markdown::claimed( (array) $wp->query_vars )
					|| ! cleo_markdown_switch_on() || 'none' !== cleo_markdown_state() ) {
					return;
				}
				if ( '' === $plain ) {
					$post_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
				} else {
					$post_id = (int) url_to_postid( home_url( user_trailingslashit( $plain ) ) );
				}
				$post = $post_id ? get_post( $post_id ) : null;
				if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, Cleo_Markdown::POST_TYPES, true )
					|| ! Cleo_Markdown::has_address( (string) get_permalink( $post ), home_url( '/' ) )
					|| ! Cleo_Markdown::is_copy_address( $wp->request, (string) get_permalink( $post ), home_url( '/' ) ) ) {
					return;
				}
				$wp->query_vars = 'page' === $post->post_type
					? array( 'page_id' => $post->ID )
					: array( 'p' => $post->ID );
				cleo_markdown_request_post( $post->ID );
				// Core would otherwise redirect /about.md to /about/.
				remove_action( 'template_redirect', 'redirect_canonical' );
			}
		);
	},
	PHP_INT_MAX
);

/**
 * Render the page the way WordPress is about to, and return it when it showed
 * this post's content: array( head HTML, content HTML ), or null.
 *
 * Content is kept only as the page's own main loop printed it, after every
 * the_content filter. So whatever keeps the content from a visitor keeps it
 * from the copy too: a coming-soon or members template, a paywall inside
 * the_content, a 503. A page builder that never calls the_content has no copy.
 *
 * @param string  $template The template WordPress chose, after every filter.
 * @param WP_Post $post     The post.
 */
function cleo_markdown_render_page( string $template, WP_Post $post ) {
	$content = null;
	$keep    = function ( $html ) use ( $post, &$content ) {
		// Not the_content run by an SEO plugin for a description: that is outside the loop.
		if ( null === $content && in_the_loop() && is_main_query() && (int) get_the_ID() === (int) $post->ID ) {
			$content = (string) $html;
		}
		return $html;
	};
	add_filter( 'the_content', $keep, PHP_INT_MAX );
	ob_start();
	load_template( $template, false );
	$page = (string) ob_get_clean();
	remove_filter( 'the_content', $keep, PHP_INT_MAX );
	$end = stripos( $page, '</head>' );
	if ( null === $content || false === $end || 200 !== http_response_code() ) {
		return null;
	}
	if ( false !== strpos( $post->post_content, '<!--nextpage-->' ) ) {
		// The page showed one part of a split post; the copy has them all.
		rewind_posts();
		while ( have_posts() ) {
			the_post();
			$content = (string) apply_filters( 'the_content', str_replace( '<!--nextpage-->', '', $post->post_content ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as the theme would.
		}
	}
	return array( substr( $page, 0, $end ), $content );
}

// Page caches replay a stored body as HTML, without the copy's headers.
add_action(
	'template_redirect',
	function () {
		if ( cleo_markdown_request_post() && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name every page cache reads.
		}
	},
	0
);

/*
 * Last on template_include: every template_redirect has run, and every plugin
 * that swaps the template (coming soon, members only) has had its say. A
 * request that names a page but may not have its copy gets a 404, never the
 * HTML page at a .md address.
 */
add_filter(
	'template_include',
	function ( $template ) {
		$post_id = cleo_markdown_request_post();
		if ( ! $post_id ) {
			return $template;
		}
		$response = null;
		$level    = ob_get_level();
		cleo_safely(
			function () use ( $template, $post_id, &$response ) {
				$post = get_post( $post_id );
				if ( ! is_string( $template ) || '' === $template || ! $post instanceof WP_Post
					|| ! is_singular() || (int) get_queried_object_id() !== $post_id
					|| ! Cleo_Markdown::eligible( cleo_markdown_post_facts( $post ) ) ) {
					return;
				}
				$permalink = (string) get_permalink( $post );
				$page      = cleo_markdown_render_page( $template, $post );
				if ( null === $page || ! Cleo_Markdown::head_allows( $page[0], $permalink, headers_list() ) ) {
					return;
				}
				$response = array(
					'headers' => Cleo_Markdown::headers( $permalink, is_user_logged_in() ),
					'body'    => Cleo_Markdown::document(
						wp_strip_all_tags( html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
						$permalink,
						(string) get_post_modified_time( 'c', true, $post ),
						Cleo_Html_To_Markdown::convert( $page[1], $permalink )
					),
				);
			}
		);
		// Another plugin may have thrown with the page still held.
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		if ( headers_sent() ) {
			// Something printed early: without our headers the copy would be read as HTML.
			exit;
		}
		if ( null === $response ) {
			status_header( 404 );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: noindex' );
			echo 'Not found';
			exit;
		}
		status_header( 200 );
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markdown, sent as text/markdown with nosniff.
		exit;
	},
	PHP_INT_MAX
);

/**
 * The head link. The whole <head> is held from the first wp_head callback to
 * the last, so the decision sees what every SEO plugin printed (noindex, a
 * canonical elsewhere, another plugin's Markdown link) before the link is
 * added. If another plugin left an output buffer open in between, the head is
 * left exactly as printed and no link is added.
 *
 * @param int|null $start The buffer level just opened, 0 to forget it, or null to read it.
 */
function cleo_markdown_head_buffer( $start = null ) {
	static $level = 0;
	if ( null !== $start ) {
		$level = (int) $start;
	}
	return $level;
}

add_action(
	'wp_head',
	function () {
		if ( cleo_markdown_request_post() || ! is_singular( Cleo_Markdown::POST_TYPES ) ) {
			return;
		}
		cleo_safely(
			function () {
				$post = get_queried_object();
				if ( ! $post instanceof WP_Post || ! cleo_markdown_switch_on() || 'none' !== cleo_markdown_state()
					|| ! Cleo_Markdown::eligible( cleo_markdown_post_facts( $post ) )
					|| ! Cleo_Markdown::has_address( (string) get_permalink( $post ), home_url( '/' ) ) ) {
					return;
				}
				ob_start();
				cleo_markdown_head_buffer( ob_get_level() );
			}
		);
	},
	PHP_INT_MIN
);

add_action(
	'wp_head',
	function () {
		$level = cleo_markdown_head_buffer();
		if ( ! $level ) {
			return;
		}
		cleo_markdown_head_buffer( 0 );
		if ( ob_get_level() !== $level ) {
			return;
		}
		$head = (string) ob_get_clean();
		$link = '';
		cleo_safely(
			function () use ( $head, &$link ) {
				$post      = get_queried_object();
				$permalink = (string) get_permalink( $post );
				if ( ! Cleo_Markdown::names_copy( $head ) && Cleo_Markdown::head_allows( $head, $permalink, headers_list() ) ) {
					$link = Cleo_Markdown::link_tag( Cleo_Markdown::md_url( $permalink, home_url( '/' ) ) );
				}
			}
		);
		echo $head . $link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the head other code printed, unchanged, plus a link built with esc_url.
	},
	PHP_INT_MAX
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

				// Cheap when nothing changed: a hash comparison. A new crawler
				// list from the check-in reaches WP Rocket here.
				cleo_cache_sync();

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

				// Page views read this instead of counting the table.
				cleo_queue()->remember_count();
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
					array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n' ),
					CLEO_WP_VERSION,
					true
				);
				wp_set_script_translations( 'cleo-form-block', 'cleo-by-regenai' );
				// apiVersion and title match assets/cleo-form-block.js.
				register_block_type(
					'cleo/form',
					array(
						'api_version'     => 3,
						'title'           => __( 'CLEO form', 'cleo-by-regenai' ),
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
// Site Health (Tools → Site Health). Registered everywhere, because WordPress
// also runs the checks from its weekly scheduled task.
// ---------------------------------------------------------------------------

cleo_safely(
	function () {
		Cleo_Site_Health::register();
	}
);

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

// ---------------------------------------------------------------------------
// Read-only abilities for AI agents on the site (WordPress 6.9+, CLEO-966)
// ---------------------------------------------------------------------------

// The hooks only fire where the Abilities API exists (core 6.9+, or its feature
// plugin), and the class checks for the functions again before calling them,
// so older WordPress registers nothing. Not gated on function_exists() here: a
// feature plugin loaded after this one would define it too late to be seen.
add_action(
	'wp_abilities_api_categories_init',
	function () {
		cleo_safely( array( 'Cleo_Abilities', 'register_category' ) );
	}
);
add_action(
	'wp_abilities_api_init',
	function () {
		cleo_safely( array( 'Cleo_Abilities', 'register' ) );
	}
);
