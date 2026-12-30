<?php
/**
 * Normalisation and SHA-256 hashing helpers for customer identifiers.
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_Hasher {

	/**
	 * SHA-256 hash a UTF-8 string as lowercase hex.
	 *
	 * @param string $value Value to hash.
	 * @return string
	 */
	public static function sha256( string $value ): string {
		return hash( 'sha256', $value );
	}

	/**
	 * Normalise an email address (trim + lowercase).
	 *
	 * @param string|null $email Email address.
	 * @return string
	 */
	public static function normalize_email( ?string $email ): string {
		return $email ? strtolower( trim( $email ) ) : '';
	}

	/**
	 * Normalise a phone number to digits only, including the country code.
	 *
	 * @param string|null $phone                Raw phone number.
	 * @param string|null $default_country_code Country code used for local 10-digit numbers.
	 * @return string
	 */
	public static function normalize_phone( ?string $phone, ?string $default_country_code = null ): string {
		if ( ! $phone ) {
			return '';
		}
		$digits = preg_replace( '/\D+/', '', $phone );
		if ( ! is_string( $digits ) || '' === $digits ) {
			return '';
		}
		if ( str_starts_with( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		}
		if ( null === $default_country_code ) {
			$default_country_code = (string) apply_filters( 'att_default_country_code', '1' );
		}
		if ( strlen( $digits ) <= 10 && '' !== $default_country_code ) {
			$digits = $default_country_code . $digits;
		}
		return $digits;
	}

	/**
	 * Normalise a name value (trim, collapse spaces, lowercase).
	 *
	 * @param string|null $value Raw value.
	 * @return string
	 */
	public static function normalize_name( ?string $value ): string {
		if ( ! $value ) {
			return '';
		}
		$value = preg_replace( '/\s+/', ' ', trim( $value ) );
		return strtolower( is_string( $value ) ? $value : '' );
	}

	/**
	 * Normalise a city value.
	 *
	 * @param string|null $value Raw value.
	 * @return string
	 */
	public static function normalize_city( ?string $value ): string {
		return str_replace( '.', '', self::normalize_name( $value ) );
	}

	/**
	 * Normalise a state / region code.
	 *
	 * @param string|null $value Raw value.
	 * @return string
	 */
	public static function normalize_state( ?string $value ): string {
		return str_replace( '.', '', self::normalize_name( $value ) );
	}

	/**
	 * Normalise a postal code (US ZIP+4 is reduced to 5 digits).
	 *
	 * @param string|null $value Raw value.
	 * @return string
	 */
	public static function normalize_zip( ?string $value ): string {
		if ( ! $value ) {
			return '';
		}
		$value = strtolower( trim( $value ) );
		if ( preg_match( '/^(\d{5})-\d{4}$/', $value, $matches ) ) {
			return $matches[1];
		}
		return $value;
	}

	/**
	 * Normalise an ISO country code.
	 *
	 * @param string|null $value Raw value.
	 * @return string
	 */
	public static function normalize_country( ?string $value ): string {
		return $value ? strtolower( trim( $value ) ) : '';
	}

	public static function hash_email( ?string $email ): string {
		$normalised = self::normalize_email( $email );
		return '' !== $normalised ? self::sha256( $normalised ) : '';
	}

	public static function hash_phone( ?string $phone ): string {
		$normalised = self::normalize_phone( $phone );
		return '' !== $normalised ? self::sha256( $normalised ) : '';
	}

	public static function hash_name( ?string $value ): string {
		$normalised = self::normalize_name( $value );
		return '' !== $normalised ? self::sha256( $normalised ) : '';
	}

	public static function hash_city( ?string $value ): string {
		$normalised = self::normalize_city( $value );
		return '' !== $normalised ? self::sha256( $normalised ) : '';
	}

	public static function hash_state( ?string $value ): string {
		$normalised = self::normalize_state( $value );
		return '' !== $normalised ? self::sha256( $normalised ) : '';
	}

	public static function hash_zip( ?string $value ): string {
		$normalised = self::normalize_zip( $value );
		return '' !== $normalised ? self::sha256( $normalised ) : '';
	}

	public static function hash_country( ?string $value ): string {
		$normalised = self::normalize_country( $value );
		return '' !== $normalised ? self::sha256( $normalised ) : '';
	}

	/**
	 * Convert raw canonical user data into Meta CAPI user_data (hashed PII + cookie/id passthrough).
	 *
	 * The event server performs this conversion too; this helper is available for
	 * custom integrations and filters that need hashed identifiers directly in WordPress.
	 *
	 * @param array<string, mixed> $user_data Raw user data keyed by email, phone, first_name, ...
	 * @return array<string, mixed>
	 */
	public static function hash_user_data( array $user_data ): array {
		$result = array();

		$map = array(
			'email'      => array( 'em', 'hash_email' ),
			'phone'      => array( 'ph', 'hash_phone' ),
			'first_name' => array( 'fn', 'hash_name' ),
			'last_name'  => array( 'ln', 'hash_name' ),
			'city'       => array( 'ct', 'hash_city' ),
			'state'      => array( 'st', 'hash_state' ),
			'zip'        => array( 'zp', 'hash_zip' ),
			'country'    => array( 'country', 'hash_country' ),
		);

		foreach ( $map as $source_key => $config ) {
			list( $target_key, $method ) = $config;
			if ( ! empty( $user_data[ $source_key ] ) ) {
				$hashed = self::$method( (string) $user_data[ $source_key ] );
				if ( '' !== $hashed ) {
					$result[ $target_key ] = $hashed;
				}
			}
		}

		if ( ! empty( $user_data['external_id'] ) ) {
			$result['external_id'] = array( self::sha256( strtolower( trim( (string) $user_data['external_id'] ) ) ) );
		}

		foreach ( array( 'client_ip_address', 'client_user_agent', 'fbp', 'fbc', 'fb_login_id', 'ig_user_id' ) as $key ) {
			if ( ! empty( $user_data[ $key ] ) ) {
				$result[ $key ] = (string) $user_data[ $key ];
			}
		}

		return $result;
	}
}
