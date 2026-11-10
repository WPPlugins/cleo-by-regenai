<?php
/**
 * One feature's write, as the change log drives it.
 *
 * An adapter is built per request with everything the request asked for, and
 * Cleo_Change_Log::run() calls it in this order while it holds the target
 * lock: check_expected(), before(), write(), read_back(). It never calls write()
 * twice for one operation: a replay of a crashed operation gets reconcile()
 * instead.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

interface Cleo_Change_Adapter {

	/**
	 * Whether the stored value still matches what the caller expected.
	 *
	 * A WP_Error (cleo_stale_value, cleo_unsupported, cleo_unsafe_html, with
	 * data.reason where it applies) stores a rejected receipt and nothing is
	 * written.
	 *
	 * @return true|WP_Error
	 */
	public function check_expected();

	/**
	 * The touched fields as they are now. Becomes the receipt's `before`.
	 */
	public function before(): array;

	/**
	 * Make the change.
	 *
	 * Return a WP_Error only when nothing was written: the receipt is stored as
	 * rejected with that error. If anything may have landed, return true and let
	 * read_back() report saved or partial.
	 *
	 * @return true|WP_Error
	 */
	public function write();

	/**
	 * Read the target back after write().
	 *
	 * @return array {state: saved|unchanged|partial, after: array,
	 *               affected_urls: string[], error: null|{code, reason},
	 *               created?: bool}
	 */
	public function read_back(): array;

	/**
	 * Settle a receipt left `prepared` by a request that died mid-write, by
	 * reading the target back. Never writes. The state is:
	 * - `saved` when every touched field holds its `after` value;
	 * - `rejected` when every touched field still holds its `before` value
	 *   (the write never landed). The log stores the error as
	 *   {code: cleo_save_failed, reason: not_written}, whatever error is given;
	 * - `partial` otherwise.
	 * Never `unchanged`: the write had started. Any other state is stored as
	 * partial.
	 *
	 * @param array $receipt The stored receipt, in the public shape.
	 * @return array The same shape as read_back().
	 */
	public function reconcile( array $receipt ): array;

	/**
	 * Whether a saved change of this kind can be reversed. Purges cannot.
	 */
	public function undoable(): bool;

	/**
	 * An adapter that writes `before` back over `after`. Builds only; never
	 * writes. Its check_expected() refuses when the target no longer holds
	 * `after`.
	 *
	 * Must never throw: undo() calls it before any refusal it can answer with.
	 * An adapter that cannot undo (a purge) returns an instance whose
	 * undoable() is false.
	 *
	 * @param array $receipt The saved or partial receipt, in the public shape. `before` and
	 *                       `after` are an empty stdClass when empty.
	 */
	public static function for_undo( array $receipt ): Cleo_Change_Adapter;
}
