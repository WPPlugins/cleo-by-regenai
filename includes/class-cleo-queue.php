<?php
/**
 * Bounded local queue.
 *
 * Rows are written here during the visitor's request and shipped later by cron.
 * Two properties are load-bearing, and both exist to protect the CLIENT rather
 * than us:
 *
 * **Bounded.** If cleo is unreachable, an unbounded queue grows without limit
 * inside the client's own database. Above the cap new rows are dropped and
 * counted, which is the same trade-off collector/buffer.py makes server-side:
 * losing some rows is far cheaper than the alternative.
 *
 * **Never fatal.** Every method swallows its own errors. An analytics feature
 * has no business turning a database hiccup into a white screen on a live
 * commercial site.
 *
 * The table carries no index beyond its primary key, deliberately. This class
 * performs one INSERT inside every front-end request, and WordPress does not
 * flush the response first, so that insert is latency the visitor actually
 * waits for. Every additional index would be paid on every page view.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Queue {

	/** Default ceiling on queued rows. */
	const DEFAULT_MAX = 50000;

	/**
	 * The row count as cron last measured it: array( 'rows' => int, 'at' => unix
	 * time ). A page view reads this one option by its key instead of counting
	 * the table, which on a full queue means reading 50,000 rows. Not
	 * autoloaded: cron rewrites it every minute, and rewriting an autoloaded
	 * option rebuilds every option's cache on sites with an object cache.
	 */
	const COUNT_OPTION = 'cleo_queue_rows';

	/**
	 * How long that count is trusted: long enough for a host whose real cron
	 * runs every 15 minutes. Once it is older (cron stopped) each page view
	 * counts the table again, so the cap still holds. Between refreshes the
	 * queue can pass the cap by at most this much traffic.
	 */
	const COUNT_FRESH = 1200;

	private $db;
	private $table;
	private $max_rows;
	private $store;
	private $dropped = 0;

	/**
	 * Row count, memoised per instance.
	 *
	 * An instance property rather than a `static` local inside count(): a static
	 * would be shared by every instance in the process, so the cap could never
	 * be re-evaluated and the bound would silently stop working.
	 */
	private $count_cache = null;

	/**
	 * @param object      $db       $wpdb or a stand-in.
	 * @param string      $table    Full table name.
	 * @param int         $max_rows Cap on queued rows.
	 * @param object|null $store    get/set store holding COUNT_OPTION; without
	 *                              one every count reads the table.
	 */
	public function __construct( $db, $table, $max_rows = self::DEFAULT_MAX, $store = null ) {
		$this->db       = $db;
		$this->table    = $table;
		$this->max_rows = (int) $max_rows;
		$this->store    = $store;
	}

	public function table() {
		return $this->table;
	}

	public function dropped_count() {
		return $this->dropped;
	}

	/**
	 * Queue one record. Returns false if it was not accepted.
	 *
	 * Never throws, never blocks, never emits output.
	 */
	public function push( array $record ) {
		try {
			if ( $this->count() >= $this->max_rows ) {
				$this->dropped++;
				return false;
			}

			$payload = wp_json_encode( $record );
			if ( false === $payload || null === $payload ) {
				return false;
			}

			$result = $this->db->insert(
				$this->table,
				array(
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
					'payload'    => $payload,
				),
				array( '%s', '%s' )
			);

			if ( false !== $result && null !== $this->count_cache ) {
				$this->count_cache++;
			}

			return false !== $result;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * How many rows are waiting.
	 *
	 * Memoised for the life of this instance, which in production is one HTTP
	 * request. A page view takes cron's count from COUNT_OPTION while it is
	 * fresh, so it adds no query at all; otherwise it counts the table once.
	 */
	public function count( $now = null ) {
		if ( null !== $this->count_cache ) {
			return $this->count_cache;
		}
		$remembered = $this->remembered_count( null === $now ? time() : (int) $now );
		$this->count_cache = null !== $remembered ? $remembered : $this->count_rows();
		return $this->count_cache;
	}

	/**
	 * Count the table and store the result for page views to read. Called by
	 * cron after each run, never from a visitor's request.
	 */
	public function remember_count( $now = null ) {
		$this->count_cache = $this->count_rows();
		if ( null !== $this->store ) {
			$this->store->set(
				self::COUNT_OPTION,
				array(
					'rows' => $this->count_cache,
					'at'   => null === $now ? time() : (int) $now,
				)
			);
		}
		return $this->count_cache;
	}

	/** Cron's count, or null when there is none or it is too old to trust. */
	private function remembered_count( $now ) {
		if ( null === $this->store ) {
			return null;
		}
		$stored = $this->store->get( self::COUNT_OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['rows'], $stored['at'] ) ) {
			return null;
		}
		$age = $now - (int) $stored['at'];
		return $age >= 0 && $age < self::COUNT_FRESH ? max( 0, (int) $stored['rows'] ) : null;
	}

	private function count_rows() {
		try {
			// The table name cannot be a prepared placeholder, so it is
			// interpolated; it is built from $wpdb->prefix and never from input.
			return (int) $this->db->get_var( "SELECT COUNT(*) FROM {$this->table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Take up to $limit rows for sending.
	 *
	 * Returns array( 'ids' => int[], 'records' => array[] ). Rows are NOT
	 * deleted here: they are removed only once the server has confirmed it took
	 * them, so a crash between claim and send costs a duplicate rather than a
	 * loss. The server tolerates duplicates; it cannot recover a lost row.
	 */
	public function claim( $limit ) {
		try {
			$limit = max( 1, (int) $limit );
			// The table name cannot be a prepared placeholder, so it is
			// interpolated; it is built from $wpdb->prefix and never from input.
			// The limit IS prepared, which is what the Plugin Check scanner
			// looks for and what a future non-integer caller would need.
			$rows = $this->db->get_results(
				$this->db->prepare(
					"SELECT id, payload FROM {$this->table} ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				),
				ARRAY_A
			);
			if ( empty( $rows ) ) {
				return array(
					'ids'     => array(),
					'records' => array(),
				);
			}

			$ids     = array();
			$records = array();
			foreach ( $rows as $row ) {
				$decoded = json_decode( $row['payload'], true );
				$ids[]   = (int) $row['id'];
				// A row that will not decode is still deleted with the batch:
				// leaving it would block the queue head forever.
				if ( is_array( $decoded ) ) {
					$records[] = $decoded;
				}
			}

			return array(
				'ids'     => $ids,
				'records' => $records,
			);
		} catch ( \Throwable $e ) {
			return array(
				'ids'     => array(),
				'records' => array(),
			);
		}
	}

	/** Delete the claimed rows. */
	public function delete( array $ids ) {
		if ( empty( $ids ) ) {
			return true;
		}
		try {
			// Every id is cast to int and the placeholder list is generated from
			// the count, so the statement is prepared rather than interpolated.
			$safe         = array_map( 'intval', $ids );
			$placeholders = implode( ',', array_fill( 0, count( $safe ), '%d' ) );
			$this->db->query(
				$this->db->prepare(
					"DELETE FROM {$this->table} WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$safe
				)
			);
			// The cron path reuses one instance across several flushes, so a
			// stale count here would make the cap wrong on a long drain.
			$this->count_cache = null;
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** DDL for activation. Primary key only — see the class docstring. */
	public static function create_table_sql( $table, $charset_collate ) {
		return "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			payload LONGTEXT NOT NULL,
			PRIMARY KEY  (id)
		) {$charset_collate};";
	}
}
