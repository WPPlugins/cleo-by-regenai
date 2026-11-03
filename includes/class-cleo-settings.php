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

		$message = $config->refresh()
			? __( 'Connected. Settings saved.', 'cleo-by-regenai' )
			: __( 'Saved, but Cleo could not be reached. Check the key and try again.', 'cleo-by-regenai' );

		return '' !== $base_error ? $message . ' ' . $base_error : $message;
	}

	public static function render() {
		$store    = cleo_store();
		$config   = cleo_config();
		$message  = self::handle_post( $store, $config );
		$coverage = $store->get( 'cleo_coverage', array() );
		$state    = $store->get( Cleo_Sender::STATE_OPTION, array() );
		$queue    = cleo_queue();

		$last_ok = ! empty( $state['last_ok'] )
			? human_time_diff( (int) $state['last_ok'] ) . __( ' ago', 'cleo-by-regenai' )
			: __( 'never', 'cleo-by-regenai' );

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Cleo', 'cleo-by-regenai' ); ?></h1>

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
				<?php submit_button( __( 'Save and connect', 'cleo-by-regenai' ), 'primary', 'cleo_submit' ); ?>
			</form>

			<h2><?php esc_html_e( 'Status', 'cleo-by-regenai' ); ?></h2>
			<table class="widefat striped" style="max-width:720px">
				<tbody>
					<tr>
						<td><?php esc_html_e( 'AI crawler tracking', 'cleo-by-regenai' ); ?></td>
						<td><?php echo $config->tracking_enabled() ? esc_html__( 'Active', 'cleo-by-regenai' ) : esc_html__( 'Not active', 'cleo-by-regenai' ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Visitor tag', 'cleo-by-regenai' ); ?></td>
						<td><?php echo '' !== $config->snippet() ? esc_html__( 'Installed automatically', 'cleo-by-regenai' ) : esc_html__( 'Not in use for this site', 'cleo-by-regenai' ); ?></td>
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
