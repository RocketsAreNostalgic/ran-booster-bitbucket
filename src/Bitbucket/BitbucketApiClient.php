<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\Support\BoundedHttpClient;
use SensitiveParameter;

/**
 * Bounded HTTP client for allow-listed Bitbucket Cloud repository endpoints backed by Core's BoundedHttpClient.
 */
final readonly class BitbucketApiClient {

	public const MAX_RETRY_AFTER                  = 86400;
	private const API_ORIGIN                      = 'https://api.bitbucket.org';
	private const API_PATH                        = '/2.0/repositories/';
	private const BRACED_HOOK_UUID_PATTERN        = '/\A\{[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\}\z/D';
	private const ALLOWED_METHODS                 = array( 'GET', 'POST', 'PUT', 'DELETE' );
	private const CREDENTIAL_QUERY_PARAMETERS     = array(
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
	private const WORKSPACE_COLLECTION_PARAMETERS = array( 'after', 'fields', 'page', 'pagelen', 'q' );
	private const COLLECTION_QUERY_PARAMETERS     = array( 'after', 'fields', 'page', 'pagelen' );
	private const TAG_COLLECTION_PARAMETERS       = array(
		'after',
		'fields',
		'page',
		'pagelen',
		'sort',
	);
	private const RESOURCE_QUERY_PARAMETERS       = array(
		'fields',
	);
	private const SOURCE_META_PARAMETERS          = array( 'fields', 'format' );

	private BoundedHttpClient $http;

	/** @param (callable(): bool)|null $operation_allowed Optional fresh host authorization check run around transport. */
	public function __construct( ?callable $operation_allowed = null ) {
		$this->http = new BoundedHttpClient(
			allowed_origins: array( self::API_ORIGIN ),
			max_response_bytes: 262144,
			default_timeout: 15.0,
			default_headers: array(
				'Accept'     => 'application/json',
				'User-Agent' => 'RAN-Booster',
			),
			transport: static function ( string $method, #[SensitiveParameter] string $url, #[SensitiveParameter] array $arguments ): mixed {
				if ( 'GET' === $method ) {
					unset( $arguments['method'] );
					$response = wp_remote_get( $url, $arguments );
				} else {
					$arguments['method'] = $method;
					$response            = wp_remote_request( $url, $arguments );
				}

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

				return $response;
			},
			operation_allowed: $operation_allowed
		);
	}

	public function get(
		#[SensitiveParameter] string $url,
		#[SensitiveParameter] ?BitbucketCredential $credential = null,
		float|int $timeout = 15,
		int $response_size = 262144
	): BitbucketApiResponse {
		return $this->request( 'GET', $url, $credential, null, $timeout, $response_size );
	}

	/**
	 * Send one allow-listed Bitbucket Cloud repository API request (GET, or hook-scoped POST/PUT/DELETE).
	 *
	 * @throws BitbucketApiException        When the method, URL, transport, or response fails safety checks.
	 * @throws BitbucketCredentialException When credential authorization headers cannot be prepared.
	 */
	public function request( string $method, #[SensitiveParameter] string $url, #[SensitiveParameter] ?BitbucketCredential $credential = null, #[SensitiveParameter] ?string $body = null, float|int $timeout = 15, int $response_size = 262144 ): BitbucketApiResponse {
		$method = strtoupper( trim( $method ) );
		if ( ! in_array( $method, self::ALLOWED_METHODS, true ) || ( in_array( $method, array( 'GET', 'DELETE' ), true ) && null !== $body ) || ( in_array( $method, array( 'POST', 'PUT' ), true ) && null === $body ) ) {
			throw BitbucketApiException::invalid_url();
		}

		$this->assert_allowed_url( $url, $method );
		$headers = null !== $body ? array( 'Content-Type' => 'application/json' ) : array();
		if ( null !== $credential ) {
			$authorized = $credential->authorize( array( 'headers' => array() ) );
			if ( ! is_array( $authorized['headers'] ?? null ) ) {
				throw BitbucketCredentialException::not_usable();
			}
			foreach ( $authorized['headers'] as $name => $value ) {
				if ( is_string( $name ) && is_string( $value ) ) {
					$headers[ $name ] = $value;
				}
			}
		}

		try {
			$result = $this->http->request(
				$method,
				$url,
				$headers,
				$body,
				(float) $timeout,
				$response_size
			);
		} catch ( ProviderRequestFailed $exception ) {
			$reason = $exception->failure->reason;
			if ( 'blocked_by_site' === $reason ) {
				throw BitbucketApiException::blocked_by_site();
			}
			if ( 'response_too_large' === $reason ) {
				throw BitbucketApiException::invalid_response();
			}

			throw BitbucketApiException::transport_error();
		}

		$raw_response = $result['response'];

		return new BitbucketApiResponse(
			$result['status'],
			$result['body'],
			self::parse_retry_after( $raw_response ),
			self::parse_rate_limit_reset_at( $raw_response ),
			self::parse_rate_limit_remaining( $raw_response ),
			401 === $result['status'] && self::parse_www_authenticate_expired( $raw_response )
		);
	}

	/**
	 * Parse Retry-After as whole seconds (1..86400), clamping oversized values and
	 * converting RFC 9110 IMF-fixdate headers relative to $now.
	 *
	 * @param array<string, mixed> $response Raw WordPress HTTP response.
	 */
	public static function parse_retry_after( #[SensitiveParameter] array $response, ?int $now = null ): ?int {
		$raw = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( '' === $raw || array() === $raw ) {
			return null;
		}

		return BoundedHttpClient::classify_http_failure(
			429,
			array( 'headers' => array( 'retry-after' => $raw ) ),
			now: $now
		)?->retry_after;
	}

	/**
	 * Parse X-RateLimit-Reset as a positive Unix timestamp.
	 *
	 * @param array<string, mixed> $response Raw WordPress HTTP response.
	 */
	public static function parse_rate_limit_reset_at( #[SensitiveParameter] array $response ): ?int {
		$raw = wp_remote_retrieve_header( $response, 'x-ratelimit-reset' );
		if ( '' === $raw || array() === $raw ) {
			return null;
		}

		return BoundedHttpClient::classify_http_failure(
			429,
			array( 'headers' => array( 'x-ratelimit-reset' => $raw ) )
		)?->reset_at;
	}

	/**
	 * Parse X-RateLimit-Remaining as a non-negative integer, returning the lowest valid value.
	 *
	 * @param array<string, mixed> $response Raw WordPress HTTP response.
	 */
	public static function parse_rate_limit_remaining( #[SensitiveParameter] array $response ): ?int {
		$raw = wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' );
		if ( '' === $raw || array() === $raw ) {
			return null;
		}

		$resolved = null;
		foreach ( is_array( $raw ) ? $raw : array( $raw ) as $header ) {
			foreach ( explode( ',', $header ) as $part ) {
				$trimmed = trim( $part );
				if ( 1 !== preg_match( '/\A[0-9]+\z/D', $trimmed ) ) {
					continue;
				}
				$normalized = ltrim( $trimmed, '0' );
				$value      = '' === $normalized ? 0 : filter_var( $normalized, FILTER_VALIDATE_INT );
				if ( is_int( $value ) && ( null === $resolved || $value < $resolved ) ) {
					$resolved = $value;
				}
			}
		}

		return $resolved;
	}

	/**
	 * Detect an explicit token-expiration challenge in WWW-Authenticate without retaining raw header text.
	 *
	 * @param array<string, mixed> $response Raw WordPress HTTP response.
	 */
	public static function parse_www_authenticate_expired( #[SensitiveParameter] array $response ): bool {
		$raw = wp_remote_retrieve_header( $response, 'www-authenticate' );
		if ( '' === $raw || array() === $raw ) {
			return false;
		}

		foreach ( is_array( $raw ) ? $raw : array( $raw ) as $header ) {
			if ( strlen( $header ) > 2048 || 1 === preg_match( '/[\x00-\x08\x0A-\x1F\x7F]/', $header ) ) {
				continue;
			}
			if ( 1 === preg_match( '/(?:^|[,\s])error=(?:"expired_token"|expired_token)(?:$|[,\s])/i', $header ) ) {
				return true;
			}
			if ( 1 === preg_match( '/(?:^|[,\s])error=(?:"invalid_token"|invalid_token)(?:$|[,\s])/i', $header )
				&& 1 === preg_match( '/(?:^|[,\s])error_description="[^"]*\bexpired\b[^"]*"/i', $header )
			) {
				return true;
			}
		}

		return false;
	}

	private function assert_allowed_url( #[SensitiveParameter] string $url, string $method = 'GET' ): void {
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
			|| ! $this->is_allowed_method_target( $method, $decoded_path, $parts['query'] ?? null )
			|| ! $this->has_allowed_query( $parts['query'] ?? null, $decoded_path )
		) {
			throw BitbucketApiException::invalid_url();
		}
	}

	private function is_allowed_method_target( string $method, string $decoded_path, #[SensitiveParameter] mixed $query ): bool {
		if ( 'GET' === $method ) {
			return true;
		}
		$segments = explode( '/', substr( $decoded_path, strlen( self::API_PATH ) ) );
		$count    = count( $segments );
		if ( null !== $query || $count < 3 || ! BitbucketRepositoryCoordinates::is_workspace( $segments[0] ) || ! BitbucketRepositoryCoordinates::is_repository_slug( $segments[1] ) ) {
			return false;
		}

		return ( 'POST' === $method && 3 === $count && 'hooks' === $segments[2] )
			|| ( 'POST' !== $method && 4 === $count && 'hooks' === $segments[2] && 1 === preg_match( self::BRACED_HOOK_UUID_PATTERN, $segments[3] ) );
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

	private function has_allowed_query( #[SensitiveParameter] mixed $query, string $decoded_path ): bool {
		if ( null === $query ) {
			return true;
		}

		if ( ! is_string( $query ) || '' === $query ) {
			return false;
		}

		$allowed_parameters = $this->allowed_query_parameters( $decoded_path );
		$seen_q             = false;

		foreach ( explode( '&', $query ) as $field ) {
			$pair           = explode( '=', $field, 2 );
			$raw_key        = $pair[0];
			$decoded_key    = rawurldecode( $raw_key );
			$normalized_key = strtolower( explode( '[', $decoded_key, 2 )[0] );

			if ( in_array( $normalized_key, self::CREDENTIAL_QUERY_PARAMETERS, true )
				|| ! in_array( $raw_key, $allowed_parameters, true )
				|| ( 'format' === $raw_key && 'meta' !== ( $pair[1] ?? null ) )
			) {
				return false;
			}

			if ( 'q' === $raw_key ) {
				if ( $seen_q || ! isset( $pair[1] ) || 1 !== preg_match( '/\Aproject\.key="[A-Za-z0-9_]{1,64}"\z/D', rawurldecode( $pair[1] ) ) ) {
					return false;
				}
				$seen_q = true;
			}
		}

		return true;
	}

	/** @return list<string> */
	private function allowed_query_parameters( string $decoded_path ): array {
		$segments = explode( '/', substr( $decoded_path, strlen( self::API_PATH ) ) );
		$count    = count( $segments );

		if ( 1 === $count ) {
			return self::WORKSPACE_COLLECTION_PARAMETERS;
		}
		if ( 2 === $count ) {
			return self::COLLECTION_QUERY_PARAMETERS;
		}

		if ( 3 === $count && in_array( $segments[2], array( 'downloads', 'hooks' ), true ) ) {
			return self::COLLECTION_QUERY_PARAMETERS;
		}

		if ( 4 === $count && 'refs' === $segments[2] && 'tags' === $segments[3] ) {
			return self::TAG_COLLECTION_PARAMETERS;
		}

		if ( 4 === $count && 'commit' === $segments[2] ) {
			return self::RESOURCE_QUERY_PARAMETERS;
		}

		if ( 5 <= $count && 'refs' === $segments[2] && in_array( $segments[3], array( 'branches', 'tags' ), true ) ) {
			return self::RESOURCE_QUERY_PARAMETERS;
		}

		if ( 5 <= $count && 'src' === $segments[2] && 1 === preg_match( '/\A[0-9a-f]{40}\z/D', $segments[3] ) ) {
			return self::SOURCE_META_PARAMETERS;
		}

		return array();
	}
}
