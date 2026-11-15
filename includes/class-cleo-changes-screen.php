<?php
/**
 * The "CLEO changes" tab: every change CLEO has made through the remote
 * helpers, with undo.
 *
 * Reading and undoing work with the feature switches off, so an administrator
 * can always see and reverse what CLEO did. Both actions are plain form posts
 * (no JavaScript) behind manage_options and a nonce. Notices are fixed words
 * chosen by error code, never the error's own text.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Changes_Screen {

	const PER_PAGE   = 50;
	const CAPABILITY = 'manage_options';
	const NONCE_CLEAR = 'cleo_clear_changes';

	/** Features whose receipts can never be reversed. */
	const NOT_UNDOABLE = array( 'cache_purge' );

	/** The tab's address. */
	public static function url( int $page = 1 ): string {
		$url = admin_url( 'options-general.php?page=' . Cleo_Settings::PAGE_SLUG . '&tab=changes' );
		return $page > 1 ? $url . '&paged=' . $page : $url;
	}

	/**
	 * Run a submitted undo or clear, then draw the tab.
	 */
	public static function render(): void {
		$notice  = self::handle_post();
		$confirm = '' === $notice && ! empty( $_POST['cleo_clear_start'] ) && current_user_can( self::CAPABILITY ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only shows a confirmation; the clear itself checks its nonce.
		$page    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page number only.
		$log     = Cleo_Change_Log::list( $page, self::PER_PAGE );
		?>
		<div id="cleo-changes">
			<p><?php esc_html_e( 'Every change CLEO has made to this site through the remote helpers. Most can be undone here, even when the helper is switched off.', 'cleo-by-regenai' ); ?></p>

			<?php if ( '' !== $notice ) : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>

			<?php if ( $confirm ) : ?>
				<div class="notice notice-warning inline">
					<form method="post">
						<?php wp_nonce_field( self::NONCE_CLEAR, 'cleo_clear_nonce' ); ?>
						<p><?php esc_html_e( 'Clear the before and after details of every change? You will not be able to undo any of them afterwards. CLEO keeps only what it needs to avoid repeating a change.', 'cleo-by-regenai' ); ?></p>
						<p>
							<?php submit_button( __( 'Yes, clear history', 'cleo-by-regenai' ), 'primary', 'cleo_clear_confirm', false ); ?>
							<a class="button button-secondary" href="<?php echo esc_url( self::url( $page ) ); ?>"><?php esc_html_e( 'Cancel', 'cleo-by-regenai' ); ?></a>
						</p>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( empty( $log['items'] ) ) : ?>
				<p><?php esc_html_e( 'CLEO has not changed anything on this site yet.', 'cleo-by-regenai' ); ?></p>
			<?php else : ?>
				<?php self::render_pagination( $page, (int) $log['total'] ); ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'When', 'cleo-by-regenai' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What', 'cleo-by-regenai' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Object', 'cleo-by-regenai' ); ?></th>
							<th scope="col"><?php esc_html_e( 'By', 'cleo-by-regenai' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Before', 'cleo-by-regenai' ); ?></th>
							<th scope="col"><?php esc_html_e( 'After', 'cleo-by-regenai' ); ?></th>
							<th scope="col"><?php esc_html_e( 'State', 'cleo-by-regenai' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Action', 'cleo-by-regenai' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $log['items'] as $item ) : ?>
							<?php self::render_row( $item ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php self::render_pagination( $page, (int) $log['total'] ); ?>

				<?php if ( ! $confirm ) : ?>
					<form method="post">
						<p><?php submit_button( __( 'Clear history', 'cleo-by-regenai' ), 'secondary', 'cleo_clear_start', false ); ?></p>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handle a submitted undo or clear.
	 *
	 * @return string The notice to show, or '' when nothing valid was submitted.
	 */
	public static function handle_post(): string {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return '';
		}
		if ( ! empty( $_POST['cleo_undo_operation'] ) ) {
			return self::handle_undo();
		}
		if ( ! empty( $_POST['cleo_clear_confirm'] ) ) {
			$nonce = isset( $_POST['cleo_clear_nonce'] ) ? sanitize_key( wp_unslash( $_POST['cleo_clear_nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, self::NONCE_CLEAR ) ) {
				return '';
			}
			Cleo_Change_Log::clear_history();
			return __( 'History cleared. CLEO keeps only what it needs to avoid repeating a change.', 'cleo-by-regenai' );
		}
		return '';
	}

	private static function handle_undo(): string {
		$id = sanitize_key( wp_unslash( $_POST['cleo_undo_operation'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just below, against an action named for this id.
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id ) ) {
			return '';
		}
		$nonce = isset( $_POST['cleo_undo_nonce'] ) ? sanitize_key( wp_unslash( $_POST['cleo_undo_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'cleo_undo_' . $id ) ) {
			return '';
		}

		$result = Cleo_Change_Log::undo( $id, wp_generate_uuid4(), 'local' );
		if ( is_wp_error( $result ) ) {
			return self::undo_failure( (string) $result->get_error_code() );
		}
		if ( ! in_array( $result['state'], array( 'saved', 'unchanged' ), true ) ) {
			return __( 'The undo did not finish. Check the page in WordPress.', 'cleo-by-regenai' );
		}
		return __( 'Change undone.', 'cleo-by-regenai' );
	}

	private static function undo_failure( string $code ): string {
		switch ( $code ) {
			case 'cleo_stale_value':
				return __( 'The page has changed since CLEO edited it, so this was not undone.', 'cleo-by-regenai' );
			case 'cleo_locked':
				return __( 'Another change is in progress. Try again in a moment.', 'cleo-by-regenai' );
			case 'cleo_not_found':
				return __( 'That change could not be found.', 'cleo-by-regenai' );
			case 'cleo_unsupported':
				return __( 'This change cannot be undone.', 'cleo-by-regenai' );
		}
		return __( 'The change could not be undone. Edit it in WordPress instead.', 'cleo-by-regenai' );
	}

	// -------------------------------------------------------------------------
	// Drawing
	// -------------------------------------------------------------------------

	private static function render_pagination( int $page, int $total ): void {
		$pages = (int) ceil( $total / self::PER_PAGE );
		?>
		<div class="tablenav">
			<div class="tablenav-pages">
				<span class="displaying-num">
					<?php
					/* translators: %d: number of changes. */
					echo esc_html( sprintf( _n( '%d change', '%d changes', $total, 'cleo-by-regenai' ), $total ) );
					?>
				</span>
				<?php if ( $pages > 1 ) : ?>
					<?php if ( $page > 1 ) : ?>
						<a class="button" href="<?php echo esc_url( self::url( $page - 1 ) ); ?>"><?php esc_html_e( 'Newer', 'cleo-by-regenai' ); ?></a>
					<?php endif; ?>
					<?php if ( $page < $pages ) : ?>
						<a class="button" href="<?php echo esc_url( self::url( $page + 1 ) ); ?>"><?php esc_html_e( 'Older', 'cleo-by-regenai' ); ?></a>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * One receipt. Before and After are JSON text inside <details>, escaped
	 * whole, so nothing a change carried can become markup.
	 *
	 * @param array $item A Cleo_Change_Log::list() item.
	 */
	private static function render_row( array $item ): void {
		$id   = $item['operation_id'];
		$when = wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), (int) strtotime( $item['created_at'] ) );
		$user = get_userdata( $item['actor_user_id'] );
		?>
		<tr id="cleo-change-<?php echo esc_attr( $id ); ?>">
			<td><?php echo esc_html( $when ); ?></td>
			<td><?php echo esc_html( self::feature_label( $item ) ); ?></td>
			<td><?php echo esc_html( self::object_label( $item['target'] ) ); ?></td>
			<td><?php echo esc_html( $user ? $user->display_name : __( 'Unknown user', 'cleo-by-regenai' ) ); ?></td>
			<td><?php self::render_json( $item['before'], $item['history_cleared'] ); ?></td>
			<td><?php self::render_json( $item['after'], $item['history_cleared'] ); ?></td>
			<td><?php echo esc_html( self::state_label( $item['state'] ) ); ?></td>
			<td><?php self::render_action( $item ); ?></td>
		</tr>
		<?php
	}

	/** @param array|object $data Decoded before or after. */
	private static function render_json( $data, bool $cleared ): void {
		$data = (array) $data;
		if ( $cleared || array() === $data ) {
			echo '&mdash;';
			return;
		}
		$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		?>
		<details>
			<summary><?php esc_html_e( 'Show', 'cleo-by-regenai' ); ?></summary>
			<pre><?php echo esc_html( (string) $json ); ?></pre>
		</details>
		<?php
	}

	private static function render_action( array $item ): void {
		$id    = $item['operation_id'];
		$state = $item['state'];

		if ( 'undone' === $state ) {
			if ( ! empty( $item['undone_by'] ) ) {
				printf(
					'%s <a href="#cleo-change-%s">%s</a>',
					esc_html__( 'Undone by', 'cleo-by-regenai' ),
					esc_attr( $item['undone_by'] ),
					esc_html( substr( $item['undone_by'], 0, 8 ) )
				);
			} else {
				esc_html_e( 'Undone', 'cleo-by-regenai' );
			}
			return;
		}
		if ( ! in_array( $state, Cleo_Change_Log::UNDOABLE_STATES, true ) ) {
			echo '&mdash;';
			return;
		}
		if ( in_array( $item['feature'], self::NOT_UNDOABLE, true ) || null === Cleo_Change_Log::adapter_class( $item['feature'] ) ) {
			esc_html_e( 'Cannot be undone', 'cleo-by-regenai' );
			return;
		}
		if ( $item['history_cleared'] ) {
			esc_html_e( 'History cleared', 'cleo-by-regenai' );
			return;
		}
		if ( 'partial' === $state ) {
			echo '<p>' . esc_html__( 'Some changes did not save. Undo it, or clear history to let CLEO change this page again.', 'cleo-by-regenai' ) . '</p>';
		}
		?>
		<form method="post">
			<?php wp_nonce_field( 'cleo_undo_' . $id, 'cleo_undo_nonce' ); ?>
			<input type="hidden" name="cleo_undo_operation" value="<?php echo esc_attr( $id ); ?>" />
			<?php submit_button( __( 'Undo', 'cleo-by-regenai' ), 'secondary small', 'cleo_undo_submit', false ); ?>
		</form>
		<?php
	}

	private static function feature_label( array $item ): string {
		switch ( $item['feature'] ) {
			case 'term_description_html':
				$label = __( 'Category or tag description', 'cleo-by-regenai' );
				break;
			case 'elementor_document':
				$label = __( 'Elementor page content', 'cleo-by-regenai' );
				break;
			case 'cache_purge':
				$label = __( 'Cache purge', 'cleo-by-regenai' );
				break;
			case 'seo_fields':
				$label = __( 'SEO fields', 'cleo-by-regenai' );
				break;
			case 'robots_sitemap':
				$label = __( 'Sitemap line in robots.txt', 'cleo-by-regenai' );
				break;
			case 'xml_sitemap':
				$label = __( 'WordPress XML sitemap', 'cleo-by-regenai' );
				break;
			case 'canonical_link':
				$label = __( 'Standard canonical link', 'cleo-by-regenai' );
				break;
			case 'favicon':
				$label = __( 'Site icon link', 'cleo-by-regenai' );
				break;
			default:
				$label = $item['feature'];
		}
		return empty( $item['undo_of'] ) ? $label : sprintf(
			/* translators: %s: what was changed. */
			__( 'Undo: %s', 'cleo-by-regenai' ),
			$label
		);
	}

	/** "Category 12", "Page 42", "Home page" or "Site" from a receipt's target. */
	private static function object_label( array $target ): string {
		if ( 'home' === $target['kind'] ) {
			return __( 'Home page', 'cleo-by-regenai' );
		}
		if ( empty( $target['id'] ) ) {
			return __( 'Site', 'cleo-by-regenai' );
		}
		$noun = ! empty( $target['subtype'] ) ? $target['subtype'] : $target['kind'];
		return ucfirst( str_replace( '_', ' ', (string) $noun ) ) . ' ' . (int) $target['id'];
	}

	private static function state_label( string $state ): string {
		$labels = array(
			'saved'     => __( 'Saved', 'cleo-by-regenai' ),
			'partial'   => __( 'Partly saved', 'cleo-by-regenai' ),
			'unchanged' => __( 'No change needed', 'cleo-by-regenai' ),
			'rejected'  => __( 'Refused', 'cleo-by-regenai' ),
			'prepared'  => __( 'In progress', 'cleo-by-regenai' ),
			'undone'    => __( 'Undone', 'cleo-by-regenai' ),
		);
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}
}
