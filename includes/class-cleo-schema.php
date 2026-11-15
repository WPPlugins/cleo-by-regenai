<?php
/**
 * Request validation for the typed routes.
 *
 * A small JSON-Schema subset, strict on purpose: objects never accept keys the
 * schema does not name, integers are PHP ints (never numeric strings), and a
 * failure names the offending field as a JSON pointer. Messages are fixed, so
 * nothing the caller sent is echoed back.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Schema {

	/**
	 * Validate a decoded value against a schema.
	 *
	 * Supported: type (object, array, integer, string, boolean, null),
	 * properties, required, additionalProperties (always false for objects),
	 * items, minimum, minItems, maxItems, minProperties, maxProperties,
	 * uniqueItems, pattern (without
	 * delimiters), maxLength, enum, oneOf (exactly one match) and nullable.
	 *
	 * @param mixed  $value   Decoded JSON value.
	 * @param array  $schema  Schema.
	 * @param string $pointer JSON pointer of $value, '' for the root.
	 * @return true|WP_Error
	 */
	public static function validate( $value, array $schema, string $pointer = '' ) {
		if ( null === $value && ! empty( $schema['nullable'] ) ) {
			return true;
		}

		if ( isset( $schema['oneOf'] ) ) {
			$matches = 0;
			foreach ( $schema['oneOf'] as $candidate ) {
				if ( true === self::validate( $value, $candidate, $pointer ) ) {
					++$matches;
				}
			}
			if ( 1 !== $matches ) {
				return self::fail( $pointer );
			}
		}

		if ( isset( $schema['type'] ) && ! self::is_type( $value, $schema['type'] ) ) {
			return self::fail( $pointer );
		}

		if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			return self::fail( $pointer );
		}

		if ( is_int( $value ) && isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
			return self::fail( $pointer );
		}

		if ( is_string( $value ) ) {
			if ( isset( $schema['maxLength'] ) && self::length( $value ) > $schema['maxLength'] ) {
				return self::fail( $pointer );
			}
			if ( isset( $schema['pattern'] ) && 1 !== preg_match( '/' . str_replace( '/', '\/', $schema['pattern'] ) . '/Du', $value ) ) {
				return self::fail( $pointer );
			}
		}

		if ( isset( $schema['type'] ) && 'array' === $schema['type'] ) {
			return self::validate_array( $value, $schema, $pointer );
		}
		if ( isset( $schema['type'] ) && 'object' === $schema['type'] ) {
			return self::validate_object( $value, $schema, $pointer );
		}
		return true;
	}

	/**
	 * The raw request body as a decoded JSON object.
	 *
	 * @param WP_REST_Request $request   Request.
	 * @param int             $max_bytes Largest body accepted.
	 * @return array|WP_Error
	 */
	public static function body( $request, int $max_bytes ) {
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > $max_bytes ) {
			return Cleo_REST::error( 'cleo_payload_too_large', 413 );
		}
		$object = json_decode( $raw );
		if ( ! ( $object instanceof stdClass ) ) {
			return Cleo_REST::error( 'cleo_invalid_request', 400 );
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : Cleo_REST::error( 'cleo_invalid_request', 400 );
	}

	private static function validate_array( $value, array $schema, string $pointer ) {
		$count = count( $value );
		if ( ( isset( $schema['minItems'] ) && $count < $schema['minItems'] )
			|| ( isset( $schema['maxItems'] ) && $count > $schema['maxItems'] ) ) {
			return self::fail( $pointer );
		}
		if ( ! empty( $schema['uniqueItems'] ) ) {
			$seen = array();
			foreach ( $value as $item ) {
				$key = wp_json_encode( $item );
				if ( isset( $seen[ $key ] ) ) {
					return self::fail( $pointer );
				}
				$seen[ $key ] = true;
			}
		}
		if ( isset( $schema['items'] ) ) {
			foreach ( $value as $index => $item ) {
				$result = self::validate( $item, $schema['items'], $pointer . '/' . $index );
				if ( true !== $result ) {
					return $result;
				}
			}
		}
		return true;
	}

	private static function validate_object( $value, array $schema, string $pointer ) {
		$properties = isset( $schema['properties'] ) ? $schema['properties'] : array();
		if ( ( isset( $schema['minProperties'] ) && count( $value ) < $schema['minProperties'] )
			|| ( isset( $schema['maxProperties'] ) && count( $value ) > $schema['maxProperties'] ) ) {
			return self::fail( $pointer );
		}
		foreach ( $value as $key => $_ ) {
			if ( ! isset( $properties[ $key ] ) ) {
				return self::fail( $pointer . '/' . self::escape( (string) $key ) );
			}
		}
		if ( isset( $schema['required'] ) ) {
			foreach ( $schema['required'] as $key ) {
				if ( ! array_key_exists( $key, $value ) ) {
					return self::fail( $pointer . '/' . self::escape( $key ) );
				}
			}
		}
		foreach ( $value as $key => $item ) {
			$result = self::validate( $item, $properties[ $key ], $pointer . '/' . self::escape( (string) $key ) );
			if ( true !== $result ) {
				return $result;
			}
		}
		return true;
	}

	private static function is_type( $value, string $type ): bool {
		switch ( $type ) {
			case 'object':
				return is_array( $value ) && ( array() === $value || array_keys( $value ) !== range( 0, count( $value ) - 1 ) );
			case 'array':
				return is_array( $value ) && ( array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
			case 'integer':
				return is_int( $value );
			case 'string':
				return is_string( $value );
			case 'boolean':
				return is_bool( $value );
			case 'null':
				return null === $value;
		}
		return false;
	}

	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	private static function escape( string $key ): string {
		return str_replace( array( '~', '/' ), array( '~0', '~1' ), $key );
	}

	private static function fail( string $pointer ): WP_Error {
		return Cleo_REST::error( 'cleo_invalid_request', 400, array( 'field' => $pointer ) );
	}
}
