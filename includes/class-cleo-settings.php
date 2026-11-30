<?php
/**
 * The admin screen: one key in, everything else reported back out.
 *
 * The design goal is that a client can answer "is this working?" without
 * contacting support. So the screen shows the queue depth, the last successful
 * send, the detected caching layer and what coverage that implies — rather than
 * a bare "connected" light that is true right up until it isn't.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Settings {

	const PAGE_SLUG  = 'cleo-by-regenai';
	const NONCE      = 'cleo_save_settings';
	const NONCE_HELPERS = 'cleo_save_remote_helpers';
	const NONCE_SEO_HOSTS  = 'cleo_save_seo_hosts';
	const NONCE_SEO_EXPORT = 'cleo_seo_export';
	const NONCE_SITE_SETTINGS = 'cleo_save_site_settings';
	/** The nonce action of a "Turn off" form is this prefix plus the key. */
	const NONCE_SITE_OFF_PREFIX = 'cleo_site_setting_off_';
	/** The admin-post action that streams the JSON export. */
	const EXPORT_ACTION = 'cleo_seo_export';
	/** Most hosts the canonical allowlist keeps. */
	const MAX_CANONICAL_HOSTS = 50;
	/** One LDH hostname with at least one dot, already lowercased and trimmed. */
	const HOSTNAME_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';
	const CAPABILITY = 'manage_options';

	/** What this request's form post produced; null until it has been handled. */
	private static $post_message = null;

	public static function register() {
		$hook = add_options_page(
			__( 'Cleo', 'cleo-by-regenai' ),
			__( 'Cleo', 'cleo-by-regenai' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
		// Handle a save on the page's load hook, before admin_notices runs, so
		// the rejected-key notice reflects the key just saved rather than the
		// one before it.
		if ( $hook ) {
			add_action(
				'load-' . $hook,
				function () {
					cleo_safely( array( __CLASS__, 'process_post' ) );
				}
			);
		}
	}

	/**
	 * Handle whichever settings form was posted, once per request, and return
	 * the message to show ('' when nothing was posted).
	 */
	public static function process_post() {
		if ( null !== self::$post_message ) {
			return self::$post_message;
		}
		$store   = cleo_store();
		$message = self::handle_post( $store, cleo_config() );
		if ( '' === $message ) {
			$message = self::handle_helpers_post( $store );
		}
		if ( '' === $message ) {
			$message = self::handle_site_settings_post( $store );
		}
		if ( '' === $message ) {
			$message = self::handle_site_setting_off_post();
		}
		if ( '' === $message ) {
			$message = self::handle_seo_hosts_post();
		}
		self::$post_message = $message;
		return $message;
	}

	/**
	 * A wrong key cannot fix itself, so it is surfaced on every admin screen
	 * rather than only on ours — otherwise a site sits silently broken until
	 * someone happens to look.
	 */
	public static function maybe_render_auth_notice( $store ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		if ( ! $store->get( 'cleo_auth_failed', 0 ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Cleo:', 'cleo-by-regenai' ),
			esc_html__(
				'your site key was rejected. AI crawler tracking is paused until it is corrected under Settings → Cleo.',
				'cleo-by-regenai'
			)
		);
	}

	/** The admin's switches: key in Cleo_Config::OPTION_SWITCHES => form field name. */
	private static function switch_fields() {
		return array(
			'visitor_tag'  => 'cleo_visitor_tag',
			'form_capture' => 'cleo_form_capture',
			'leadpipe'     => 'cleo_leadpipe',
			'cache_bypass' => 'cleo_cache_bypass',
		);
	}

	/** Plain words for a Cleo_Config::switch_status() code. */
	private static function status_text( $status ) {
		switch ( $status ) {
			case 'on':
				return __( 'On.', 'cleo-by-regenai' );
			case 'off_here':
				return __( 'Off: switched off here.', 'cleo-by-regenai' );
			case 'not_in_account':
				return __( 'Off: your CLEO account has no visitor tag for this site.', 'cleo-by-regenai' );
			case 'blocked':
				return __( 'Off: CLEO sent a script address that is not on a CLEO domain or a subdomain of this site, so no tag is added.', 'cleo-by-regenai' );
			case 'needs_tag':
				return __( 'Off: needs the visitor tag, which is not loading.', 'cleo-by-regenai' );
			case 'off_in_account':
				return __( 'Off: not active for this site in your CLEO account.', 'cleo-by-regenai' );
			default:
				return __( 'Allowed here. Your CLEO dashboard decides whether it runs.', 'cleo-by-regenai' );
		}
	}

	/**
	 * One switch row. $description is escaped here; pass plain text. A null
	 * $status prints no status line.
	 */
	private static function render_switch( $field, $title, $label, $description, $checked, $status ) {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $title ); ?></th>
			<td>
				<label for="<?php echo esc_attr( $field ); ?>">
					<input name="<?php echo esc_attr( $field ); ?>" id="<?php echo esc_attr( $field ); ?>" type="checkbox" value="1" <?php checked( $checked ); ?> />
					<?php echo esc_html( $label ); ?>
				</label>
				<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php if ( null !== $status ) : ?>
					<p class="description"><strong><?php esc_html_e( 'Status:', 'cleo-by-regenai' ); ?></strong> <?php echo esc_html( self::status_text( $status ) ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/** Plain words for the security plugin whose setting is switching Application Passwords off. Site Health shows it too. */
	public static function security_hint( $plugin ) {
		switch ( $plugin ) {
			case 'wordfence':
				return __( 'Wordfence is active. Its option "Disable WordPress application passwords" (Wordfence → All Options → Brute Force Protection) turns Application Passwords off, and it is on by default on new installs. Untick it to allow a CLEO connection.', 'cleo-by-regenai' );
			case 'solid_security':
				return __( 'Solid Security (now Kadence Security) is active. Under Security → Settings → Two-Factor, the "Application Passwords" setting limits which user groups can have Application Passwords. Include the account you connect with. A read-only Application Password connects but makes every CLEO change fail, so keep it at full access.', 'cleo-by-regenai' );
			case 'hostinger':
				return __( 'Hostinger Tools is active. Its "Disable application passwords" option (Hostinger → Tools → Security) turns Application Passwords off. Switch it off to allow a CLEO connection.', 'cleo-by-regenai' );
		}
		return '';
	}

	/** Plain words for a Cleo_Connection::blockers() code. Site Health shows it too. */
	public static function blocker_text( $code ) {
		switch ( $code ) {
			case 'not_supported':
				return __( 'WordPress turns Application Passwords off on sites without HTTPS.', 'cleo-by-regenai' );
			case 'not_available':
				return __( 'A plugin or setting has turned Application Passwords off.', 'cleo-by-regenai' );
			case 'not_for_user':
				return __( 'Application Passwords are turned off for your account.', 'cleo-by-regenai' );
		}
		return '';
	}

	/**
	 * The Connection panel. Display and links only: no form, no request, and no
	 * change to any other plugin. The password itself is core's, so revoking it
	 * happens on the user's profile page.
	 */
	private static function render_connection_panel() {
		$items    = Cleo_Connection::find();
		$blockers = Cleo_Connection::current_blockers();
		$terms    = 'https://regencleo.ai/terms';
		$privacy  = 'https://regencleo.ai/privacy';
		?>
		<div id="cleo-connection">
			<h2><?php esc_html_e( 'Connection', 'cleo-by-regenai' ); ?></h2>
			<?php if ( empty( $items ) ) : ?>
				<p><strong><?php esc_html_e( 'Not connected', 'cleo-by-regenai' ); ?></strong></p>
			<?php else : ?>
				<ul>
					<?php foreach ( $items as $item ) : ?>
						<li>
							<?php
							$when = null === $item['last_used']
								? __( 'Never used', 'cleo-by-regenai' )
								: wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $item['last_used'] );
							printf(
								/* translators: 1: user display name, 2: Application Password name, 3: last used date or "Never used" */
								esc_html__( 'Connected as %1$s. Password: %2$s. Last used: %3$s.', 'cleo-by-regenai' ),
								'<strong>' . esc_html( $item['display_name'] ) . '</strong>',
								esc_html( $item['name'] ),
								esc_html( $when )
							);
							?>
							<?php $revoke = Cleo_Connection::revoke_url( $item['user_id'] ); ?>
							<?php if ( '' !== $revoke ) : ?>
								<a href="<?php echo esc_url( $revoke ); ?>"><?php esc_html_e( 'Disconnect', 'cleo-by-regenai' ); ?></a>
							<?php else : ?>
								<?php esc_html_e( 'An administrator who can edit this user can disconnect it from their profile.', 'cleo-by-regenai' ); ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<p>
				<a class="button button-secondary" href="<?php echo esc_url( Cleo_Connection::connect_url() ); ?>"><?php esc_html_e( 'Connect to CLEO', 'cleo-by-regenai' ); ?></a>
			</p>
			<p class="description">
				<?php esc_html_e( 'CLEO will receive an Application Password with all of that WordPress user\'s permissions. Sign in as a dedicated administrator account first (recommended).', 'cleo-by-regenai' ); ?>
				<a href="<?php echo esc_url( $terms ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'CLEO terms', 'cleo-by-regenai' ); ?></a>,
				<a href="<?php echo esc_url( $privacy ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'CLEO privacy policy', 'cleo-by-regenai' ); ?></a>.
			</p>
			<?php if ( Cleo_Connection::creation_emails_on() ) : ?>
				<p class="description">
					<?php esc_html_e( 'WordPress emails the account you connect with each time an Application Password is added to it, unless a plugin or setting has turned those emails off. Connecting CLEO usually adds two (one when you approve, then the one CLEO keeps), so expect up to two emails titled "Application Password Created". You do not need to do anything.', 'cleo-by-regenai' ); ?>
				</p>
			<?php endif; ?>
			<p class="description">
				<?php esc_html_e( 'Disconnect opens that user\'s profile, where WordPress\'s Revoke button removes the Application Password. WordPress keeps the Application Password after the plugin is deactivated or deleted, so use Revoke (Users → Profile → Application Passwords) if you stop using CLEO.', 'cleo-by-regenai' ); ?>
			</p>

			<?php if ( in_array( true, array_column( $items, 'read_only' ), true ) ) : ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'Kadence Security has made CLEO\'s Application Password read-only, so CLEO can read your site but every change it makes will fail. Disconnect, then connect CLEO again and leave "Read Only" unticked.', 'cleo-by-regenai' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $blockers ) ) : ?>
				<div class="notice notice-warning inline">
					<?php foreach ( $blockers as $code ) : ?>
						<p><?php echo esc_html( self::blocker_text( $code ) ); ?></p>
					<?php endforeach; ?>
					<?php foreach ( Cleo_Connection::detect_responsible() as $plugin ) : ?>
						<?php $hint = self::security_hint( $plugin ); ?>
						<?php if ( '' !== $hint ) : ?>
							<p><?php echo esc_html( $hint ); ?></p>
						<?php endif; ?>
					<?php endforeach; ?>
					<p>
						<?php esc_html_e( 'Tools → Site Health tests whether your server passes the Authorization header to PHP, which Application Passwords need.', 'cleo-by-regenai' ); ?>
						<a href="<?php echo esc_url( admin_url( 'site-health.php' ) ); ?>"><?php esc_html_e( 'Open Site Health', 'cleo-by-regenai' ); ?></a>
					</p>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/** The remote helper switches, in display order: feature key => form field and checkbox copy. */
	private static function helper_fields() {
		return array(
			'cache_purge'           => array(
				'field' => 'cleo_helper_cache_purge',
				'label' => __( 'Let CLEO clear page caches', 'cleo-by-regenai' ),
				'none'  => __( 'No supported cache plugin is active', 'cleo-by-regenai' ),
			),
			'elementor_document'    => array(
				'field' => 'cleo_helper_elementor_document',
				'label' => __( 'Let CLEO read and edit Elementor page content', 'cleo-by-regenai' ),
				'none'  => __( 'Elementor not active', 'cleo-by-regenai' ),
			),
			'resolve_url'           => array(
				'field' => 'cleo_helper_resolve_url',
				'label' => __( 'Let CLEO look up which page a URL belongs to', 'cleo-by-regenai' ),
				'none'  => '',
			),
			'term_description_html' => array(
				'field' => 'cleo_helper_term_description_html',
				'label' => __( 'Let CLEO edit category and tag descriptions', 'cleo-by-regenai' ),
				'none'  => '',
			),
			'seo_fields'            => array(
				'field' => 'cleo_helper_seo_fields',
				'label' => __( 'Let CLEO change SEO titles, descriptions and canonical links', 'cleo-by-regenai' ),
				'none'  => '',
			),
		);
	}

	/**
	 * The line under a helper switch: what was detected, or why nothing was.
	 * A helper that is not built yet says nothing.
	 *
	 * @param array  $feature Cleo_Capabilities::feature() output.
	 * @param string $none    Words for "the plugin it needs is not there".
	 */
	private static function helper_status( array $feature, $none ) {
		if ( 'not_implemented' === $feature['reason'] ) {
			return '';
		}
		$labels = array(
			'responsive_accordion' => 'Responsive Accordion',
			'smart_slider_3'       => 'Smart Slider 3',
			'wp_rocket'            => 'WP Rocket',
			'litespeed_cache'      => 'LiteSpeed Cache',
			'w3_total_cache'       => 'W3 Total Cache',
			'wp_super_cache'       => 'WP Super Cache',
			'wp_fastest_cache'     => 'WP Fastest Cache',
			'sg_optimizer'         => 'Speed Optimizer',
			'cloudflare'           => 'Cloudflare',
			'hostinger_tools'      => 'Hostinger Tools',
			'elementor'            => 'Elementor',
			'elementor_pro'        => 'Elementor Pro',
		);
		$names  = array();
		foreach ( $feature['integrations'] as $integration ) {
			$label   = isset( $labels[ $integration['id'] ] ) ? $labels[ $integration['id'] ] : $integration['id'];
			$names[] = trim( $label . ' ' . (string) $integration['version'] );
		}
		$ids = array_column( $feature['integrations'], 'id' );
		if ( in_array( 'elementor', $ids, true ) && in_array( $feature['reason'], array( 'unsupported_version', 'unsupported_api' ), true ) ) {
			$named = $names[ array_search( 'elementor', $ids, true ) ];
			$state = Cleo_Elementor_Documents::state();
			if ( 'refused' === $state ) {
				if ( Cleo_Elementor_Documents::pro_refused() && in_array( 'elementor_pro', $ids, true ) ) {
					$named = $names[ array_search( 'elementor_pro', $ids, true ) ];
				}
				/* translators: %s: Elementor and its version. */
				return sprintf( __( 'CLEO has paused page changes through %s while it fixes a problem with this version.', 'cleo-by-regenai' ), $named );
			}
			if ( 'api_missing' === $state ) {
				/* translators: %s: Elementor and its version. */
				return sprintf( __( '%s has changed in a way CLEO cannot write through yet.', 'cleo-by-regenai' ), $named );
			}
			/* translators: %s: Elementor and its version. */
			return sprintf( __( '%s has not been tested with CLEO yet.', 'cleo-by-regenai' ), $named );
		}
		if ( $names ) {
			/* translators: %s: plugin names, comma separated. */
			return sprintf( __( '%s detected', 'cleo-by-regenai' ), implode( ', ', $names ) );
		}
		return 'dependency_missing' === $feature['reason'] ? $none : '';
	}

	/** Saves the Remote helpers form. Returns a notice, or an empty string when nothing was submitted. */
	private static function handle_helpers_post( $store ) {
		if ( empty( $_POST['cleo_helpers_submit'] ) || ! current_user_can( self::CAPABILITY ) ) {
			return '';
		}
		if ( ! isset( $_POST['cleo_helpers_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['cleo_helpers_nonce'] ) ), self::NONCE_HELPERS ) ) {
			return '';
		}
		// An unticked checkbox is absent from the post, which means off.
		$input = array();
		foreach ( self::helper_fields() as $key => $row ) {
			$input[ $key ] = isset( $_POST[ $row['field'] ] );
		}
		Cleo_Capabilities::write_switches( $store, $input );
		return __( 'Remote helper settings saved.', 'cleo-by-regenai' );
	}

	/** The Remote helpers form: five local switches, all off until an administrator turns them on. */
	private static function render_helpers_panel( $store ) {
		$switches = Cleo_Capabilities::read_switches( $store );
		$blocked  = array(
			'smartslider_alt' => __( 'Smart Slider 3 has no public way to set alt text', 'cleo-by-regenai' ),
			'faq_items'       => __( 'Responsive Accordion has no public way to save FAQ items', 'cleo-by-regenai' ),
		);
		?>
		<form method="post">
			<?php wp_nonce_field( self::NONCE_HELPERS, 'cleo_helpers_nonce' ); ?>
			<h2><?php esc_html_e( 'Remote helpers', 'cleo-by-regenai' ); ?></h2>
			<p><?php esc_html_e( 'CLEO can only do these things after you turn them on here. Every change CLEO makes is listed under CLEO changes, and most can be undone there.', 'cleo-by-regenai' ); ?></p>
			<table class="form-table" role="presentation">
				<?php foreach ( self::helper_fields() as $key => $row ) : ?>
					<?php
					$status = 'seo_fields' === $key
						? self::seo_status( self::seo_feature() )
						: self::helper_status( Cleo_Capabilities::feature( $key, $switches[ $key ] ), $row['none'] );
					?>
					<tr>
						<td>
							<label for="<?php echo esc_attr( $row['field'] ); ?>">
								<input name="<?php echo esc_attr( $row['field'] ); ?>" id="<?php echo esc_attr( $row['field'] ); ?>" type="checkbox" value="1" <?php checked( $switches[ $key ] ); ?> />
								<?php echo esc_html( $row['label'] ); ?>
							</label>
							<?php if ( '' !== $status ) : ?>
								<p class="description"><?php echo esc_html( $status ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php
			$lines = array();
			foreach ( $blocked as $key => $text ) {
				if ( ! empty( Cleo_Capabilities::feature( $key, false )['integrations'] ) ) {
					$lines[] = $text;
				}
			}
			if ( $lines ) :
				?>
				<h3><?php esc_html_e( 'Not available', 'cleo-by-regenai' ); ?></h3>
				<ul style="color:#787c82;list-style:disc;margin-left:1.5em">
					<?php foreach ( $lines as $line ) : ?>
						<li><?php echo esc_html( $line ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php submit_button( __( 'Save remote helpers', 'cleo-by-regenai' ), 'primary', 'cleo_helpers_submit' ); ?>
		</form>
		<?php
	}

	// -------------------------------------------------------------------------
	// Site-wide settings
	// -------------------------------------------------------------------------

	/** The site-wide switches, in display order: feature key => form field and checkbox copy. */
	private static function site_setting_fields() {
		return array(
			'robots_sitemap' => array(
				'field' => 'cleo_site_robots_sitemap',
				'name'  => __( 'Sitemap line in robots.txt', 'cleo-by-regenai' ),
				'label' => __( 'Let CLEO add your sitemap\'s address to robots.txt', 'cleo-by-regenai' ),
			),
			'xml_sitemap'    => array(
				'field' => 'cleo_site_xml_sitemap',
				'name'  => __( 'WordPress XML sitemap', 'cleo-by-regenai' ),
				'label' => __( 'Let CLEO switch WordPress\'s built-in XML sitemap back on', 'cleo-by-regenai' ),
			),
			'canonical_link' => array(
				'field' => 'cleo_site_canonical_link',
				'name'  => __( 'Standard canonical link', 'cleo-by-regenai' ),
				'label' => __( 'Let CLEO put back WordPress\'s standard canonical link', 'cleo-by-regenai' ),
			),
			'favicon'        => array(
				'field' => 'cleo_site_favicon',
				'name'  => __( 'Site icon link', 'cleo-by-regenai' ),
				'label' => __( 'Let CLEO put back the link to your site icon', 'cleo-by-regenai' ),
			),
		);
	}

	/**
	 * Saves the Site-wide settings form: the four local switches. Returns a
	 * notice, or an empty string when nothing valid was submitted.
	 */
	private static function handle_site_settings_post( $store ) {
		if ( empty( $_POST['cleo_site_settings_submit'] ) || ! current_user_can( self::CAPABILITY ) ) {
			return '';
		}
		if ( ! isset( $_POST['cleo_site_settings_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['cleo_site_settings_nonce'] ) ), self::NONCE_SITE_SETTINGS ) ) {
			return '';
		}
		// An unticked checkbox is absent from the post, which means off.
		$input = array();
		foreach ( self::site_setting_fields() as $key => $row ) {
			$input[ $key ] = isset( $_POST[ $row['field'] ] );
		}
		Cleo_Capabilities::write_switches( $store, $input );
		return __( 'Site-wide settings saved.', 'cleo-by-regenai' );
	}

	/**
	 * Runs a "Turn off" form: clears one stored value through the change log, so
	 * it leaves a receipt, with the switch off and with CLEO disconnected.
	 * Returns a notice, or an empty string when the request is not allowed.
	 */
	public static function handle_site_setting_off_post(): string {
		if ( empty( $_POST['cleo_site_off_submit'] ) || ! current_user_can( self::CAPABILITY ) ) {
			return '';
		}
		$key = isset( $_POST['cleo_site_off_key'] ) ? sanitize_key( wp_unslash( $_POST['cleo_site_off_key'] ) ) : '';
		if ( ! Cleo_Site_Settings::is_key( $key ) ) {
			return '';
		}
		$field = 'cleo_site_off_nonce_' . $key;
		if ( ! isset( $_POST[ $field ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ $field ] ) ), self::NONCE_SITE_OFF_PREFIX . $key ) ) {
			return '';
		}
		$id      = wp_generate_uuid4();
		$receipt = Cleo_Change_Log::run(
			array(
				'feature'      => $key,
				'operation_id' => $id,
				'request_hash' => Cleo_Change_Log::request_hash(
					'POST',
					'local/site-settings/' . $key,
					array(
						'operation_id' => $id,
						'value'        => null,
					)
				),
				'target'       => array(
					'kind'    => 'site',
					'id'      => null,
					'subtype' => $key,
				),
				'source'       => 'local',
			),
			Cleo_Site_Setting_Change::local_off( $key )
		);
		if ( is_wp_error( $receipt ) ) {
			return 'cleo_locked' === $receipt->get_error_code()
				? __( 'Another change is in progress. Try again in a moment.', 'cleo-by-regenai' )
				: __( 'CLEO could not turn this setting off. Undo the change under CLEO changes instead.', 'cleo-by-regenai' );
		}
		if ( ! in_array( $receipt['state'], array( 'saved', 'unchanged' ), true ) ) {
			return __( 'The change did not finish. Undo it under CLEO changes.', 'cleo-by-regenai' );
		}
		return __( 'Setting turned off. You can turn it back on from CLEO changes with Undo.', 'cleo-by-regenai' );
	}

	/** Plain words for one conflict token that blocks a setting. */
	private static function site_blocked_text( string $token, array $env ): string {
		switch ( $token ) {
			case 'robots_file':
				return __( 'Your site has a robots.txt file, which WordPress cannot change.', 'cleo-by-regenai' );
			case 'subfolder_install':
				return __( 'Your site lives in a subfolder, so its robots.txt is not WordPress\'s.', 'cleo-by-regenai' );
			case 'plain_permalinks':
				return __( 'Your permalinks are set to Plain, so WordPress does not serve a robots.txt.', 'cleo-by-regenai' );
			case 'sitemap_plugin':
				$ids = isset( $env['sitemap_plugins'] ) && is_array( $env['sitemap_plugins'] ) ? array_keys( $env['sitemap_plugins'] ) : array();
				if ( ! empty( $env['jetpack_sitemaps'] ) ) {
					$ids[] = 'jetpack';
				}
				sort( $ids, SORT_STRING );
				if ( count( $ids ) > 1 ) {
					/* translators: %s: sitemap plugin names joined with "and". */
					return sprintf( __( '%s provide your sitemap.', 'cleo-by-regenai' ), self::names( $ids ) );
				}
				/* translators: %s: a sitemap plugin name. */
				return sprintf( __( '%s provides your sitemap.', 'cleo-by-regenai' ), self::names( $ids ? $ids : array( 'jetpack' ) ) );
			case 'seo_plugin':
				if ( isset( $env['seo_owner'] ) && 'conflict' === $env['seo_owner'] ) {
					return __( 'More than one SEO plugin is active, so CLEO leaves this alone.', 'cleo-by-regenai' );
				}
				$found = isset( $env['seo_plugins'] ) && is_array( $env['seo_plugins'] ) ? array_column( $env['seo_plugins'], 'id' ) : array();
				$ids   = array_values( array_unique( array_merge( $found, isset( $env['canonical_printers'] ) && is_array( $env['canonical_printers'] ) ? $env['canonical_printers'] : array() ) ) );
				if ( array() === $ids ) {
					return __( 'An SEO plugin manages this.', 'cleo-by-regenai' );
				}
				if ( count( $ids ) > 1 ) {
					/* translators: %s: SEO plugin or theme names joined with "and". */
					return sprintf( __( '%s manage this.', 'cleo-by-regenai' ), self::names( $ids ) );
				}
				/* translators: %s: an SEO plugin name. */
				return sprintf( __( '%s manages this.', 'cleo-by-regenai' ), self::owner_name( (string) $ids[0] ) );
		}
		return '';
	}

	/**
	 * The status lines under one site-wide checkbox: what is on, what pauses
	 * it, and what CLEO will not change. Tokens that are not shown (a plugin
	 * that is not there) say nothing.
	 *
	 * @param string     $key   Feature key.
	 * @param array|null $value The stored value, or null.
	 * @param array      $env   Cleo_Site_Settings::env_for() facts.
	 * @return string[]
	 */
	public static function site_setting_status( string $key, ?array $value, array $env ): array {
		$lines   = array();
		$blocked = Cleo_Site_Settings::blocking( $key, $env );
		$reasons = array();
		foreach ( $blocked as $token ) {
			$reasons[] = self::site_blocked_text( $token, $env );
		}
		if ( null !== $value && array() === $blocked ) {
			switch ( $key ) {
				case 'robots_sitemap':
					/* translators: %s: a sitemap address. */
					$lines[] = sprintf( __( 'On: CLEO adds Sitemap: %s', 'cleo-by-regenai' ), home_url( '/' . $value['sitemap_path'] ) );
					break;
				case 'xml_sitemap':
					$lines[] = __( 'On: WordPress\'s built-in XML sitemap is switched on.', 'cleo-by-regenai' );
					break;
				case 'canonical_link':
					$lines[] = __( 'On: WordPress\'s standard canonical link is put back when your theme removes it.', 'cleo-by-regenai' );
					break;
				case 'favicon':
					$lines[] = __( 'On: the link to your site icon is put back when your theme removes it.', 'cleo-by-regenai' );
					break;
			}
		} elseif ( array() !== $blocked ) {
			$prefix = null !== $value ? __( 'Paused: ', 'cleo-by-regenai' ) : __( 'Not available: ', 'cleo-by-regenai' );
			foreach ( $reasons as $reason ) {
				$lines[] = $prefix . $reason;
			}
		}
		foreach ( Cleo_Site_Settings::non_blocking( $key, $env ) as $token ) {
			if ( 'search_engines_discouraged' === $token ) {
				$lines[] = __( 'WordPress is set to discourage search engines. CLEO never changes that setting. You can change it under Settings > Reading.', 'cleo-by-regenai' );
			} elseif ( 'no_site_icon' === $token ) {
				$lines[] = __( 'No site icon is chosen. Choose one under Appearance > Customise.', 'cleo-by-regenai' );
			}
		}
		return $lines;
	}

	/** The Site-wide settings form: four local switches, all off until an administrator turns them on. */
	private static function render_site_settings_panel( $store ) {
		$switches = Cleo_Capabilities::read_switches( $store );
		$stored   = array();
		?>
		<form method="post">
			<?php wp_nonce_field( self::NONCE_SITE_SETTINGS, 'cleo_site_settings_nonce' ); ?>
			<h2><?php esc_html_e( 'Site-wide settings', 'cleo-by-regenai' ); ?></h2>
			<p><?php esc_html_e( 'CLEO can change these settings for your whole site after you allow it here. Each change is listed under CLEO changes, where you can undo it. They keep working if your CLEO plan ends. They stop if you deactivate this plugin.', 'cleo-by-regenai' ); ?></p>
			<table class="form-table" role="presentation">
				<?php foreach ( self::site_setting_fields() as $key => $row ) : ?>
					<?php
					$value = Cleo_Site_Settings::read( $store, $key );
					if ( null !== $value ) {
						$stored[ $key ] = $row;
					}
					$lines = self::site_setting_status( $key, $value, Cleo_Site_Settings::env_for( $key ) );
					?>
					<tr>
						<td>
							<label for="<?php echo esc_attr( $row['field'] ); ?>">
								<input name="<?php echo esc_attr( $row['field'] ); ?>" id="<?php echo esc_attr( $row['field'] ); ?>" type="checkbox" value="1" <?php checked( $switches[ $key ] ); ?> />
								<?php echo esc_html( $row['label'] ); ?>
							</label>
							<?php foreach ( $lines as $line ) : ?>
								<p class="description"><?php echo esc_html( $line ); ?></p>
							<?php endforeach; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php submit_button( __( 'Save site-wide settings', 'cleo-by-regenai' ), 'primary', 'cleo_site_settings_submit' ); ?>
		</form>
		<?php if ( $stored ) : ?>
			<h3><?php esc_html_e( 'Settings CLEO has changed', 'cleo-by-regenai' ); ?></h3>
			<?php foreach ( $stored as $key => $row ) : ?>
				<form method="post" style="margin-bottom:.5em">
					<?php wp_nonce_field( self::NONCE_SITE_OFF_PREFIX . $key, 'cleo_site_off_nonce_' . $key ); ?>
					<input type="hidden" name="cleo_site_off_key" value="<?php echo esc_attr( $key ); ?>" />
					<?php echo esc_html( $row['name'] ); ?>
					<?php submit_button( __( 'Turn off', 'cleo-by-regenai' ), 'secondary small', 'cleo_site_off_submit', false ); ?>
				</form>
			<?php endforeach; ?>
		<?php endif; ?>
		<?php
	}

	// -------------------------------------------------------------------------
	// SEO fields
	// -------------------------------------------------------------------------

	/**
	 * The seo_fields facts as the status line reads them: reason (with the
	 * switch taken as on), integrations and details. The owners class is
	 * Cleo_SEO_Service's, so the screen and the routes agree.
	 */
	public static function seo_feature(): array {
		$owners = Cleo_SEO_Service::$owners;
		$facts  = $owners::facts();
		return array(
			'reason'       => Cleo_Capabilities::reason( $facts, true ),
			'integrations' => $facts['integrations'],
			'details'      => (array) $facts['details'],
		);
	}

	/** An owner id's product name. Site Health shows it too. */
	public static function owner_name( string $id ): string {
		$names = array(
			'yoast'             => 'Yoast SEO',
			'rank_math'         => 'Rank Math',
			'aioseo'            => 'All in One SEO',
			'seopress'          => 'SEOPress',
			'the_seo_framework' => 'The SEO Framework',
			'slim_seo'          => 'Slim SEO',
			'smartcrawl'        => 'SmartCrawl',
			'squirrly'          => 'Squirrly SEO',
			'jetpack_seo'       => 'Jetpack SEO',
			'genesis'           => 'Genesis',
			'divi'              => 'Divi',
			'avada'             => 'Avada',
			'jetpack'           => 'Jetpack',
			'xml_sitemap_feed'  => 'XML Sitemap & Google News',
			'google_sitemap_generator' => 'XML Sitemap Generator for Google',
		);
		return isset( $names[ $id ] ) ? $names[ $id ] : $id;
	}

	/** Product names joined as "A, B and C". */
	private static function names( array $ids ): string {
		$names = array_map( array( __CLASS__, 'owner_name' ), array_values( $ids ) );
		$last  = array_pop( $names );
		return array() === $names ? (string) $last : implode( ', ', $names ) . ' ' . __( 'and', 'cleo-by-regenai' ) . ' ' . $last;
	}

	/** Fields as "title, description and canonical link", in that order. */
	private static function field_list( array $fields ): string {
		$words = array(
			'title'       => __( 'title', 'cleo-by-regenai' ),
			'description' => __( 'description', 'cleo-by-regenai' ),
			'canonical'   => __( 'canonical link', 'cleo-by-regenai' ),
		);
		$out   = array();
		foreach ( $words as $field => $word ) {
			if ( in_array( $field, $fields, true ) ) {
				$out[] = $word;
			}
		}
		$last = array_pop( $out );
		return array() === $out ? (string) $last : implode( ', ', $out ) . ' ' . __( 'and', 'cleo-by-regenai' ) . ' ' . $last;
	}

	/**
	 * The line under the SEO switch: who owns the fields, or why CLEO will not
	 * change them.
	 *
	 * @param array $feature seo_feature() output.
	 */
	public static function seo_status( array $feature ): string {
		// A plugin or theme printing only some fields is not an owner: CLEO keeps the rest (Cleo_SEO_Neighbours).
		$partial = Cleo_SEO_Neighbours::partial();
		$found   = array_values(
			array_filter(
				$feature['integrations'],
				function ( $item ) use ( $partial ) {
					return ! in_array( $item['id'], $partial, true );
				}
			)
		);
		if ( empty( $found ) ) {
			if ( array() !== $partial ) {
				$printed = Cleo_SEO_Neighbours::printed();
				$fields  = array();
				foreach ( $partial as $id ) {
					$fields = array_merge( $fields, $printed[ $id ] );
				}
				/* translators: 1: SEO plugin or theme names, 2: the fields they print, such as "description". */
				return sprintf( __( '%1$s prints its own %2$s, so CLEO leaves that alone and stores and prints the rest itself.', 'cleo-by-regenai' ), self::names( $partial ), self::field_list( $fields ) );
			}
			return __( 'No SEO plugin detected. CLEO stores the values and prints them itself.', 'cleo-by-regenai' );
		}
		if ( 1 === count( $found ) && in_array( $found[0]['id'], Cleo_SEO_Neighbours::full(), true ) ) {
			/* translators: %s: an SEO plugin or theme name. */
			return sprintf( __( '%s prints its own title, description and canonical link, so CLEO does not change them.', 'cleo-by-regenai' ), self::owner_name( $found[0]['id'] ) );
		}
		if ( count( $found ) > 1 ) {
			$names = array_map(
				function ( $owner ) {
					return self::owner_name( $owner['id'] );
				},
				$found
			);
			$last  = array_pop( $names );
			if ( 1 === count( $names ) ) {
				/* translators: 1: an SEO plugin name, 2: another SEO plugin name. */
				return sprintf( __( '%1$s and %2$s are both active. CLEO will not change SEO fields until only one is.', 'cleo-by-regenai' ), $names[0], $last );
			}
			/* translators: 1: SEO plugin names, comma separated, 2: the last SEO plugin name. */
			return sprintf( __( '%1$s and %2$s are all active. CLEO will not change SEO fields until only one is.', 'cleo-by-regenai' ), implode( ', ', $names ), $last );
		}
		$name  = self::owner_name( $found[0]['id'] );
		$named = trim( $name . ' ' . (string) $found[0]['version'] );
		$owners = Cleo_SEO_Service::$owners;
		$state  = $owners::state( (string) $found[0]['id'], $found[0]['version'] );
		if ( 'refused' === $state ) {
			/* translators: %s: SEO plugin name and version. */
			return sprintf( __( 'CLEO has paused SEO field changes through %s while it fixes a problem with this version.', 'cleo-by-regenai' ), $named );
		}
		if ( 'untested' === $state ) {
			/* translators: %s: SEO plugin name and version. */
			return sprintf( __( '%s has not been tested with CLEO yet.', 'cleo-by-regenai' ), $named );
		}
		if ( 'api_missing' === $state ) {
			/* translators: %s: SEO plugin name and version. */
			return sprintf( __( '%s has changed in a way CLEO cannot write through yet.', 'cleo-by-regenai' ), $named );
		}
		if ( 'seopress' === $found[0]['id'] && 'unsupported_api' === $feature['reason'] ) {
			return __( 'SEOPress titles are switched off in SEOPress.', 'cleo-by-regenai' );
		}
		/* translators: 1: SEO plugin name and version, 2: SEO plugin name. */
		return sprintf( __( '%1$s detected. CLEO writes into %2$s\'s own fields, and %2$s prints them.', 'cleo-by-regenai' ), $named, $name );
	}

	/** Plain words for one row of the supported matrix. */
	private static function fields_text( array $fields ): string {
		$words = array(
			'title'       => __( 'title', 'cleo-by-regenai' ),
			'description' => __( 'description', 'cleo-by-regenai' ),
			'canonical'   => __( 'canonical link', 'cleo-by-regenai' ),
		);
		$out   = array();
		foreach ( $fields as $field ) {
			$out[] = isset( $words[ $field ] ) ? $words[ $field ] : $field;
		}
		return $out ? ucfirst( implode( ', ', $out ) ) : __( 'None', 'cleo-by-regenai' );
	}

	/**
	 * The hosts box: one hostname per line, trimmed, lowercased, de-duplicated.
	 *
	 * @param string $text Unslashed textarea input.
	 * @return array{hosts:string[],invalid:int,dropped:bool}
	 */
	private static function parse_hosts( string $text ): array {
		$hosts   = array();
		$invalid = 0;
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$line = strtolower( trim( $line ) );
			if ( '' === $line ) {
				continue;
			}
			if ( strlen( $line ) > 253 || 1 !== preg_match( self::HOSTNAME_PATTERN, $line ) ) {
				++$invalid;
				continue;
			}
			$hosts[ $line ] = true;
		}
		$hosts = array_keys( $hosts );
		return array(
			'hosts'   => array_slice( $hosts, 0, self::MAX_CANONICAL_HOSTS ),
			'invalid' => $invalid,
			'dropped' => count( $hosts ) > self::MAX_CANONICAL_HOSTS,
		);
	}

	/**
	 * Saves the canonical-host allowlist. Returns a notice, or an empty string
	 * when nothing was submitted or the request is not allowed. Only this form
	 * writes the option.
	 */
	public static function handle_seo_hosts_post(): string {
		if ( empty( $_POST['cleo_seo_hosts_submit'] ) || ! current_user_can( self::CAPABILITY ) ) {
			return '';
		}
		if ( ! isset( $_POST['cleo_seo_hosts_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['cleo_seo_hosts_nonce'] ) ), self::NONCE_SEO_HOSTS ) ) {
			return '';
		}
		// Each line is validated against HOSTNAME_PATTERN below; nothing else is kept.
		$text   = isset( $_POST['cleo_seo_canonical_hosts'] ) && is_string( $_POST['cleo_seo_canonical_hosts'] ) ? wp_unslash( $_POST['cleo_seo_canonical_hosts'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$parsed = self::parse_hosts( $text );
		$option = Cleo_SEO_Service::OPTION_CANONICAL_HOSTS;
		if ( false === get_option( $option, false ) ) {
			add_option( $option, $parsed['hosts'], '', 'no' );
		} else {
			update_option( $option, $parsed['hosts'], false );
		}
		$notice = __( 'Canonical link hosts saved.', 'cleo-by-regenai' );
		if ( $parsed['invalid'] > 0 ) {
			$notice .= ' ' . sprintf(
				/* translators: %d: number of lines. */
				_n( '%d line was not a hostname and was left out.', '%d lines were not hostnames and were left out.', $parsed['invalid'], 'cleo-by-regenai' ),
				$parsed['invalid']
			);
		}
		if ( $parsed['dropped'] ) {
			/* translators: %d: the most hosts kept. */
			$notice .= ' ' . sprintf( __( 'Only the first %d were kept.', 'cleo-by-regenai' ), self::MAX_CANONICAL_HOSTS );
		}
		return $notice;
	}

	/** The export link, with its nonce. */
	private static function export_url(): string {
		return admin_url( 'admin-post.php?action=' . self::EXPORT_ACTION . '&_wpnonce=' . wp_create_nonce( self::NONCE_SEO_EXPORT ) );
	}

	/**
	 * The SEO fields panel: the detected owner, what CLEO can change through it,
	 * the canonical-host allowlist, values CLEO stored itself, and the export.
	 */
	private static function render_seo_panel() {
		$feature = self::seo_feature();
		$owner   = isset( $feature['details']['owner'] ) ? $feature['details']['owner'] : 'none';
		$matrix  = isset( $feature['details']['supported'] ) ? (array) $feature['details']['supported'] : array();
		$stored  = Cleo_SEO_Core::stored_count();
		$hosts   = get_option( Cleo_SEO_Service::OPTION_CANONICAL_HOSTS, array() );
		$hosts   = is_array( $hosts ) ? array_filter( $hosts, 'is_string' ) : array();
		$rows    = array(
			'post' => __( 'Posts and pages', 'cleo-by-regenai' ),
			'term' => __( 'Categories and tags', 'cleo-by-regenai' ),
			'home' => __( 'Home page', 'cleo-by-regenai' ),
		);
		?>
		<div id="cleo-seo-fields">
			<h2><?php esc_html_e( 'SEO fields', 'cleo-by-regenai' ); ?></h2>
			<p><strong><?php esc_html_e( 'SEO plugin:', 'cleo-by-regenai' ); ?></strong> <?php echo esc_html( self::seo_status( $feature ) ); ?></p>
			<?php if ( $matrix ) : ?>
				<table class="widefat striped" style="max-width:720px">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Where', 'cleo-by-regenai' ); ?></th>
							<th><?php esc_html_e( 'What CLEO can change', 'cleo-by-regenai' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $kind => $label ) : ?>
							<tr>
								<td><?php echo esc_html( $label ); ?></td>
								<td><?php echo esc_html( self::fields_text( isset( $matrix[ $kind ] ) ? (array) $matrix[ $kind ] : array() ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php if ( 'none' === $owner ) : ?>
				<p class="description"><?php esc_html_e( 'With no SEO plugin active, CLEO prints these values itself, and only while this plugin is active.', 'cleo-by-regenai' ); ?></p>
			<?php elseif ( $stored > 0 ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of stored values. */
							_n(
								'CLEO still holds %d SEO value it stored itself while no SEO plugin was active. It is not printed while an SEO plugin is active.',
								'CLEO still holds %d SEO values it stored itself while no SEO plugin was active. They are not printed while an SEO plugin is active.',
								$stored,
								'cleo-by-regenai'
							),
							$stored
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( 'none' === $owner || $stored > 0 ) : ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'Deleting the CLEO plugin removes the SEO values CLEO stores itself. Export them first if you may want them later. Deactivating the plugin keeps them.', 'cleo-by-regenai' ); ?></p>
				</div>
			<?php endif; ?>
			<p><a class="button button-secondary" href="<?php echo esc_url( self::export_url() ); ?>"><?php esc_html_e( 'Export JSON', 'cleo-by-regenai' ); ?></a></p>

			<form method="post">
				<?php wp_nonce_field( self::NONCE_SEO_HOSTS, 'cleo_seo_hosts_nonce' ); ?>
				<h3><label for="cleo_seo_canonical_hosts"><?php esc_html_e( 'Other sites a canonical link may point to', 'cleo-by-regenai' ); ?></label></h3>
				<p class="description"><?php esc_html_e( 'One hostname per line, for example shop.example.com. CLEO may always point a canonical link at this site. Leave the box empty to allow nothing else.', 'cleo-by-regenai' ); ?></p>
				<textarea name="cleo_seo_canonical_hosts" id="cleo_seo_canonical_hosts" rows="5" class="large-text code"><?php echo esc_textarea( implode( "\n", $hosts ) ); ?></textarea>
				<?php submit_button( __( 'Save canonical link hosts', 'cleo-by-regenai' ), 'secondary', 'cleo_seo_hosts_submit' ); ?>
			</form>
		</div>
		<?php
	}

	/** manage_options and the export nonce. */
	public static function export_allowed(): bool {
		if ( ! current_user_can( self::CAPABILITY ) || ! isset( $_GET['_wpnonce'] ) ) {
			return false;
		}
		return (bool) wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), self::NONCE_SEO_EXPORT );
	}

	/** The export as JSON. Empty groups are objects, never lists. */
	public static function export_body(): string {
		$data = Cleo_SEO_Core::export();
		return (string) wp_json_encode(
			array(
				'post' => (object) $data['post'],
				'term' => (object) $data['term'],
				'home' => (object) $data['home'],
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
		);
	}

	/** admin-post handler: streams the export as a download. */
	public static function handle_seo_export() {
		if ( ! self::export_allowed() ) {
			wp_die( esc_html__( 'You are not allowed to export these values.', 'cleo-by-regenai' ), '', array( 'response' => 403 ) );
		}
		$body = self::export_body();
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cleo-seo-fields-' . (int) get_current_blog_id() . '-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON download, not HTML.
		exit;
	}

	private static function handle_post( $store, $config ) {
		if ( empty( $_POST['cleo_submit'] ) ) {
			return '';
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return '';
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			return '';
		}

		$key = isset( $_POST['cleo_secret_key'] )
			? sanitize_text_field( wp_unslash( $_POST['cleo_secret_key'] ) )
			: '';
		// The field is never filled in with the saved key (it would sit in the
		// page's HTML), so an empty field keeps it. Removing it is a separate,
		// explicit tick.
		// A value that is not a CLEO key is refused rather than saved: most
		// likely a password manager filled the empty field with the admin's
		// WordPress password, which would otherwise be sent to CLEO as the key.
		$key_error = '';
		if ( ! empty( $_POST['cleo_remove_key'] ) ) {
			$key = '';
		} elseif ( '' === $key ) {
			$key = (string) $store->get( Cleo_Config::OPTION_KEY, '' );
		} elseif ( 0 !== strpos( $key, Cleo_Config::KEY_PREFIX ) ) {
			$key       = (string) $store->get( Cleo_Config::OPTION_KEY, '' );
			$key_error = __( 'That is not a CLEO site key (they start with cleo_sk_), so the previous key was kept.', 'cleo-by-regenai' );
		}

		/*
		 * Drop the cached config whenever the key changes, and especially when
		 * it is cleared.
		 *
		 * Without this, emptying the key stopped capture but left the cached
		 * provisioning response in place — so the third-party <script> kept
		 * loading on every page view, for every visitor, indefinitely. The site
		 * owner's one available "off switch" silently did not turn off the part
		 * that is visible to their visitors, while the readme promised it did.
		 *
		 * It matters for a key SWAP too: the old config carries the old site's
		 * snippet, which would keep reporting to the previous account until the
		 * next successful poll.
		 */
		if ( $store->get( Cleo_Config::OPTION_KEY, '' ) !== $key ) {
			$store->delete( Cleo_Config::OPTION_CONFIG );
			$store->delete( Cleo_Config::OPTION_FETCHED );
			$store->set( 'cleo_coverage', array() );
		}

		$store->set( Cleo_Config::OPTION_KEY, $key );
		// Start or stop the scheduled task now rather than on the next request.
		Cleo_Lifecycle::sync_schedule( '' !== $key );

		// Checkboxes: an unticked one is simply absent from the post.
		$switches = array();
		foreach ( self::switch_fields() as $name => $field ) {
			$switches[ $name ] = isset( $_POST[ $field ] ) ? 1 : 0;
		}
		$store->set( Cleo_Config::OPTION_SWITCHES, $switches, true );
		// The page cache switch reaches WP Rocket's files now, not on the
		// next page load.
		if ( function_exists( 'cleo_cache_sync' ) ) {
			cleo_safely( 'cleo_cache_sync' );
		}

		// llms.txt is a Spec 1 feature switch, so it lives in cleo_wp_features
		// and only this form writes it.
		$llms_was_on = cleo_llms_switch_on();
		$llms_now_on = isset( $_POST['cleo_llms_txt'] );
		Cleo_Capabilities::write_switches( $store, array( Cleo_Llms::FEATURE => $llms_now_on ) );
		Cleo_Llms::on_switch_change( $store, $llms_was_on, $llms_now_on );
		// Markdown copies are built on request and store nothing, so the switch is all there is.
		Cleo_Capabilities::write_switches( $store, array( Cleo_Markdown::FEATURE => isset( $_POST['cleo_markdown_pages'] ) ) );

		$base_error = '';
		if ( isset( $_POST['cleo_api_base'] ) ) {
			$base = esc_url_raw( wp_unslash( $_POST['cleo_api_base'] ) );
			// The secret key is sent as a header on every batch, so an http
			// endpoint would put it on the wire in clear text. Rejected here
			// with a visible message rather than silently corrected, so an
			// admin who typed the wrong scheme finds out.
			if ( '' !== $base && 0 !== stripos( $base, 'https://' ) ) {
				$base_error = __( 'The Cleo endpoint must start with https:// — the previous value was kept.', 'cleo-by-regenai' );
			} else {
				$store->set( Cleo_Config::OPTION_BASE, $base );
			}
		}

		// Clear the sticky auth failure so a corrected key is retried at once
		// rather than after the circuit's cooldown.
		$store->set( 'cleo_auth_failed', 0 );
		$store->set( Cleo_Sender::STATE_OPTION, array() );
		$store->delete( Cleo_Config::OPTION_ATTEMPT );

		$refreshed = $config->refresh();
		if ( '' === $key ) {
			$message = __( 'Saved. No site key is set, so the plugin sends nothing.', 'cleo-by-regenai' );
		} else {
			$message = $refreshed
				? __( 'Connected. Settings saved.', 'cleo-by-regenai' )
				: __( 'Saved, but Cleo could not be reached. Check the key and try again.', 'cleo-by-regenai' );
		}

		// Collect CLEO's llms.txt now rather than on the next scheduled task,
		// so turning the switch on takes effect straight away.
		if ( $refreshed && $llms_now_on ) {
			cleo_llms_sync();
		}
		cleo_llms_mark_rules();

		return trim( $message . ' ' . $key_error . ' ' . $base_error );
	}

	/** The Coverage row's text for the stored coverage state. */
	public static function coverage_text( $coverage ) {
		$state = is_array( $coverage ) && ! empty( $coverage['coverage'] ) ? $coverage['coverage'] : 'unknown';
		if ( 'full' === $state ) {
			return __( 'Full: every AI crawler visit reaches CLEO.', 'cleo-by-regenai' );
		}
		if ( 'partial' === $state ) {
			return __( 'Partial: your page cache serves some AI crawler visits before WordPress runs, so they cannot be counted. Figures are a lower bound.', 'cleo-by-regenai' );
		}
		return __( 'Not yet determined.', 'cleo-by-regenai' );
	}

	/**
	 * Where a cache keeps its own "do not cache these user agents" setting,
	 * for the caches where that setting also stops serving cached pages
	 * (Cleo_Cache::SELF_EXCLUDING); '' for any other layer.
	 */
	public static function cache_setting_path( $layer ) {
		switch ( $layer ) {
			case 'litespeed':
				return __( 'LiteSpeed Cache, Cache, Excludes, Do Not Cache User Agents', 'cleo-by-regenai' );
			case 'w3-total-cache':
				return __( 'Performance, Page Cache, Advanced, Rejected user agents', 'cleo-by-regenai' );
		}
		return '';
	}

	/**
	 * How to reach full coverage when the cache only takes its admin's word.
	 * Shown while coverage is partial; CLEO reads that setting and reports full
	 * once it skips every crawler listed.
	 */
	private static function render_cache_help( $coverage, $config ) {
		if ( ! is_array( $coverage ) || empty( $coverage['coverage'] ) || 'partial' !== $coverage['coverage'] ) {
			return;
		}
		$layer = isset( $coverage['layer'] ) ? (string) $coverage['layer'] : '';
		$path  = self::cache_setting_path( $layer );
		if ( '' === $path ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Count every AI crawler visit', 'cleo-by-regenai' ); ?></h2>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: where the setting is, for example "LiteSpeed Cache, Cache, Excludes, Do Not Cache User Agents" */
					__( 'Your cache plugin serves cached pages before WordPress runs, and only you can change that. To count every visit, add these names, one per line, under %s. CLEO checks that setting and shows full coverage once every name is there.', 'cleo-by-regenai' ),
					$path
				)
			);
			?>
		</p>
		<textarea id="cleo_cache_agents" rows="8" class="large-text code" readonly><?php echo esc_textarea( implode( "\n", $config->cache_bypass_agents() ) ); ?></textarea>
		<?php
	}

	/** The tab links; the active one carries nav-tab-active. */
	private static function render_tabs( $active ) {
		$tabs = array(
			'settings' => array( __( 'Settings', 'cleo-by-regenai' ), admin_url( 'options-general.php?page=' . self::PAGE_SLUG ) ),
			'changes'  => array( __( 'CLEO changes', 'cleo-by-regenai' ), Cleo_Changes_Screen::url() ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $tab ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( $tab[1] ),
				$key === $active ? ' nav-tab-active' : '',
				esc_html( $tab[0] )
			);
		}
		echo '</nav>';
	}

	/** The llms.txt switch and what the site serves at /llms.txt right now. */
	private static function render_llms_section( $store ) {
		$switch_on = cleo_llms_switch_on();
		$copy      = $store->get( Cleo_Llms::OPTION_COPY, null );
		$copy      = is_array( $copy ) ? $copy : null;
		$owner     = $switch_on ? Cleo_Llms::owner( Cleo_Llms::detect_env() ) : 'none';
		$status    = Cleo_Llms::status_line(
			$switch_on,
			$copy,
			$owner,
			function ( $timestamp ) {
				return date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
			}
		);
		?>
		<h2><?php esc_html_e( 'llms.txt', 'cleo-by-regenai' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'llms.txt', 'cleo-by-regenai' ); ?></th>
				<td>
					<label for="cleo_llms_txt">
						<input name="cleo_llms_txt" id="cleo_llms_txt" type="checkbox" value="1" <?php checked( $switch_on ); ?> />
						<?php esc_html_e( 'Serve llms.txt and llms-full.txt from CLEO', 'cleo-by-regenai' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Answers /llms.txt and /llms-full.txt with the text you publish in CLEO. No file is written. While this is on, the plugin collects new versions from CLEO every 15 minutes.', 'cleo-by-regenai' ); ?>
					</p>
					<p class="description"><strong><?php esc_html_e( 'Status:', 'cleo-by-regenai' ); ?></strong> <?php echo esc_html( $status ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/** The Markdown copies switch and whether copies are served right now. */
	private static function render_markdown_section() {
		$switch_on = cleo_markdown_switch_on();
		$status    = Cleo_Markdown::status_line( $switch_on, $switch_on ? cleo_markdown_state() : 'none' );
		?>
		<h2><?php esc_html_e( 'Markdown copies for AI agents', 'cleo-by-regenai' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Markdown copies', 'cleo-by-regenai' ); ?></th>
				<td>
					<label for="cleo_markdown_pages">
						<input name="cleo_markdown_pages" id="cleo_markdown_pages" type="checkbox" value="1" <?php checked( $switch_on ); ?> />
						<?php esc_html_e( 'Serve a Markdown copy of each published post and page', 'cleo-by-regenai' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Gives each published post and page a copy at its own address with .md on the end (for example /about.md, or /index.md for a static front page), named in the page\'s head so AI agents can find it. Made on your site from the page content; nothing is sent anywhere. Drafts, private and password-protected pages, pages hidden from search engines, pages whose canonical points elsewhere and your posts page never get one. Neither does a page a visitor is not shown, such as one behind a coming-soon or members-only screen.', 'cleo-by-regenai' ); ?>
					</p>
					<p class="description"><strong><?php esc_html_e( 'Status:', 'cleo-by-regenai' ); ?></strong> <?php echo esc_html( $status ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	public static function render() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects a tab only.
		if ( 'changes' === $tab ) {
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Cleo', 'cleo-by-regenai' ); ?></h1>
				<?php self::render_tabs( 'changes' ); ?>
				<?php Cleo_Changes_Screen::render(); ?>
			</div>
			<?php
			return;
		}
		$store    = cleo_store();
		$config   = cleo_config();
		$message  = self::process_post();
		$coverage = $store->get( 'cleo_coverage', array() );
		$state    = $store->get( Cleo_Sender::STATE_OPTION, array() );
		$queue    = cleo_queue();

		$last_ok = ! empty( $state['last_ok'] )
			? human_time_diff( (int) $state['last_ok'] ) . __( ' ago', 'cleo-by-regenai' )
			: __( 'never', 'cleo-by-regenai' );

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Cleo', 'cleo-by-regenai' ); ?></h1>
			<?php self::render_tabs( 'settings' ); ?>

			<?php if ( $message ) : ?>
				<div class="notice notice-info"><p><?php echo esc_html( $message ); ?></p></div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( self::NONCE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="cleo_secret_key"><?php esc_html_e( 'Site key', 'cleo-by-regenai' ); ?></label>
						</th>
						<td>
							<?php // The saved key is never printed into the page; an empty field keeps it. ?>
							<input name="cleo_secret_key" id="cleo_secret_key" type="password"
								class="regular-text" autocomplete="new-password" value=""
								data-1p-ignore="true" data-lpignore="true" data-bwignore="true" data-form-type="other"
								placeholder="<?php echo $config->is_ready() ? esc_attr__( 'Saved. Paste a new key to replace it.', 'cleo-by-regenai' ) : ''; ?>" />
							<p class="description">
								<?php esc_html_e( 'Copy this from your Cleo dashboard. It is the only thing you need to enter.', 'cleo-by-regenai' ); ?>
							</p>
							<?php if ( $config->is_ready() ) : ?>
								<p>
									<label for="cleo_remove_key">
										<input name="cleo_remove_key" id="cleo_remove_key" type="checkbox" value="1" />
										<?php esc_html_e( 'Remove the key. The plugin stops sending anything and stops its scheduled task.', 'cleo-by-regenai' ); ?>
									</label>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="cleo_api_base"><?php esc_html_e( 'Cleo endpoint', 'cleo-by-regenai' ); ?></label>
						</th>
						<td>
							<input name="cleo_api_base" id="cleo_api_base" type="url" class="regular-text"
								value="<?php echo esc_attr( $config->api_base() ); ?>" />
							<p class="description">
								<?php esc_html_e( 'Leave as-is unless Cleo support asks you to change it.', 'cleo-by-regenai' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'On your pages', 'cleo-by-regenai' ); ?></h2>
				<p>
					<?php esc_html_e( 'What the CLEO visitor tag may do on this site. A switch turned off here stays off, whatever your CLEO account says.', 'cleo-by-regenai' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<?php
					self::render_switch(
						'cleo_visitor_tag',
						__( 'Visitor tracking', 'cleo-by-regenai' ),
						__( 'Load the CLEO visitor tag', 'cleo-by-regenai' ),
						__( 'Records page views for your CLEO Leads dashboard and shows CLEO forms. Form capture and Leadpipe need it.', 'cleo-by-regenai' ),
						$config->visitor_tag_on(),
						$config->switch_status( 'visitor_tag' )
					);
					self::render_switch(
						'cleo_form_capture',
						__( 'Form capture', 'cleo-by-regenai' ),
						__( 'Capture leads from the forms already on this site', 'cleo-by-regenai' ),
						__( 'Sends CLEO a copy of what visitors submit through your existing forms. Password, card, hidden and file fields are never read.', 'cleo-by-regenai' ),
						$config->form_capture_on(),
						$config->switch_status( 'form_capture' )
					);
					self::render_switch(
						'cleo_leadpipe',
						__( 'Leadpipe', 'cleo-by-regenai' ),
						__( 'Let the visitor tag load Leadpipe (Lead Profile)', 'cleo-by-regenai' ),
						__( 'Leadpipe is a third-party service, operated by Leadpipe LLC, that identifies the people behind US visits for CLEO Lead Profile. Its script runs in your visitors\' browsers and may set its own cookies. Off unless you turn it on.', 'cleo-by-regenai' ),
						$config->leadpipe_on(),
						$config->switch_status( 'lead_profile' )
					);
					?>
				</table>

				<h2><?php esc_html_e( 'AI crawlers and your page cache', 'cleo-by-regenai' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::render_switch(
						'cleo_cache_bypass',
						__( 'Page cache', 'cleo-by-regenai' ),
						__( 'Let AI crawlers skip WP Rocket\'s cache so their visits are counted', 'cleo-by-regenai' ),
						__( 'On by default. A visit that names an AI crawler is rendered by WordPress instead of served from the cache, and anyone can send those names. If such requests load your server, turn this off: CLEO then cannot count AI crawler visits to cached pages, and coverage shows partial.', 'cleo-by-regenai' ),
						$config->cache_bypass_on(),
						null
					);
					?>
				</table>

				<?php self::render_llms_section( $store ); ?>

				<?php self::render_markdown_section(); ?>

				<?php submit_button( __( 'Save and connect', 'cleo-by-regenai' ), 'primary', 'cleo_submit' ); ?>
			</form>

			<?php self::render_helpers_panel( $store ); ?>

			<?php self::render_site_settings_panel( $store ); ?>

			<?php self::render_seo_panel(); ?>

			<?php self::render_connection_panel(); ?>

			<h2><?php esc_html_e( 'Status', 'cleo-by-regenai' ); ?></h2>
			<table class="widefat striped" style="max-width:720px">
				<tbody>
					<tr>
						<td><?php esc_html_e( 'AI crawler tracking', 'cleo-by-regenai' ); ?></td>
						<td><?php echo $config->tracking_enabled() ? esc_html__( 'Active', 'cleo-by-regenai' ) : esc_html__( 'Not active', 'cleo-by-regenai' ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Last successful send', 'cleo-by-regenai' ); ?></td>
						<td><?php echo esc_html( $last_ok ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Waiting to send', 'cleo-by-regenai' ); ?></td>
						<td><?php echo esc_html( (string) $queue->count() ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Page cache detected', 'cleo-by-regenai' ); ?></td>
						<td>
							<?php
							$layer = ! empty( $coverage['layer'] ) ? $coverage['layer'] : __( 'none', 'cleo-by-regenai' );
							if ( ! empty( $coverage['layer'] ) && isset( $coverage['page_cache'] ) && false === $coverage['page_cache'] ) {
								/* translators: %s: the cache plugin's short name, for example "litespeed" */
								$layer = sprintf( __( '%s (page caching is off)', 'cleo-by-regenai' ), $layer );
							}
							echo esc_html( $layer );
							?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Coverage', 'cleo-by-regenai' ); ?></td>
						<td><?php echo esc_html( self::coverage_text( $coverage ) ); ?></td>
					</tr>
				</tbody>
			</table>

			<?php self::render_cache_help( $coverage, $config ); ?>

			<h2><?php esc_html_e( 'Notes', 'cleo-by-regenai' ); ?></h2>
			<p>
				<?php
				esc_html_e(
					'With WP Rocket, CLEO asks it to skip its cache for AI crawlers, so their visits reach WordPress and can be counted. Your server then renders those pages instead of serving a cached file. AI crawler traffic is small next to search engines, so the extra load is usually negligible. Deactivating CLEO takes the exclusion out again.',
					'cleo-by-regenai'
				);
				?>
			</p>
			<p>
				<?php
				esc_html_e(
					'On a quiet site WordPress may not run scheduled tasks often, so data can arrive late. If that matters, ask your host to set DISABLE_WP_CRON to true and run wp-cron.php from a real system cron every minute.',
					'cleo-by-regenai'
				);
				?>
			</p>
		</div>
		<?php
	}
}
