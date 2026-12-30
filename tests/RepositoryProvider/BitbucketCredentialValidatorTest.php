<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

require_once __DIR__ . '/BitbucketCredentialValidatorWordPressFunctions.php';
require_once __DIR__ . '/BitbucketCredentialValidationSecretsStub.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketArchivePreparer;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialValidationTransportError;
use RAN\Booster\Bitbucket\BitbucketCredentialValidator;
use RAN\Booster\Bitbucket\BitbucketProvider;
use RAN\Booster\Bitbucket\BitbucketReleases;
use RAN\Booster\Bitbucket\BitbucketRepositoryBrowser;
use RAN\Booster\Bitbucket\BitbucketWebhookLifecycle;
use RAN\Booster\Bitbucket\BitbucketWebhookNormalizer;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\ProviderBoundWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\Secrets\SecretsFile;
use RuntimeException;

final class BitbucketCredentialValidatorTest extends TestCase {

	private const EMAIL           = 'deploy@example.test';
	private const TOKEN           = 'bitbucket-validation-token-canary';
	private const RESPONSE_CANARY = 'bitbucket-response-body-canary';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Preserve the PHPUnit lifecycle override signature.
	protected function setUp(): void {
		parent::setUp();

		\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
			$this->response( 200, '{"pagelen":1,"values":[]}' )
		);
	}

	public function test_provider_delegates_validation_using_an_exact_scoped_basic_auth_request(): void {
		$secrets  = new BitbucketCredentialValidationSecretsStub( array( 'profile' => $this->credential() ) );
		$store    = new BitbucketProviderCredentialStore( $secrets );
		$loader   = new BitbucketCredentialLoader( $store );
		$api      = new BitbucketApiClient();
		$provider = new BitbucketProvider(
			credential_validator: new BitbucketCredentialValidator( $loader, $api ),
			browser: new BitbucketRepositoryBrowser( $loader, $api ),
			archives: new BitbucketArchivePreparer( $loader, $api ),
			webhooks: new BitbucketWebhookNormalizer(
				new ProviderBoundWebhookDeliveryEvidenceReader(
					ProviderCode::parse( 'bb' ),
					static fn (): ?AuthenticatedWebhookDeliveryEvidence => null,
					static fn (): bool => false
				)
			),
			releases: new BitbucketReleases( $loader, $api ),
			webhook_lifecycle: new BitbucketWebhookLifecycle( $loader, $api )
		);
		$result   = $provider->validate_credential( 'profile' );
		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();

		self::assertTrue( $result->is_valid() );
		self::assertNull( $result->get_display_message() );
		self::assertSame( array( array( 'bb', 'profile' ) ), $secrets->lookups );
		self::assertCount( 1, $requests );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/rockets-are-nostalgic?pagelen=1',
			$requests[0]['url']
		);
		self::assertSame( 15.0, $requests[0]['arguments']['timeout'] );
		self::assertSame( 0, $requests[0]['arguments']['redirection'] );
		self::assertSame( 262145, $requests[0]['arguments']['limit_response_size'] );
		self::assertTrue( $requests[0]['arguments']['reject_unsafe_urls'] );
		self::assertSame( 'application/json', $requests[0]['arguments']['headers']['Accept'] );
		self::assertSame( 'RAN-Booster', $requests[0]['arguments']['headers']['User-Agent'] );
		self::assertSame(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Assert the HTTP Basic wire value required by Bitbucket.
			'Basic ' . base64_encode( self::EMAIL . ':' . self::TOKEN ),
			$requests[0]['arguments']['headers']['Authorization']
		);
		self::assertStringNotContainsString( self::EMAIL, $requests[0]['url'] );
		self::assertStringNotContainsString( self::TOKEN, $requests[0]['url'] );
	}

	public function test_validator_forwards_named_request_budgets(): void {
		$result   = $this->validator( $this->secrets() )->validate_credential( credential_id: 'profile', timeout: 3.5, response_size: 12345 );
		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();

		self::assertTrue( $result->is_valid() );
		self::assertCount( 1, $requests );
		self::assertSame( 3.5, $requests[0]['arguments']['timeout'] );
		self::assertSame( 12346, $requests[0]['arguments']['limit_response_size'] );
	}

	public function test_missing_explicit_credential_never_falls_back_or_makes_a_request(): void {
		$secrets   = new BitbucketCredentialValidationSecretsStub( array() );
		$validator = $this->validator( $secrets );

		$blank   = $validator->validate_credential( ' ' );
		$missing = $validator->validate_credential( 'missing-profile' );

		self::assertFalse( $blank->is_valid() );
		self::assertFalse( $missing->is_valid() );
		self::assertSame( CredentialValidationResult::UNAVAILABLE, $blank->reason );
		self::assertSame( CredentialValidationResult::UNAVAILABLE, $missing->reason );
		self::assertSame( array( array( 'bb', 'missing-profile' ) ), $secrets->lookups );
		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
		self::assertSame(
			'The repository provider could not validate this credential. Try again later.',
			$missing->get_display_message()
		);
	}

	public function test_malformed_stored_credential_exception_becomes_a_fixed_safe_result(): void {
		$secrets = new SecretsFile(
			sys_get_temp_dir() . '/ran-booster-validator-missing-' . bin2hex( random_bytes( 8 ) ) . '.php',
			array(
				'RAN_BOOSTER_BB_TOKEN' => array(
					'workspace' => 'rockets-are-nostalgic',
					'email'     => 'credential-material-canary@example.test:smuggled',
					'token'     => self::TOKEN,
				),
			)
		);

		$result = $this->validator( $secrets )->validate_credential( 'constant' );

		self::assertFalse( $result->is_valid() );
		self::assertSame( CredentialValidationResult::UNAVAILABLE, $result->reason );
		self::assertSame(
			'The repository provider could not validate this credential. Try again later.',
			$result->get_display_message()
		);
		$this->assert_message_does_not_contain_credential_or_response_material( $result->get_display_message() );
		self::assertStringNotContainsString( 'credential-material-canary', (string) $result->get_display_message() );
		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
	}

	public function test_credential_store_failure_returns_unavailable_without_sending_http_or_leaking_message(): void {
		$secrets = new class( null, array() ) extends SecretsFile {
			/** @return array<string, mixed>|null */
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
				unset( $provider, $id );
				throw new RuntimeException( 'store-failure-secret-canary' );
			}
		};

		$result = $this->validator( $secrets )->validate_credential( 'profile' );

		self::assertFalse( $result->is_valid() );
		self::assertSame( CredentialValidationResult::UNAVAILABLE, $result->reason );
		self::assertSame(
			'The repository provider could not validate this credential. Try again later.',
			$result->get_display_message()
		);
		self::assertStringNotContainsString( 'store-failure-secret-canary', (string) $result->get_display_message() );
		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
	}

	public function test_programming_errors_from_credential_storage_are_not_hidden(): void {
		$secrets = new class( null, array() ) extends SecretsFile {
			/** @return array<string, mixed>|null */
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
				throw new \LogicException( 'programming-error-canary' );
			}
		};

		$this->expectException( \LogicException::class );
		$this->expectExceptionMessage( 'programming-error-canary' );

		$this->validator( $secrets )->validate_credential( 'profile' );
	}

	public function test_malformed_credential_records_fail_before_any_request(): void {
		$fixtures = array(
			'wrong provider'   => array_replace( $this->credential(), array( 'provider' => 'gh' ) ),
			'wrong kind'       => array_replace( $this->credential(), array( 'kind' => 'app-password' ) ),
			'bad workspace'    => $this->credential( 'invalid workspace', self::EMAIL, self::TOKEN ),
			'bad email'        => $this->credential( 'rockets-are-nostalgic', 'not-an-email', self::TOKEN ),
			'colon in email'   => $this->credential( 'rockets-are-nostalgic', 'deploy@example.test:smuggled', self::TOKEN ),
			'control in email' => $this->credential( 'rockets-are-nostalgic', "deploy@example.test\r", self::TOKEN ),
			'blank token'      => $this->credential( 'rockets-are-nostalgic', self::EMAIL, '   ' ),
			'control in token' => $this->credential( 'rockets-are-nostalgic', self::EMAIL, "token\nvalue" ),
		);

		foreach ( $fixtures as $name => $credential ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
				$this->response( 200, '{"values":[]}' )
			);
			$validator = $this->validator(
				new BitbucketCredentialValidationSecretsStub( array( 'profile' => $credential ) )
			);
			$result    = $validator->validate_credential( 'profile' );

			self::assertFalse( $result->is_valid(), $name );
			self::assertSame( CredentialValidationResult::UNAVAILABLE, $result->reason, $name );
			self::assertSame(
				'The repository provider could not validate this credential. Try again later.',
				$result->get_display_message(),
				$name
			);
			self::assertSame(
				array(),
				\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests(),
				$name
			);
		}
	}

	public function test_invalid_url_guard_throws_distinct_fixed_code_and_message_without_http(): void {
		\RAN\Booster\Bitbucket\bitbucket_credential_validation_parse_url_override( static fn (): false => false );

		try {
			$this->validator( $this->secrets() )->validate_credential( 'profile' );
			self::fail( 'Expected invalid API URL guard to throw instead of returning invalid_response.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 500, $exception->getCode() );
			self::assertSame( 'The Bitbucket API request URL is not allowed.', $exception->getMessage() );
			$this->assert_message_does_not_contain_credential_or_response_material( $exception->getMessage() );
		}

		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
	}

	public function test_transport_and_status_failures_use_only_fixed_safe_messages(): void {
		$fixtures = array(
			'transport'       => array(
				'response'       => new BitbucketCredentialValidationTransportError(),
				'reason'         => CredentialValidationResult::UNAVAILABLE,
				'failure_reason' => 'transport_other',
				'http_status'    => null,
				'source_code'    => null,
				'message'        => 'The Git provider could not be reached.',
			),
			'blocked by site' => array(
				'response'       => new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ),
				'reason'         => CredentialValidationResult::UNAVAILABLE,
				'failure_reason' => 'blocked_by_site',
				'http_status'    => null,
				'source_code'    => null,
				'message'        => 'This site blocks outbound requests to the Git provider.',
			),
			'other wp_error'  => array(
				'response'       => new BitbucketCredentialValidationTransportError( 'http_failure' ),
				'reason'         => CredentialValidationResult::UNAVAILABLE,
				'failure_reason' => 'transport_other',
				'http_status'    => null,
				'source_code'    => null,
				'message'        => 'The Git provider could not be reached.',
			),
			'401'             => array(
				'response'       => $this->response( 401, '{"error":"' . self::TOKEN . '"}' ),
				'reason'         => CredentialValidationResult::INVALID,
				'failure_reason' => 'credential_rejected',
				'http_status'    => 401,
				'source_code'    => null,
				'message'        => 'The Git provider rejected the credential.',
			),
			'403'             => array(
				'response'       => $this->response( 403, '{"error":"' . self::TOKEN . '"}' ),
				'reason'         => CredentialValidationResult::INVALID,
				'failure_reason' => 'permission_denied',
				'http_status'    => 403,
				'source_code'    => null,
				'message'        => 'The credential lacks permission for this request.',
			),
			'404'             => array(
				'response'       => $this->response( 404, '{"error":"' . self::TOKEN . '"}' ),
				'reason'         => CredentialValidationResult::INVALID,
				'failure_reason' => 'http_4xx_other',
				'http_status'    => 404,
				'source_code'    => null,
				'message'        => 'The Git provider refused the request.',
			),
			'301'             => array(
				'response'       => $this->response( 301, '{"error":"' . self::TOKEN . '"}' ),
				'reason'         => CredentialValidationResult::UNAVAILABLE,
				'failure_reason' => 'redirect_blocked',
				'http_status'    => 301,
				'source_code'    => null,
				'message'        => 'The Git provider redirected the request somewhere that is not allowed.',
			),
			'429'             => array(
				'response'       => $this->response( 429, '{"error":"' . self::TOKEN . '"}' ),
				'reason'         => CredentialValidationResult::RATE_LIMITED,
				'failure_reason' => 'rate_limited',
				'http_status'    => 429,
				'source_code'    => null,
				'message'        => 'The Git provider rate limit has been reached.',
			),
			'500'             => array(
				'response'       => $this->response( 500, '{"error":"' . self::TOKEN . '"}' ),
				'reason'         => CredentialValidationResult::UNAVAILABLE,
				'failure_reason' => 'http_5xx',
				'http_status'    => 500,
				'source_code'    => null,
				'message'        => 'The Git provider reported an error.',
			),
			'504'             => array(
				'response'       => $this->response( 504, '{"error":"' . self::TOKEN . '"}' ),
				'reason'         => CredentialValidationResult::UNAVAILABLE,
				'failure_reason' => 'http_5xx',
				'http_status'    => 504,
				'source_code'    => null,
				'message'        => 'The Git provider reported an error.',
			),
		);

		foreach ( $fixtures as $name => $fixture ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset( $fixture['response'] );
			$result = $this->validator( $this->secrets() )->validate_credential( 'profile' );

			self::assertFalse( $result->is_valid(), (string) $name );
			self::assertSame( $fixture['reason'], $result->reason, (string) $name );
			self::assertNotNull( $result->failure, (string) $name );
			self::assertSame( $fixture['failure_reason'], $result->failure->reason, (string) $name );
			self::assertSame( $fixture['http_status'], $result->failure->http_status, (string) $name );
			self::assertSame( $fixture['source_code'], $result->failure->source_code, (string) $name );
			self::assertSame( $fixture['message'], $result->get_display_message(), (string) $name );
			$this->assert_message_does_not_contain_credential_or_response_material( $result->get_display_message(), (string) $name );
		}
	}

	public function test_rate_limited_validation_carries_clamped_retry_headers_without_leaking_secrets(): void {
		$reset_at = time() + 180;
		\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
			$this->response(
				429,
				'{"error":"' . self::RESPONSE_CANARY . '"}',
				array(
					'Retry-After'       => '999999',
					'X-RateLimit-Reset' => (string) $reset_at,
				)
			)
		);

		$result = $this->validator( $this->secrets() )->validate_credential( 'profile' );

		self::assertSame( CredentialValidationResult::RATE_LIMITED, $result->reason );
		self::assertNotNull( $result->failure );
		self::assertSame( 'rate_limited', $result->failure->reason );
		self::assertSame( 429, $result->failure->http_status );
		self::assertSame( BitbucketApiClient::MAX_RETRY_AFTER, $result->failure->retry_after );
		self::assertSame( $reset_at, $result->failure->reset_at );
		self::assertStringContainsString( 'Try again in about', (string) $result->get_display_message() );
		$this->assert_message_does_not_contain_credential_or_response_material( $result->get_display_message() );

		// Hostile non-numeric header values are dropped instead of leaking into the failure.
		\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
			$this->response(
				429,
				'{"error":"' . self::RESPONSE_CANARY . '"}',
				array(
					'Retry-After'       => 'secret-' . self::TOKEN,
					'X-RateLimit-Reset' => 'invalid-' . self::RESPONSE_CANARY,
				)
			)
		);

		$hostile = $this->validator( $this->secrets() )->validate_credential( 'profile' );

		self::assertSame( CredentialValidationResult::RATE_LIMITED, $hostile->reason );
		self::assertNotNull( $hostile->failure );
		self::assertNull( $hostile->failure->retry_after );
		self::assertNull( $hostile->failure->reset_at );
		self::assertSame( 'The Git provider rate limit has been reached.', $hostile->get_display_message() );
		$this->assert_message_does_not_contain_credential_or_response_material( $hostile->get_display_message() );
	}

	public function test_expired_401_and_rate_limited_403_headers_classify_distinctly_without_leaks(): void {
		\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
			$this->response(
				401,
				'{"error":"' . self::RESPONSE_CANARY . '"}',
				array( 'WWW-Authenticate' => 'Bearer error="expired_token", error_description="' . self::TOKEN . '"' )
			)
		);
		$expired = $this->validator( $this->secrets() )->validate_credential( 'profile' );
		self::assertSame( CredentialValidationResult::INVALID, $expired->reason );
		self::assertNotNull( $expired->failure );
		self::assertSame( 'credential_expired', $expired->failure->reason );
		self::assertSame( 401, $expired->failure->http_status );
		self::assertSame( 'The credential has expired.', $expired->get_display_message() );
		$this->assert_message_does_not_contain_credential_or_response_material( $expired->get_display_message() );

		foreach ( array(
			'403 zero remaining' => array(
				array(
					'X-RateLimit-Remaining' => '0',
					'Retry-After'           => '120',
				),
				'rate_limited',
				120,
			),
			'403 retry-after'    => array(
				array( 'Retry-After' => '60' ),
				'rate_limited_secondary',
				60,
			),
		) as $context => [$headers, $expected_reason, $expected_retry] ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset(
				$this->response( 403, '{"error":"' . self::RESPONSE_CANARY . '"}', $headers )
			);
			$limited = $this->validator( $this->secrets() )->validate_credential( 'profile' );

			self::assertSame( CredentialValidationResult::RATE_LIMITED, $limited->reason, $context );
			self::assertNotNull( $limited->failure, $context );
			self::assertSame( $expected_reason, $limited->failure->reason, $context );
			self::assertSame( 403, $limited->failure->http_status, $context );
			self::assertSame( $expected_retry, $limited->failure->retry_after, $context );
			$this->assert_message_does_not_contain_credential_or_response_material( $limited->get_display_message(), $context );
		}
	}

	public function test_malformed_http_responses_fail_safely(): void {
		$responses = array(
			null,
			false,
			123,
			'malformed-' . self::RESPONSE_CANARY,
			array(),
			array(
				'response' => 'malformed-' . self::RESPONSE_CANARY,
				'body'     => self::RESPONSE_CANARY,
			),
			array(
				'response' => array( 'code' => '200' ),
				'body'     => self::RESPONSE_CANARY,
			),
			array(
				'response' => array( 'code' => 200 ),
				'body'     => array( self::RESPONSE_CANARY ),
			),
		);

		foreach ( $responses as $response ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset( $response );
			$result = $this->validator( $this->secrets() )->validate_credential( 'profile' );

			self::assertFalse( $result->is_valid() );
			self::assertSame(
				'The repository provider returned an invalid credential-validation response.',
				$result->get_display_message()
			);
			$this->assert_message_does_not_contain_credential_or_response_material( $result->get_display_message() );
		}
	}

	public function test_successful_status_requires_a_repository_list_json_shape(): void {
		$fixtures = array(
			'',
			'not-json-' . self::RESPONSE_CANARY,
			'[]',
			'{"values":"' . self::RESPONSE_CANARY . '"}',
			'{"values":{"0":{"slug":"' . self::RESPONSE_CANARY . '"}}}',
			'{"pagelen":1,"error":"' . self::RESPONSE_CANARY . '"}',
		);

		foreach ( $fixtures as $body ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset( $this->response( 200, $body ) );
			$result = $this->validator( $this->secrets() )->validate_credential( 'profile' );

			self::assertFalse( $result->is_valid(), $body );
			self::assertSame(
				'The repository provider returned an invalid credential-validation response.',
				$result->get_display_message(),
				$body
			);
			$this->assert_message_does_not_contain_credential_or_response_material( $result->get_display_message(), $body );
		}
	}

	/** @return iterable<string, array{string, ?string, ?string, string, string}> */
	public static function access_token_validation_cases(): iterable {
		yield 'workspace' => array( 'workspace-access-token', null, null, 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=1', '{"pagelen":1,"values":[]}' );
		yield 'project' => array( 'project-access-token', 'project', 'PROJ_1', 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=1&q=project.key%3D%22PROJ_1%22', '{"pagelen":1,"values":[]}' );
		yield 'repository' => array( 'repository-access-token', 'repository', 'my-plugin', 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin?fields=uuid%2Cfull_name', '{"uuid":"{repo-uuid}","full_name":"ACME/MY-PLUGIN"}' );
	}

	#[DataProvider( 'access_token_validation_cases' )]
	public function test_validates_resource_scoped_access_tokens_with_bearer_header( string $kind, ?string $scope_key, ?string $scope_value, string $expected_url, string $body ): void {
		$token   = 'ATCTT3' . str_repeat( '0a1b', 8 );
		$secrets = new BitbucketCredentialValidationSecretsStub( array( 'profile' => $this->access_token_material( $kind, $token, $scope_key, $scope_value ) ) );
		\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset( $this->response( 200, $body ) );
		$result   = $this->validator( $secrets )->validate_credential( 'profile' );
		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();

		self::assertTrue( $result->is_valid() );
		self::assertCount( 1, $requests );
		self::assertSame( $expected_url, $requests[0]['url'] );
		self::assertSame( 'Bearer ' . $token, $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( 0, $requests[0]['arguments']['redirection'] );
	}

	public function test_repository_access_token_validation_rejects_mismatched_repository_payload(): void {
		$secrets = new BitbucketCredentialValidationSecretsStub( array( 'profile' => $this->access_token_material( 'repository-access-token', 'ATCTT3' . str_repeat( '0a1b', 7 ) . '02', 'repository', 'my-plugin' ) ) );
		foreach ( array( '{"values":[]}', '{"uuid":"","full_name":"acme/my-plugin"}', '{"uuid":"{id}","full_name":"acme/other"}' ) as $body ) {
			\RAN\Booster\Bitbucket\bitbucket_credential_validation_http_reset( $this->response( 200, $body ) );
			self::assertSame( CredentialValidationResult::INVALID_RESPONSE, $this->validator( $secrets )->validate_credential( 'profile' )->reason, $body );
		}
	}

	/** @return array<string, mixed> */
	private function access_token_material( string $kind, string $token, ?string $scope_key = null, ?string $scope_value = null ): array {
		$configuration = array( 'workspace' => 'acme' );
		if ( null !== $scope_key && null !== $scope_value ) {
			$configuration[ $scope_key ] = $scope_value;
		}
		return array(
			'provider'      => 'bb',
			'kind'          => $kind,
			'configuration' => $configuration,
			'secret'        => $token,
		);
	}

	/** @return array<string, mixed> */
	private function credential(
		string $workspace = 'rockets-are-nostalgic',
		string $email = self::EMAIL,
		string $token = self::TOKEN
	): array {
		return array(
			'provider'      => 'bb',
			'kind'          => 'api-token',
			'configuration' => array(
				'workspace' => $workspace,
				'email'     => $email,
			),
			'secret'        => $token,
		);
	}

	private function secrets(): BitbucketCredentialValidationSecretsStub {
		return new BitbucketCredentialValidationSecretsStub( array( 'profile' => $this->credential() ) );
	}

	private function validator( SecretsFile $secrets ): BitbucketCredentialValidator {
		return new BitbucketCredentialValidator(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $secrets ) ),
			new BitbucketApiClient()
		);
	}

	/**
	 * @param array<string, mixed> $headers Optional HTTP response headers.
	 * @return array<string, mixed>
	 */
	private function response( int $status, string $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => $body,
			'headers'  => $headers,
		);
	}

	private function assert_message_does_not_contain_credential_or_response_material( ?string $message, string $context = '' ): void {
		self::assertNotNull( $message, $context );

		self::assertStringNotContainsString( self::TOKEN, $message, $context );
		self::assertStringNotContainsString( self::EMAIL, $message, $context );
		self::assertStringNotContainsString( self::RESPONSE_CANARY, $message, $context );
	}
}
