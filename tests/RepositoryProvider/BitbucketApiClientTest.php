<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

require_once __DIR__ . '/BitbucketCredentialValidatorWordPressFunctions.php';
require_once __DIR__ . '/BitbucketCredentialValidationSecretsStub.php';

use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketApiException;
use RAN\Booster\Bitbucket\BitbucketCredential;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialValidationTransportError;

final class BitbucketApiClientTest extends TestCase {

	private const EMAIL = 'deploy@example.test';
	private const TOKEN = 'bitbucket-api-client-token-canary';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Preserve the PHPUnit lifecycle override signature.
	protected function setUp(): void {
		parent::setUp();

		\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
			$this->response( 200, '{"values":[]}' )
		);
	}

	public function test_anonymous_repository_request_uses_the_bounded_transport_without_authorization(): void {
		$response = ( new BitbucketApiClient() )->get(
			'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic?pagelen=10'
		);
		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();

		self::assertSame( 200, $response->get_status() );
		self::assertSame( '{"values":[]}', $response->get_body() );
		self::assertCount( 1, $requests );
		self::assertArrayNotHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertSame( 0, $requests[0]['arguments']['redirection'] );
		self::assertSame( 262145, $requests[0]['arguments']['limit_response_size'] );
		self::assertTrue( $requests[0]['arguments']['reject_unsafe_urls'] );
	}

	public function test_opaque_repository_pagination_url_passes_through_the_same_policy_and_credential(): void {
		$url        = 'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic/repo.name?after=opaque%3Acursor&pagelen=10';
		$credential = $this->credential();

		( new BitbucketApiClient() )->get( url: $url, credential: $credential, timeout: 2.5, response_size: 17 );

		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();

		self::assertCount( 1, $requests );
		self::assertSame( $url, $requests[0]['url'] );
		self::assertSame( 2.5, $requests[0]['arguments']['timeout'] );
		self::assertSame( 18, $requests[0]['arguments']['limit_response_size'] );
		self::assertSame(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Assert the HTTP Basic wire value required by Bitbucket.
			'Basic ' . base64_encode( self::EMAIL . ':' . self::TOKEN ),
			$requests[0]['arguments']['headers']['Authorization']
		);
	}

	public function test_rejects_non_repository_and_hostile_urls_before_sending_credentials(): void {
		$urls = array(
			'http://api.bitbucket.org/2.0/repositories/workspace',
			'https://api.bitbucket.org./2.0/repositories/workspace',
			'https://api.bitbucket.org.evil.test/2.0/repositories/workspace',
			'https://api.bitbucket.org@evil.test/2.0/repositories/workspace',
			'https://user:pass@api.bitbucket.org/2.0/repositories/workspace',
			'https://api.bitbucket.org:443/2.0/repositories/workspace',
			'https://api.bitbucket.org/2.0/repositories/workspace#fragment',
			'https://api.bitbucket.org/2.0/repositories/workspace?access_token=secret',
			'https://api.bitbucket.org/2.0/repositories/workspace?%61pi_token=secret',
			'https://api.bitbucket.org/2.0/repositories/workspace?token%5Bvalue%5D=secret',
			'https://api.bitbucket.org/2.0/repositories/workspace?email=deploy%40example.test',
			'https://api.bitbucket.org/2.0/repositories/workspace?authorization=secret',
			'https://api.bitbucket.org/2.0/repositories/workspace%5Coutside',
			'https://api.bitbucket.org/2.0/repositories/workspace\\outside',
			'https://api.bitbucket.org/2.0/repositories/workspace/%2e%2e/users',
			'https://api.bitbucket.org/2.0/repositories/workspace/%252e%252e/users',
			'https://api.bitbucket.org/2.0/repositories/workspace%2f..%2fusers',
			'https://api.bitbucket.org/2.0/repositories/workspace/../users',
			'https://api.bitbucket.org/2.0/repositories/workspace/./users',
			'https://api.bitbucket.org/2.0/repositories/workspace/.//users',
			'https://api.bitbucket.org/2.0/repositories/workspace//users',
			'https://api.bitbucket.org/2.0/repositories/workspace/users/',
			'https://api.bitbucket.org/2.0/repositories/workspace%00evil',
			'https://api.bitbucket.org/2.0/repositories/workspace%1Fevil',
			'https://api.bitbucket.org/2.0/users/workspace',
			'https://api.bitbucket.org/2.0/workspaces/workspace',
			'https://api.bitbucket.org/2.0/repositories',
			'https://api.bitbucket.org/1.0/repositories/workspace',
			"https://api.bitbucket.org/2.0/repositories/workspace\n",
		);

		foreach ( $urls as $url ) {
			try {
				( new BitbucketApiClient() )->get( $url, $this->credential() );
				self::fail( 'Expected the hostile Bitbucket URL to be rejected: ' . $url );
			} catch ( BitbucketApiException $exception ) {
				self::assertSame( BitbucketApiException::INVALID_URL, $exception->get_reason(), $url );
				self::assertSame( 'The Bitbucket API request URL is not allowed.', $exception->getMessage(), $url );
				self::assertStringNotContainsString( self::TOKEN, $exception->getMessage(), $url );
			}
		}

		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
	}

	public function test_rejects_widened_credential_parameters_case_insensitively_and_unlisted_endpoint_parameters(): void {
		$credential_parameters = array(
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

		$urls = array();
		foreach ( $credential_parameters as $parameter ) {
			$mixed   = ucfirst( $parameter );
			$upper   = strtoupper( $parameter );
			$encoded = '%' . strtoupper( bin2hex( $parameter[0] ) ) . substr( $parameter, 1 );
			$urls[]  = 'https://api.bitbucket.org/2.0/repositories/workspace?' . $parameter . '=secret';
			$urls[]  = 'https://api.bitbucket.org/2.0/repositories/workspace?pagelen=100&' . $mixed . '=secret';
			$urls[]  = 'https://api.bitbucket.org/2.0/repositories/workspace?after=cursor&' . $upper . '=secret';
			$urls[]  = 'https://api.bitbucket.org/2.0/repositories/workspace?' . $encoded . '=secret';
			$urls[]  = 'https://api.bitbucket.org/2.0/repositories/workspace?' . $mixed . '%5B0%5D=secret';
			$urls[]  = 'https://api.bitbucket.org/2.0/repositories/workspace/repo/commit/0123456789abcdef0123456789abcdef01234567?fields=hash&' . $parameter . '=secret';
		}

		$urls = array_merge(
			$urls,
			array(
				'https://api.bitbucket.org/2.0/repositories/workspace?q=name~%22foo%22',
				'https://api.bitbucket.org/2.0/repositories/workspace?q=project.key%3D%22PROJ%22%20OR%201%3D1',
				'https://api.bitbucket.org/2.0/repositories/workspace?q=project.key%3D%22PROJ%22&q=project.key%3D%22OTHER%22',
				'https://api.bitbucket.org/2.0/repositories/workspace?q=project.key%3D%22bad-key%22',
				'https://api.bitbucket.org/2.0/repositories/workspace?q=project.key%3D%22' . str_repeat( 'A', 65 ) . '%22',
				'https://api.bitbucket.org/2.0/repositories/workspace?Q=project.key%3D%22PROJ%22',
				'https://api.bitbucket.org/2.0/repositories/workspace?%71=project.key%3D%22PROJ%22',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo?q=project.key%3D%22PROJ%22',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/downloads?q=project.key%3D%22PROJ%22',
				'https://api.bitbucket.org/2.0/repositories/workspace?unexpected=1',
				'https://api.bitbucket.org/2.0/repositories/workspace?PageLen=10',
				'https://api.bitbucket.org/2.0/repositories/workspace?%66ields=uuid',
				'https://api.bitbucket.org/2.0/repositories/workspace?fields%5B0%5D=uuid',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/commit/0123456789abcdef0123456789abcdef01234567?after=cursor',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/refs/branches/main?pagelen=10',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/refs/tags/v1.0.0?page=2',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/unknown?fields=uuid',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo?format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/commit/0123456789abcdef0123456789abcdef01234567?format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567?format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/main/packages/plugin?format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789ABCDEF0123456789ABCDEF01234567/packages/plugin?format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/plugin?format=raw',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/plugin?format=META',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/plugin?format=',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/plugin?format',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/plugin?format=meta&format=raw',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/plugin?Format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/plugin?format=meta&pagelen=10',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/../secret?format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/%2e%2e/secret?format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages//plugin?format=meta',
				'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/plugin%00?format=meta',
			)
		);

		$client     = new BitbucketApiClient();
		$credential = $this->credential();

		foreach ( $urls as $url ) {
			try {
				$client->get( $url, $credential );
				self::fail( 'Expected the blocked Bitbucket query parameter URL to be rejected: ' . $url );
			} catch ( BitbucketApiException $exception ) {
				self::assertSame( BitbucketApiException::INVALID_URL, $exception->get_reason(), $url );
				self::assertSame( 'The Bitbucket API request URL is not allowed.', $exception->getMessage(), $url );
				self::assertStringNotContainsString( self::TOKEN, $exception->getMessage(), $url );
			}
		}

		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
	}

	public function test_allows_known_query_parameters_for_each_bitbucket_endpoint(): void {
		$urls = array(
			'https://api.bitbucket.org/2.0/repositories/workspace?pagelen=100&fields=values.uuid%2Cnext&after=opaque%3Acursor&page=2',
			'https://api.bitbucket.org/2.0/repositories/workspace?pagelen=1&q=project.key%3D%22PROJ_1%22',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo?fields=uuid%2Cfull_name',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo/commit/0123456789abcdef0123456789abcdef01234567?fields=hash',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo/refs/branches/feature/test?fields=name',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo/refs/tags/v1.0.0?fields=name',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo/refs/tags?pagelen=100&sort=-target.date&fields=values.name',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo/downloads?pagelen=100&fields=values.name',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo/hooks?pagelen=100&page=2&after=opaque%3Acursor',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo/hooks/%7B5a314489-3bbb-4914-9568-01ee989751e1%7D',
			'https://api.bitbucket.org/2.0/repositories/workspace/repo/src/0123456789abcdef0123456789abcdef01234567/packages/My%20Plugin?format=meta&fields=type%2Cpath%2Ccommit.hash%2Ccommit.repository.uuid%2Ccommit.repository.full_name',
		);

		$client = new BitbucketApiClient();
		foreach ( $urls as $url ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
				$this->response( 200, '{"values":[]}' )
			);
			$response = $client->get( $url );
			self::assertSame( 200, $response->get_status(), $url );
			self::assertCount( 1, \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests(), $url );
		}
	}

	public function test_transport_and_malformed_responses_become_fixed_safe_exceptions(): void {
		$fixtures = array(
			array(
				'response' => new BitbucketCredentialValidationTransportError( '' ),
				'reason'   => BitbucketApiException::TRANSPORT_ERROR,
				'message'  => 'Bitbucket could not be reached.',
			),
			array(
				'response' => new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ),
				'reason'   => BitbucketApiException::BLOCKED_BY_SITE,
				'message'  => 'This site blocked the Bitbucket API request.',
			),
			array(
				'response' => new BitbucketCredentialValidationTransportError( 'local_policy_canary' ),
				'reason'   => BitbucketApiException::TRANSPORT_ERROR,
				'message'  => 'Bitbucket could not be reached.',
			),
			array(
				'response' => new BitbucketCredentialValidationTransportError( 'http_failure' ),
				'reason'   => BitbucketApiException::TRANSPORT_ERROR,
				'message'  => 'Bitbucket could not be reached.',
			),
			array(
				'response' => new BitbucketCredentialValidationTransportError(),
				'reason'   => BitbucketApiException::TRANSPORT_ERROR,
				'message'  => 'Bitbucket could not be reached.',
			),
			array(
				'response' => array(
					'response' => array( 'code' => 200 ),
					'body'     => array( self::TOKEN ),
				),
				'reason'   => BitbucketApiException::INVALID_RESPONSE,
				'message'  => 'Bitbucket returned an invalid API response.',
			),
		);

		foreach ( array(
			null,
			false,
			42,
			self::TOKEN,
			new \stdClass(),
			array(),
			array(
				'response' => 42,
				'body'     => '',
			),
			array(
				'response' => array( 'code' => '200' ),
				'body'     => '',
			),
		) as $malformed ) {
			$fixtures[] = array(
				'response' => $malformed,
				'reason'   => BitbucketApiException::INVALID_RESPONSE,
				'message'  => 'Bitbucket returned an invalid API response.',
			);
		}

		foreach ( $fixtures as $fixture ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset( $fixture['response'] );

			try {
				( new BitbucketApiClient() )->get(
					'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic',
					$this->credential()
				);
				self::fail( 'Expected a safe Bitbucket API exception.' );
			} catch ( BitbucketApiException $exception ) {
				self::assertSame( $fixture['reason'], $exception->get_reason() );
				self::assertSame( $fixture['message'], $exception->getMessage() );
				self::assertStringNotContainsString( self::TOKEN, $exception->getMessage() );
			}
		}
	}

	public function test_credential_exposes_only_workspace_and_authorization_application(): void {
		$credential = $this->credential();
		$reflection = new \ReflectionClass( $credential );
		$methods    = array_map(
			static fn ( \ReflectionMethod $method ): string => $method->getName(),
			$reflection->getMethods( \ReflectionMethod::IS_PUBLIC )
		);

		self::assertSame( 'rockets-are-nostalgic', $credential->get_workspace() );
		self::assertContains( 'get_workspace', $methods );
		self::assertContains( 'authorize', $methods );
		self::assertNotContains( 'getToken', $methods );
		self::assertNotContains( 'getEmail', $methods );
		self::assertNotContains( '__toString', $methods );

		foreach ( $reflection->getProperties() as $property ) {
			$value = $property->getValue( $credential );

			if ( is_string( $value ) ) {
				self::assertStringNotContainsString( self::TOKEN, $value );
			}
		}
	}

	public function test_rate_limit_headers_are_parsed_clamped_and_screened_as_typed_ints_only(): void {
		$now = 1765850000;

		\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
			array(
				'response' => array( 'code' => 429 ),
				'body'     => '{"error":"rate limited"}',
				'headers'  => array(
					'Retry-After'       => '120',
					'X-RateLimit-Reset' => '1765850600',
					'Authorization'     => 'Basic ' . self::TOKEN,
				),
			)
		);

		$response = ( new BitbucketApiClient() )->get(
			'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic?pagelen=1'
		);

		self::assertSame( 429, $response->get_status() );
		self::assertSame( 120, $response->get_retry_after() );
		self::assertSame( 1765850600, $response->get_rate_limit_reset_at() );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Verify raw response headers and secrets are never retained on BitbucketApiResponse.
		self::assertStringNotContainsString( self::TOKEN, serialize( $response ) );

		// Clamping, leading zeros, multiple header values, and IMF-fixdate relative to $now.
		self::assertSame(
			BitbucketApiClient::MAX_RETRY_AFTER,
			BitbucketApiClient::parse_retry_after( array( 'headers' => array( 'retry-after' => '999999' ) ), $now )
		);
		self::assertSame(
			BitbucketApiClient::MAX_RETRY_AFTER,
			BitbucketApiClient::parse_retry_after( array( 'headers' => array( 'retry-after' => '99999999999999999999999999999' ) ), $now )
		);
		self::assertSame(
			45,
			BitbucketApiClient::parse_retry_after( array( 'headers' => array( 'Retry-After' => '00045' ) ), $now )
		);
		self::assertSame(
			300,
			BitbucketApiClient::parse_retry_after( array( 'headers' => array( 'Retry-After' => array( '60', '300', 'invalid' ) ) ), $now )
		);
		self::assertSame(
			180,
			BitbucketApiClient::parse_retry_after(
				array( 'headers' => array( 'Retry-After' => gmdate( 'D, d M Y H:i:s \G\M\T', $now + 180 ) ) ),
				$now
			)
		);
		self::assertSame(
			BitbucketApiClient::MAX_RETRY_AFTER,
			BitbucketApiClient::parse_retry_after(
				array( 'headers' => array( 'Retry-After' => gmdate( 'D, d M Y H:i:s \G\M\T', $now + 200000 ) ) ),
				$now
			)
		);
		self::assertNull(
			BitbucketApiClient::parse_retry_after(
				array( 'headers' => array( 'Retry-After' => gmdate( 'D, d M Y H:i:s \G\M\T', $now - 10 ) ) ),
				$now
			)
		);

		// Non-numeric, zero, negative, float, and secret-carrying values are rejected cleanly.
		foreach ( array( '', '0', '000', '-10', '12.5', '60s', 'soon', '60; token=' . self::TOKEN, self::TOKEN ) as $invalid ) {
			self::assertNull(
				BitbucketApiClient::parse_retry_after( array( 'headers' => array( 'Retry-After' => $invalid ) ), $now ),
				$invalid
			);
			self::assertNull(
				BitbucketApiClient::parse_rate_limit_reset_at( array( 'headers' => array( 'X-RateLimit-Reset' => $invalid ) ) ),
				$invalid
			);
		}

		// Overflowing Unix timestamps and undocumented IETF RateLimit-Reset are rejected.
		self::assertNull(
			BitbucketApiClient::parse_rate_limit_reset_at(
				array( 'headers' => array( 'X-RateLimit-Reset' => '99999999999999999999999999999' ) )
			)
		);
		self::assertNull(
			BitbucketApiClient::parse_rate_limit_reset_at(
				array( 'headers' => array( 'RateLimit-Reset' => '1765850900' ) )
			)
		);
	}

	public function test_rate_limit_remaining_and_www_authenticate_headers_parse_as_typed_values_only(): void {
		self::assertSame( 0, BitbucketApiClient::parse_rate_limit_remaining( array( 'headers' => array( 'X-RateLimit-Remaining' => '0' ) ) ) );
		self::assertSame( 0, BitbucketApiClient::parse_rate_limit_remaining( array( 'headers' => array( 'X-RateLimit-Remaining' => '000' ) ) ) );
		self::assertSame( 42, BitbucketApiClient::parse_rate_limit_remaining( array( 'headers' => array( 'X-RateLimit-Remaining' => '0042' ) ) ) );
		self::assertSame( 0, BitbucketApiClient::parse_rate_limit_remaining( array( 'headers' => array( 'X-RateLimit-Remaining' => '10, 0' ) ) ) );
		self::assertSame( 0, BitbucketApiClient::parse_rate_limit_remaining( array( 'headers' => array( 'X-RateLimit-Remaining' => array( '50', '0' ) ) ) ) );
		self::assertSame( 25, BitbucketApiClient::parse_rate_limit_remaining( array( 'headers' => array( 'X-RateLimit-Remaining' => array( 'invalid', '25' ) ) ) ) );

		foreach ( array( '', '-1', '1.5', 'zero', '0; token=' . self::TOKEN, '99999999999999999999999999999' ) as $invalid ) {
			self::assertNull(
				BitbucketApiClient::parse_rate_limit_remaining( array( 'headers' => array( 'X-RateLimit-Remaining' => $invalid ) ) ),
				$invalid
			);
		}

		self::assertTrue(
			BitbucketApiClient::parse_www_authenticate_expired(
				array( 'headers' => array( 'WWW-Authenticate' => 'Bearer realm="api", error="expired_token"' ) )
			)
		);
		self::assertTrue(
			BitbucketApiClient::parse_www_authenticate_expired(
				array( 'headers' => array( 'WWW-Authenticate' => 'Bearer error="invalid_token", error_description="The access token expired; secret=' . self::TOKEN . '"' ) )
			)
		);

		foreach ( array(
			'',
			'Basic realm="Bitbucket.org HTTP"',
			'Basic realm="expired"',
			'Bearer realm="api", error="invalid_token"',
			'Bearer error="insufficient_scope", error_description="expired"',
			"Bearer error=\"expired_token\"\n" . self::TOKEN,
			'Bearer error="expired_token", realm="' . str_repeat( 'x', 2048 ) . '"',
		) as $non_expired ) {
			self::assertFalse(
				BitbucketApiClient::parse_www_authenticate_expired( array( 'headers' => array( 'WWW-Authenticate' => $non_expired ) ) ),
				$non_expired
			);
		}

		$cases = array(
			'401 expired'       => array(
				401,
				array( 'WWW-Authenticate' => 'Bearer error="expired_token", error_description="' . self::TOKEN . '"' ),
				'credential_expired',
				null,
				null,
				false,
			),
			'403 primary limit' => array(
				403,
				array(
					'X-RateLimit-Remaining' => '0',
					'Retry-After'           => '90',
					'X-RateLimit-Reset'     => '1765850600',
				),
				'rate_limited',
				90,
				1765850600,
				true,
			),
			'403 secondary'     => array(
				403,
				array( 'Retry-After' => '45' ),
				'rate_limited_secondary',
				45,
				null,
				true,
			),
			'429 secondary'     => array(
				429,
				array(
					'X-RateLimit-Remaining' => '25',
					'Retry-After'           => '30',
				),
				'rate_limited_secondary',
				30,
				null,
				true,
			),
		);

		foreach ( $cases as $context => [$status, $headers, $reason, $retry_after, $reset_at, $limited] ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
				array(
					'response' => array( 'code' => $status ),
					'body'     => '{"error":"' . $context . '"}',
					'headers'  => $headers,
				)
			);
			$response = ( new BitbucketApiClient() )->get( 'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic?pagelen=1' );
			$failure  = $response->to_provider_failure();

			self::assertSame( $limited, $response->is_rate_limited(), $context );
			self::assertNotNull( $failure, $context );
			self::assertSame( $reason, $failure->reason, $context );
			self::assertSame( $status, $failure->http_status, $context );
			self::assertSame( $retry_after, $failure->retry_after, $context );
			self::assertSame( $reset_at, $failure->reset_at, $context );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Verify raw response headers and secrets are never retained on BitbucketApiResponse.
			self::assertStringNotContainsString( self::TOKEN, serialize( $response ), $context );
		}
	}

	public function test_hook_scoped_write_requests_enforce_strict_methods_paths_and_json_headers(): void {
		$client     = new BitbucketApiClient();
		$credential = $this->credential();
		$hook_uuid  = '%7B5a314489-3bbb-4914-9568-01ee989751e1%7D';
		$hooks_url  = 'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic/plugin/hooks';
		$hook_url   = $hooks_url . '/' . $hook_uuid;
		$payload    = '{"active":true}';

		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->response( 201, '{"uuid":"{5a314489-3bbb-4914-9568-01ee989751e1}"}' ),
				$this->response( 200, '{"uuid":"{5a314489-3bbb-4914-9568-01ee989751e1}"}' ),
				$this->response( 204, '' ),
			)
		);

		self::assertSame( 201, $client->request( 'POST', $hooks_url, $credential, $payload )->get_status() );
		self::assertSame( 200, $client->request( 'PUT', $hook_url, $credential, $payload )->get_status() );
		self::assertSame( 204, $client->request( 'DELETE', $hook_url, $credential )->get_status() );

		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();
		self::assertCount( 3, $requests );
		self::assertSame( 'POST', $requests[0]['arguments']['method'] );
		self::assertSame( 'application/json', $requests[0]['arguments']['headers']['Content-Type'] );
		self::assertSame( $payload, $requests[0]['arguments']['body'] );
		self::assertSame( 'PUT', $requests[1]['arguments']['method'] );
		self::assertSame( 'application/json', $requests[1]['arguments']['headers']['Content-Type'] );
		self::assertSame( 'DELETE', $requests[2]['arguments']['method'] );
		self::assertArrayNotHasKey( 'body', $requests[2]['arguments'] );
		self::assertArrayNotHasKey( 'Content-Type', $requests[2]['arguments']['headers'] );

		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array() );
		$rejected = array(
			array( 'PATCH', $hook_url, $payload ),
			array( 'POST', $hooks_url, null ),
			array( 'PUT', $hook_url, null ),
			array( 'DELETE', $hook_url, $payload ),
			array( 'GET', $hooks_url, $payload ),
			array( 'POST', $hook_url, $payload ),
			array( 'POST', $hooks_url . '?pagelen=1', $payload ),
			array( 'POST', 'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic/plugin', $payload ),
			array( 'PUT', $hooks_url, $payload ),
			array( 'PUT', $hooks_url . '/5a314489-3bbb-4914-9568-01ee989751e1', $payload ),
			array( 'PUT', $hooks_url . '/%7B5A314489-3BBB-4914-9568-01EE989751E1%7D', $payload ),
			array( 'DELETE', $hooks_url . '/not-a-uuid', null ),
			array( 'DELETE', $hook_url . '?fields=uuid', null ),
			array( 'DELETE', 'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic/plugin/downloads/file.zip', null ),
		);
		foreach ( $rejected as [$method, $url, $body] ) {
			try {
				$client->request( $method, $url, $credential, $body );
				self::fail( 'Expected disallowed request to fail: ' . $method . ' ' . $url );
			} catch ( BitbucketApiException $exception ) {
				self::assertSame( BitbucketApiException::INVALID_URL, $exception->get_reason(), $method . ' ' . $url );
			}
		}
		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
	}

	private function credential(): BitbucketCredential {
		$secrets = new BitbucketCredentialValidationSecretsStub(
			array(
				'profile' => array(
					'provider'      => 'bb',
					'kind'          => 'api-token',
					'configuration' => array(
						'workspace' => 'rockets-are-nostalgic',
						'email'     => self::EMAIL,
					),
					'secret'        => self::TOKEN,
				),
			)
		);

		return ( new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $secrets ) ) )->load( credential_id: 'profile' );
	}

	/** @return array<string, mixed> */
	private function response( int $status, string $body ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => $body,
		);
	}
}
