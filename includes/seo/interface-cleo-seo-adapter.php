<?php
/**
 * One SEO owner's storage for the three fields CLEO writes.
 *
 * A target is array( 'kind' => 'post'|'term'|'home', 'id' => ?int, 'subtype' => ?string ).
 * Fields are 'title', 'description' and 'canonical'. An adapter stores exactly
 * what it is given; validation and receipts belong to the caller.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

interface Cleo_SEO_Adapter {

	/** Owner id, one of Cleo_SEO_Values::OWNERS. */
	public function id(): string;

	/** Installed owner version, or null when there is none to report. */
	public function version(): ?string;

	/** Whether this owner can store the field for this kind of target. */
	public function supports( string $kind, ?string $subtype, string $field ): bool;

	/**
	 * Current values for all three fields.
	 *
	 * @param array $target Target.
	 * @return array field => array( 'exists' => bool, 'value' => ?string ); an unsupported field is exists false, value null.
	 */
	public function read( array $target ): array;

	/**
	 * Store values. A null removes the override. A field the adapter does not
	 * support is skipped silently: callers check supports() first.
	 *
	 * @param array $target Target.
	 * @param array $fields field => ?string.
	 */
	public function write( array $target, array $fields ): void;

	/** Owner flags that a write also changes (for example TSF's title flag); array() otherwise. */
	public function aux_read( array $target, array $fields ): array;

	/** Put back flags captured by aux_read(). */
	public function aux_write( array $target, array $aux ): void;

	/** Whether the owner's own field capability is satisfied for these fields. */
	public function capability_ok( array $target, array $fields ): bool;

	/** Name of an extra lock to hold during a write, such as 'option:wpseo_taxonomy_meta', or null. */
	public function extra_lock( array $target ): ?string;
}
