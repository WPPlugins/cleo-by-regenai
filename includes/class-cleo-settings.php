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
	const CAPABILITY = 'manage_options';

	public static function register() {
		add_options_page(
			__( 'Cleo', 'cleo-by-regenai' ),
			__( 'Cleo', 'cleo-by-regenai' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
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
	 * One switch row. $description is escaped here; pass plain text.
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
				<p class="description"><strong><?php esc_html_e( 'Status:', 'cleo-by-regenai' ); ?></strong> <?php echo esc_html( self::status_text( $status ) ); ?></p>
			</td>
		</tr>
		<?php
	}

	/** Plain words for a security plugin that is known to switch Application Passwords off. */
	private static function security_hint( $plugin ) {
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

	/** Plain words for a Cleo_Connection::blockers() code. */
	private static function blocker_text( $code ) {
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
			<p class="description">
				<?php esc_html_e( 'Disconnect opens that user\'s profile, where WordPress\'s Revoke button removes the Application Password. WordPress keeps the Application Password after the plugin is deactivated or deleted, so use Revoke (Users → Profile → Application Passwords) if you stop using CLEO.', 'cleo-by-regenai' ); ?>
			</p>

			<?php if ( ! empty( $blockers ) ) : ?>
				<div class="notice notice-warning inline">
					<?php foreach ( $blockers as $code ) : ?>
						<p><?php echo esc_html( self::blocker_text( $code ) ); ?></p>
					<?php endforeach; ?>
					<?php foreach ( Cleo_Connection::detect_security_plugins() as $plugin ) : ?>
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

	/** The Remote helpers form: four local switches, all off until an administrator turns them on. */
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
					<?php $status = self::helper_status( Cleo_Capabilities::feature( $key, $switches[ $key ] ), $row['none'] ); ?>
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

		// Checkboxes: an unticked one is simply absent from the post.
		$switches = array();
		foreach ( self::switch_fields() as $name => $field ) {
			$switches[ $name ] = isset( $_POST[ $field ] ) ? 1 : 0;
		}
		$store->set( Cleo_Config::OPTION_SWITCHES, $switches, true );

		// llms.txt is a Spec 1 feature switch, so it lives in cleo_wp_features
		// and only this form writes it.
		$llms_was_on = cleo_llms_switch_on();
		$llms_now_on = isset( $_POST['cleo_llms_txt'] );
		Cleo_Capabilities::write_switches( $store, array( Cleo_Llms::FEATURE => $llms_now_on ) );
		Cleo_Llms::on_switch_change( $store, $llms_was_on, $llms_now_on );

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

		$refreshed = $config->refresh();
		$message   = $refreshed
			? __( 'Connected. Settings saved.', 'cleo-by-regenai' )
			: __( 'Saved, but Cleo could not be reached. Check the key and try again.', 'cleo-by-regenai' );

		// Collect CLEO's llms.txt now rather than on the next scheduled task,
		// so turning the switch on takes effect straight away.
		if ( $refreshed && $llms_now_on ) {
			cleo_llms_sync();
		}
		cleo_llms_mark_rules();

		return '' !== $base_error ? $message . ' ' . $base_error : $message;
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
		$message  = self::handle_post( $store, $config );
		if ( '' === $message ) {
			$message = self::handle_helpers_post( $store );
		}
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
							<input name="cleo_secret_key" id="cleo_secret_key" type="password"
								class="regular-text" autocomplete="off"
								value="<?php echo esc_attr( $config->secret_key() ); ?>" />
							<p class="description">
								<?php esc_html_e( 'Copy this from your Cleo dashboard. It is the only thing you need to enter.', 'cleo-by-regenai' ); ?>
							</p>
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

				<?php self::render_llms_section( $store ); ?>

				<?php submit_button( __( 'Save and connect', 'cleo-by-regenai' ), 'primary', 'cleo_submit' ); ?>
			</form>

			<?php self::render_helpers_panel( $store ); ?>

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
							echo esc_html( $layer );
							?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Coverage', 'cleo-by-regenai' ); ?></td>
						<td>
							<?php
							$state_value = ! empty( $coverage['coverage'] ) ? $coverage['coverage'] : 'unknown';
							if ( 'full' === $state_value ) {
								esc_html_e( 'Full — every crawler visit reaches Cleo.', 'cleo-by-regenai' );
							} elseif ( 'partial' === $state_value ) {
								esc_html_e(
									'Partial — your host serves cached pages before WordPress runs, so some crawler visits cannot be counted. Figures are a lower bound.',
									'cleo-by-regenai'
								);
							} else {
								esc_html_e( 'Not yet determined.', 'cleo-by-regenai' );
							}
							?>
						</td>
					</tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Notes', 'cleo-by-regenai' ); ?></h2>
			<p>
				<?php
				esc_html_e(
					'Cleo asks your caching plugin not to serve AI crawlers from cache, so their visits reach WordPress and can be counted. This means your server renders those pages instead of serving a cached file. AI crawler traffic is small next to search engines, so the extra load is usually negligible.',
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
