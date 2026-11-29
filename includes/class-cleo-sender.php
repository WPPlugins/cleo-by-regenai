<?php
/**
 * Ships queued rows to cleo, and interprets the answer.
 *
 * Runs only from cron, never from a visitor's request. The response contract is
 * the whole point of this class, and each code means something different to the
 * plugin:
 *
 *   202 accepted        delete the batch
 *   207 partly accepted delete the batch, note the rejected count
 *   400 unusable        DROP the batch — retrying a malformed batch forever
 *                       burns the client's cron and never succeeds
 *   401 bad key         STOP and tell the admin. Retrying cannot fix a wrong
 *                       key, and silently continuing leaves a site that looks
 *                       installed but reports nothing. Nothing is sent again
 *                       until a check-in accepts the key or a new one is saved
 *   429 rate limited    keep the rows, back off
 *   network error       keep the rows, back off
 *
 * Collapsing 401 and 429 into "failure" is the specific mistake this contract
 * exists to prevent: one needs a human, the other needs patience, and treating
 * either as the other produces a silently broken install.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Sender {

	/** Consecutive failures before the circuit opens. */
	const FAILURE_THRESHOLD = 5;

	/** How long the circuit stays open, in seconds. */
	const COOLDOWN_SECONDS = 900;

	const STATE_OPTION = 'cleo_sender_state';

	private $queue;
	private $config;
	private $http;
	private $store;

	/**
	 * @param Cleo_Queue  $queue  Row source.
	 * @param Cleo_Config $config Endpoint, key and batch size.
	 * @param callable    $http   fn( string $url, array $args ): array|WP_Error
	 * @param object      $store  get( $key, $default ) / set( $key, $value )
	 */
	public function __construct( $queue, $config, callable $http, $store ) {
		$this->queue  = $queue;
		$this->config = $config;
		$this->http   = $http;
		$this->store  = $store;
	}

	/**
	 * Send one batch. Returns a short status string for logging and tests.
	 */
	public function flush( $now = null ) {
		$now = null === $now ? time() : (int) $now;

		try {
			if ( ! $this->config->is_ready() ) {
				return 'not_configured';
			}
			if ( $this->store->get( 'cleo_auth_failed', 0 ) ) {
				// The key was rejected. Sending again cannot fix it, so wait
				// for a check-in to accept it (Cleo_Config backs those off) or
				// for the admin to save a new key.
				return 'unauthorized';
			}
			if ( $this->circuit_is_open( $now ) ) {
				return 'circuit_open';
			}

			$claim = $this->queue->claim( $this->config->batch_max() );
			if ( empty( $claim['ids'] ) ) {
				return 'empty';
			}

			$response = call_user_func(
				$this->http,
				$this->config->logs_endpoint(),
				array(
					'method'   => 'POST',
					'timeout'  => 15,
					'blocking' => true,
					'headers'  => array(
						'Content-Type' => 'application/json',
						'X-Cleo-Key'   => $this->config->secret_key(),
					),
					'body'     => wp_json_encode( array_values( $claim['records'] ) ),
				)
			);

			return $this->handle_response( $response, $claim, $now );
		} catch ( \Throwable $e ) {
			// A crash here must not break cron for everything else on the site.
			$this->record_failure( $now );
			return 'exception';
		}
	}

	private function handle_response( $response, array $claim, $now ) {
		if ( is_wp_error( $response ) ) {
			$this->record_failure( $now );
			return 'network_error';
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 202 === $code || 207 === $code ) {
			$this->queue->delete( $claim['ids'] );
			$this->record_success( $now, count( $claim['ids'] ) );
			$this->apply_control( $response );
			return 202 === $code ? 'accepted' : 'partial';
		}

		if ( 400 === $code ) {
			// The server could not use any of it. Keeping the batch would mean
			// re-sending the same unusable rows on every cron run forever.
			$this->queue->delete( $claim['ids'] );
			// Dropped, but NOT recorded as a success. record_success() would
			// reset the failure count and stamp last_ok, so a collector-side
			// regression returning 400 for valid batches would delete thousands
			// of rows a minute while the settings screen reported "Last
			// successful send: 1 minute ago" and no notice ever fired. Counting
			// it as a failure means a systematic 400 opens the circuit and
			// becomes visible instead.
			$this->record_failure( $now );
			return 'dropped_invalid';
		}

		if ( 401 === $code ) {
			// Sticky: retrying cannot fix a wrong key, and a site that keeps
			// trying looks healthy while reporting nothing. Capture stops and a
			// check-in is due in five minutes, which turns both back on if the
			// key works again.
			$this->config->key_rejected( $now );
			$this->open_circuit( $now );
			return 'unauthorized';
		}

		if ( 429 === $code ) {
			$this->record_failure( $now );
			return 'rate_limited';
		}

		$this->record_failure( $now );
		return 'server_error';
	}

	/**
	 * Obey an immediate instruction carried on the flush response.
	 *
	 * The fast kill lever. Provisioning is a daily poll, which is far too slow
	 * during an incident; the plugin talks to this endpoint whenever it has
	 * rows, so a directive here takes effect within minutes.
	 */
	private function apply_control( $response ) {
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['control'] ) ) {
			return;
		}
		if ( ! empty( $body['control']['disable'] ) ) {
			$this->config->force_disable();
		}
	}

	// --- circuit breaker ---------------------------------------------------

	private function state() {
		$state = $this->store->get( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	public function circuit_is_open( $now ) {
		$state = $this->state();
		if ( empty( $state['open_until'] ) ) {
			return false;
		}
		return $now < (int) $state['open_until'];
	}

	private function open_circuit( $now ) {
		$state               = $this->state();
		$state['open_until'] = $now + self::COOLDOWN_SECONDS;
		$this->store->set( self::STATE_OPTION, $state );
	}

	private function record_failure( $now ) {
		$state               = $this->state();
		$failures            = isset( $state['failures'] ) ? (int) $state['failures'] : 0;
		$failures++;
		$state['failures']   = $failures;
		$state['last_error'] = $now;

		if ( $failures >= self::FAILURE_THRESHOLD ) {
			$state['open_until'] = $now + self::COOLDOWN_SECONDS;
			$state['failures']   = 0;
		}

		$this->store->set( self::STATE_OPTION, $state );
	}

	private function record_success( $now, $sent ) {
		$this->store->set(
			self::STATE_OPTION,
			array(
				'failures'   => 0,
				'open_until' => 0,
				'last_ok'    => $now,
				'last_sent'  => (int) $sent,
			)
		);
		$this->store->set( 'cleo_auth_failed', 0 );
	}
}
