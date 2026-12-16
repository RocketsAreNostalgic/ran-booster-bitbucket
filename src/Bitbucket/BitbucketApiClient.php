<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use ArrayAccess;
use DateTimeImmutable;
use DateTimeZone;
use SensitiveParameter;

/**
 * Bounded HTTP client for allow-listed Bitbucket Cloud repository endpoints.
 */
final readonly class BitbucketApiClient {

	public const MAX_RETRY_AFTER              = 86400;
	private const HTTP_DATE_FORMAT            = 'D, d M Y H:i:s \G\M\T';
	private const API_ORIGIN                  = 'https://api.bitbucket.org';
	private const API_PATH                    = '/2.0/repositories/';
	private const CREDENTIAL_QUERY_PARAMETERS = array(
		'access_token',
		'api_key',
		'api_token',
		'api-token',
		'apikey',
		'app_password',
		'app-password',
		'auth',
		'authorization',
		'bearer',
		'email',
		'jwt',
		'key',
		'password',
		'secret',
		'sig',
		'signature',
		'token',
		'username',
	);
	private const COLLECTION_QUERY_PARAMETERS = array(
		'after',
		'fields',
		'page',
		'pagelen',
	);
	private const RESOURCE_QUERY_PARAMETERS   = array(
		'fields',
	);

	public function get(
		string $url,
		#[SensitiveParameter] ?BitbucketCredential $credential = null,
		float|int $timeout = 15,
		int $response_size = 262144
	): BitbucketApiResponse {
		$this->assert_allowed_url( $url );

		$arguments = array(
			'timeout'             => $timeout,
			'redirection'         => 0,
			'limit_response_size' => $response_size,
			'reject_unsafe_urls'  => true,
			'headers'             => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'RAN-Booster',
			),
		);

		if ( null !== $credential ) {
			$arguments = $credential->authorize( $arguments );
		}

		$response = wp_remote_get( $url, $arguments );

		if ( is_wp_error( $response ) ) {
			if ( 'http_request_not_executed' === $response->get_error_code() ) {
				throw BitbucketApiException::blocked_by_site();
			}

			throw BitbucketApiException::transport_error();
		}

		if ( ! is_array( $response )
			|| ! is_array( $response['response'] ?? null )
			|| ! is_int( $response['response']['code'] ?? null )
			|| ! is_string( $response['body'] ?? null )
		) {
			throw BitbucketApiException::invalid_response();
		}

		return new BitbucketApiResponse(
			(int) wp_remote_retrieve_response_code( $response ),
			wp_remote_retrieve_body( $response ),
			self::parse_retry_after( $response ),
			self::parse_rate_limit_reset_at( $response )
		);
	}

	/**
	 * Parse Retry-After as whole seconds (1..86400), clamping oversized values and
	 * converting RFC 9110 IMF-fixdate headers relative to $now.
	 *
	 * @param array<string, mixed> $response Raw WordPress HTTP response.
	 */
	public static function parse_retry_after( #[SensitiveParameter] array $response, ?int $now = null ): ?int {
		$resolved = null;

		foreach ( self::retry_after_values( $response ) as $value ) {
			$seconds = self::parse_positive_integer( $value, self::MAX_RETRY_AFTER, true );
			if ( null === $seconds ) {
				$retry_at = self::parse_http_date( $value );
				if ( null !== $retry_at ) {
					$delta = $retry_at->getTimestamp() - ( $now ?? time() );
					if ( $delta >= 1 ) {
						$seconds = min( self::MAX_RETRY_AFTER, $delta );
					}
				}
			}

			if ( null !== $seconds && ( null === $resolved || $seconds > $resolved ) ) {
				$resolved = $seconds;
			}
		}

		return $resolved;
	}

	/**
	 * Parse X-RateLimit-Reset (or RateLimit-Reset) as a positive Unix timestamp.
	 *
	 * @param array<string, mixed> $response Raw WordPress HTTP response.
	 */
	public static function parse_rate_limit_reset_at( #[SensitiveParameter] array $response ): ?int {
		foreach ( array( 'x-ratelimit-reset', 'ratelimit-reset' ) as $header ) {
			foreach ( self::split_comma_values( self::response_header_values( $response, $header ) ) as $value ) {
				$reset = self::parse_positive_integer( $value, PHP_INT_MAX, false );
				if ( null !== $reset ) {
					return $reset;
				}
			}
		}

		return null;
	}

	private function assert_allowed_url( string $url ): void {
		if ( '' === $url
			|| 1 === preg_match( '/[\x00-\x20\x7F]/', $url )
			|| str_contains( $url, '#' )
			|| ! str_starts_with( $url, self::API_ORIGIN . self::API_PATH )
		) {
			throw BitbucketApiException::invalid_url();
		}

		$parts        = wp_parse_url( $url );
		$path         = is_array( $parts ) && is_string( $parts['path'] ?? null ) ? $parts['path'] : '';
		$decoded_path = rawurldecode( $path );

		if ( ! is_array( $parts )
			|| 'https' !== ( $parts['scheme'] ?? null )
			|| 'api.bitbucket.org' !== ( $parts['host'] ?? null )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['port'] )
			|| isset( $parts['fragment'] )
			|| ! str_starts_with( $path, self::API_PATH )
			|| 1 === preg_match( '/%(?:25|2e|2f|5c)/i', $path )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $decoded_path )
			|| ! $this->has_canonical_repository_path( $decoded_path )
			|| ! $this->has_allowed_query( $parts['query'] ?? null, $decoded_path )
		) {
			throw BitbucketApiException::invalid_url();
		}
	}

	private function has_canonical_repository_path( string $path ): bool {
		if ( ! str_starts_with( $path, self::API_PATH ) || str_contains( $path, '\\' ) ) {
			return false;
		}

		$segments = explode( '/', substr( $path, strlen( self::API_PATH ) ) );

		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}

		return true;
	}

	private function has_allowed_query( mixed $query, string $decoded_path ): bool {
		if ( null === $query ) {
			return true;
		}

		if ( ! is_string( $query ) || '' === $query ) {
			return false;
		}

		$allowed_parameters = $this->allowed_query_parameters( $decoded_path );

		foreach ( explode( '&', $query ) as $field ) {
			$raw_key        = explode( '=', $field, 2 )[0];
			$decoded_key    = rawurldecode( $raw_key );
			$normalized_key = strtolower( explode( '[', $decoded_key, 2 )[0] );

			if ( in_array( $normalized_key, self::CREDENTIAL_QUERY_PARAMETERS, true ) ) {
				return false;
			}

			if ( ! in_array( $raw_key, $allowed_parameters, true ) ) {
				return false;
			}
		}

		return true;
	}

	/** @return list<string> */
	private function allowed_query_parameters( string $decoded_path ): array {
		$segments = explode( '/', substr( $decoded_path, strlen( self::API_PATH ) ) );
		$count    = count( $segments );

		if ( 1 === $count || 2 === $count ) {
			return self::COLLECTION_QUERY_PARAMETERS;
		}

		if ( 4 === $count && 'commit' === $segments[2] ) {
			return self::RESOURCE_QUERY_PARAMETERS;
		}

		if ( 5 <= $count && 'refs' === $segments[2] && in_array( $segments[3], array( 'branches', 'tags' ), true ) ) {
			return self::RESOURCE_QUERY_PARAMETERS;
		}

		return array();
	}

	/**
	 * Return all string values for a response header without storing raw headers on responses.
	 *
	 * @param array<string, mixed> $response Raw WordPress HTTP response.
	 * @return list<string>
	 */
	private static function response_header_values( #[SensitiveParameter] array $response, string $header ): array {
		$headers = $response['headers'] ?? null;

		if ( is_object( $headers ) && is_callable( array( $headers, 'getValues' ) ) ) {
			$values = $headers->getValues( $header );
			if ( null === $values ) {
				$values = $headers->getValues( strtolower( $header ) );
			}

			return self::header_value_list( $values );
		}

		if ( is_array( $headers ) ) {
			if ( array_key_exists( $header, $headers ) ) {
				return self::header_value_list( $headers[ $header ] );
			}

			$needle = strtolower( $header );
			foreach ( $headers as $name => $value ) {
				if ( is_string( $name ) && strtolower( $name ) === $needle ) {
					return self::header_value_list( $value );
				}
			}

			return array();
		}

		if ( $headers instanceof ArrayAccess ) {
			$lower = strtolower( $header );
			if ( $headers->offsetExists( $header ) ) {
				return self::header_value_list( $headers->offsetGet( $header ) );
			}

			if ( $headers->offsetExists( $lower ) ) {
				return self::header_value_list( $headers->offsetGet( $lower ) );
			}
		}

		return array();
	}

	/**
	 * Extract individual Retry-After values while preserving RFC 9110 IMF-fixdate commas.
	 *
	 * @param array<string, mixed> $response Raw WordPress HTTP response.
	 * @return list<string>
	 */
	private static function retry_after_values( #[SensitiveParameter] array $response ): array {
		$values = array();

		foreach ( self::response_header_values( $response, 'retry-after' ) as $raw ) {
			$trimmed = trim( $raw );
			if ( '' === $trimmed ) {
				continue;
			}

			if ( ! str_contains( $trimmed, ',' ) || null !== self::parse_http_date( $trimmed ) ) {
				$values[] = $trimmed;
				continue;
			}

			$parts = preg_split( '/,(?!\s*\d{2}\s+[A-Za-z]{3}\s+\d{4}\s+\d{2}:\d{2}:\d{2}\s+GMT)/', $trimmed );
			if ( ! is_array( $parts ) ) {
				$values[] = $trimmed;
				continue;
			}

			foreach ( $parts as $part ) {
				$candidate = trim( $part );
				if ( '' !== $candidate ) {
					$values[] = $candidate;
				}
			}
		}

		return $values;
	}

	/**
	 * Split comma-joined numeric header lines into trimmed values.
	 *
	 * @param list<string> $raw_values Raw header lines.
	 * @return list<string>
	 */
	private static function split_comma_values( array $raw_values ): array {
		$values = array();

		foreach ( $raw_values as $raw ) {
			foreach ( explode( ',', $raw ) as $part ) {
				$trimmed = trim( $part );
				if ( '' !== $trimmed ) {
					$values[] = $trimmed;
				}
			}
		}

		return $values;
	}

	private static function parse_http_date( string $value ): ?DateTimeImmutable {
		$trimmed  = trim( $value );
		$retry_at = DateTimeImmutable::createFromFormat(
			'!' . self::HTTP_DATE_FORMAT,
			$trimmed,
			new DateTimeZone( 'GMT' )
		);

		return false !== $retry_at && $retry_at->format( self::HTTP_DATE_FORMAT ) === $trimmed ? $retry_at : null;
	}

	private static function parse_positive_integer( string $value, int $maximum, bool $clamp ): ?int {
		$trimmed = trim( $value );
		if ( 1 !== preg_match( '/\A[0-9]+\z/', $trimmed ) ) {
			return null;
		}

		$normalized = ltrim( $trimmed, '0' );
		if ( '' === $normalized ) {
			return null;
		}

		$number = filter_var(
			$normalized,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => $maximum,
				),
			)
		);
		if ( false !== $number ) {
			return $number;
		}

		return $clamp ? $maximum : null;
	}

	/** @return list<string> */
	private static function header_value_list( mixed $value ): array {
		if ( is_string( $value ) ) {
			return array( $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$list = array();
		foreach ( $value as $item ) {
			if ( is_string( $item ) ) {
				$list[] = $item;
			}
		}

		return $list;
	}
}
