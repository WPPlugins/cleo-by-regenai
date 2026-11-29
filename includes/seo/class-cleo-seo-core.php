<?php
/**
 * CLEO's own SEO fields, used when no SEO plugin owns them.
 *
 * Posts and terms keep each field in `_cleo_seo_*` meta; the home page keeps
 * all three in one non-autoloaded option, so a visitor request never loads it
 * unless the home page is being rendered. Values are plain Unicode.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Core implements Cleo_SEO_Adapter {

	const FIELDS      = array( 'title', 'description', 'canonical' );
	const OPTION_HOME = 'cleo_seo_home';
	/** Meta rows per page when the export reads them. */
	const EXPORT_BATCH = 500;

	public function id(): string {
		return 'none';
	}

	public function version(): ?string {
		return null;
	}

	public function supports( string $kind, ?string $subtype, string $field ): bool {
		if ( ! in_array( $field, self::FIELDS, true ) ) {
			return false;
		}
		// A plugin or theme that already prints this field keeps it (Cleo_SEO_Neighbours).
		if ( in_array( $field, Cleo_SEO_Neighbours::taken(), true ) ) {
			return false;
		}
		// A block theme's <title> comes from wp_get_document_title() whether or
		// not the theme declares title-tag, so both print what CLEO stores.
		return 'title' !== $field || current_theme_supports( 'title-tag' )
			|| ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() );
	}

	public function read( array $target ): array {
		$out  = array();
		$home = 'home' === $target['kind'] ? $this->home_option() : array();
		foreach ( self::FIELDS as $field ) {
			$out[ $field ] = array( 'exists' => false, 'value' => null );
			if ( ! $this->supports( $target['kind'], $target['subtype'], $field ) ) {
				continue;
			}
			if ( 'home' === $target['kind'] ) {
				if ( array_key_exists( $field, $home ) && is_string( $home[ $field ] ) ) {
					$out[ $field ] = array( 'exists' => true, 'value' => $home[ $field ] );
				}
				continue;
			}
			// The list form tells an absent key from one holding ''.
			$rows = 'post' === $target['kind']
				? get_post_meta( (int) $target['id'], '_cleo_seo_' . $field )
				: get_term_meta( (int) $target['id'], '_cleo_seo_' . $field );
			if ( is_array( $rows ) && array() !== $rows ) {
				$out[ $field ] = array( 'exists' => true, 'value' => (string) $rows[0] );
			}
		}
		return $out;
	}

	public function write( array $target, array $fields ): void {
		$home = 'home' === $target['kind'] ? $this->home_option() : null;
		foreach ( $fields as $field => $value ) {
			if ( ! $this->supports( $target['kind'], $target['subtype'], $field ) ) {
				continue;
			}
			if ( null !== $home ) {
				if ( null === $value ) {
					unset( $home[ $field ] );
				} else {
					$home[ $field ] = $value;
				}
				continue;
			}
			$key = '_cleo_seo_' . $field;
			$id  = (int) $target['id'];
			if ( null === $value ) {
				'post' === $target['kind'] ? delete_post_meta( $id, $key ) : delete_term_meta( $id, $key );
			} else {
				// Core unslashes meta on write, so slash to keep backslashes intact.
				'post' === $target['kind'] ? update_post_meta( $id, $key, wp_slash( $value ) ) : update_term_meta( $id, $key, wp_slash( $value ) );
			}
		}
		if ( null !== $home ) {
			$this->save_home_option( $home );
		}
	}

	public function aux_read( array $target, array $fields ): array {
		return array();
	}

	public function aux_write( array $target, array $aux ): void {
	}

	public function capability_ok( array $target, array $fields ): bool {
		return true;
	}

	public function extra_lock( array $target ): ?string {
		return 'home' === $target['kind'] ? 'option:' . self::OPTION_HOME : null;
	}

	/** The meta keys this storage owns, field => key. */
	public static function meta_keys(): array {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			$out[ $field ] = '_cleo_seo_' . $field;
		}
		return $out;
	}

	/**
	 * Every stored value on this blog, for the wp-admin export:
	 * {post: {id: {field: value}}, term: {...}, home: {field: value}}.
	 * Meta is read in keyset pages of EXPORT_BATCH rows, so a large site never
	 * loads more than one page at a time from the database.
	 */
	public static function export(): array {
		global $wpdb;
		$keys = self::meta_keys();
		$out  = array( 'post' => array(), 'term' => array() );
		foreach ( array( 'post' => $wpdb->postmeta, 'term' => $wpdb->termmeta ) as $type => $table ) {
			$column = $type . '_id';
			$after  = 0;
			do {
				// Table and column names are core's own, never input.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT meta_id, {$column} AS object_id, meta_key, meta_value FROM {$table} WHERE meta_key IN (%s, %s, %s) AND meta_id > %d ORDER BY meta_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$keys['title'],
						$keys['description'],
						$keys['canonical'],
						$after,
						self::EXPORT_BATCH
					),
					ARRAY_A
				);
				$rows = is_array( $rows ) ? $rows : array();
				foreach ( $rows as $row ) {
					$field = array_search( $row['meta_key'], $keys, true );
					if ( false !== $field ) {
						$out[ $type ][ (int) $row['object_id'] ][ $field ] = (string) $row['meta_value'];
					}
					$after = (int) $row['meta_id'];
				}
			} while ( count( $rows ) === self::EXPORT_BATCH );
		}
		$home        = ( new self() )->home_option();
		$out['home'] = array();
		foreach ( self::FIELDS as $field ) {
			if ( isset( $home[ $field ] ) && is_string( $home[ $field ] ) ) {
				$out['home'][ $field ] = $home[ $field ];
			}
		}
		return $out;
	}

	/** How many values this storage holds on this blog: post and term meta rows plus home fields. */
	public static function stored_count(): int {
		global $wpdb;
		$keys  = self::meta_keys();
		$count = 0;
		foreach ( array( $wpdb->postmeta, $wpdb->termmeta ) as $table ) {
			$count += (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE meta_key IN (%s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$keys['title'],
					$keys['description'],
					$keys['canonical']
				)
			);
		}
		$home = ( new self() )->home_option();
		foreach ( self::FIELDS as $field ) {
			$count += isset( $home[ $field ] ) && is_string( $home[ $field ] ) ? 1 : 0;
		}
		return $count;
	}

	private function home_option(): array {
		$value = get_option( self::OPTION_HOME, array() );
		return is_array( $value ) ? $value : array();
	}

	private function save_home_option( array $value ): void {
		if ( false === get_option( self::OPTION_HOME, false ) ) {
			add_option( self::OPTION_HOME, $value, '', 'no' );
			return;
		}
		// False keeps it out of autoload on WordPress 6.6+ and is ignored by older versions.
		update_option( self::OPTION_HOME, $value, false );
	}
}
