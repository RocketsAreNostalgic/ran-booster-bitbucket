<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

require_once __DIR__ . '/BitbucketCredentialValidatorWordPressFunctions.php';

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketArchivePreparer;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialValidationTransportError;
use RAN\Booster\Bitbucket\BitbucketCredentialValidator;
use RAN\Booster\Bitbucket\BitbucketDiagnostics;
use RAN\Booster\Bitbucket\BitbucketProvider;
use RAN\Booster\Bitbucket\BitbucketReleases;
use RAN\Booster\Bitbucket\BitbucketRepositoryBrowser;
use RAN\Booster\Bitbucket\BitbucketWebhookLifecycle;
use RAN\Booster\Bitbucket\BitbucketWebhookNormalizer;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\ProviderBoundWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\Secrets\SecretsFile;
use RAN\UpdaterSupport\V1\FailureText;
use RuntimeException;

final class BitbucketDiagnosticsBoundaryTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Preserve the PHPUnit lifecycle override signature.
	protected function setUp(): void {
		parent::setUp();

		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array() );
	}

	public function test_credential_loader_accepts_only_the_provider_bound_store(): void {
		$parameter = ( new \ReflectionMethod( BitbucketCredentialLoader::class, '__construct' ) )->getParameters()[0] ?? null;

		self::assertNotNull( $parameter );
		self::assertSame( ProviderCredentialStore::class, (string) $parameter->getType() );
	}

	public function test_provider_and_diagnostics_expose_no_logging_dependency(): void {
		$provider_types   = array_map(
			static fn ( \ReflectionParameter $parameter ): string => (string) $parameter->getType(),
			( new \ReflectionMethod( BitbucketProvider::class, '__construct' ) )->getParameters()
		);
		$diagnostic_types = array_map(
			static fn ( \ReflectionParameter $parameter ): string => (string) $parameter->getType(),
			( new \ReflectionMethod( BitbucketDiagnostics::class, '__construct' ) )->getParameters()
		);

		self::assertNotContains( 'RAN\\AddOn\\Logging\\LoggingFacade', $provider_types );
		self::assertNotContains( 'RAN\\AddOn\\Logging\\LoggingFacade', $diagnostic_types );
	}

	public function test_non_success_diagnostics_remain_bounded_typed_results(): void {
		$secrets  = new BitbucketCredentialValidationSecretsStub( array() );
		$store    = new BitbucketProviderCredentialStore( $secrets );
		$loader   = new BitbucketCredentialLoader( $store );
		$api      = new BitbucketApiClient();
		$provider = new BitbucketProvider(
			new BitbucketCredentialValidator( $loader, $api ),
			new BitbucketRepositoryBrowser( $loader, $api ),
			new BitbucketArchivePreparer( $loader, $api ),
			new BitbucketWebhookNormalizer(
				new ProviderBoundWebhookDeliveryEvidenceReader(
					ProviderCode::parse( 'bb' ),
					static fn (): ?AuthenticatedWebhookDeliveryEvidence => null,
					static fn (): bool => false
				)
			),
			new BitbucketReleases( $loader, $api ),
			new BitbucketWebhookLifecycle( $loader, $api )
		);

		$results = $provider->get_provider_diagnostics()->diagnose( new ProviderDiagnosticRequest() );

		self::assertSame( array( 'bb.credential.not_configured', 'bb.repository.not_configured' ), array_column( $results, 'code' ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Negative boundary test searches serialized results for credential leakage; no untrusted data is unserialized.
		self::assertStringNotContainsString( 'token', serialize( $results ) );
	}

	public function test_unexpected_diagnostic_failures_carry_throwable_class_and_code_without_leaking_messages(): void {
		$credential_error = new LogicException( 'credential-secret-canary', 71 );
		$repository_error = new LogicException( 'repository-secret-canary', 72 );
		$secrets          = new class( $credential_error, $repository_error ) extends SecretsFile {
			private int $calls = 0;

			public function __construct(
				private LogicException $credential_error,
				private LogicException $repository_error
			) {
				parent::__construct( null, array() );
			}

			/** @return array<string, mixed> */
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): array {
				unset( $provider, $id );
				++$this->calls;
				throw 1 === $this->calls ? $this->credential_error : $this->repository_error;
			}
		};

		$diagnostics = $this->diagnostics( $secrets );
		$results     = $diagnostics->diagnose( new ProviderDiagnosticRequest( 'profile', 'acme/plugin' ) );

		self::assertCount( 2, $results );
		self::assertSame( ProviderDiagnosticResult::WARNING, $results[0]->status );
		self::assertSame( 'bb.credential.unavailable', $results[0]->code );
		self::assertSame( $credential_error, $results[0]->failure );
		self::assertSame( LogicException::class, $results[0]->failure::class );
		self::assertSame( 71, $results[0]->failure->getCode() );
		self::assertStringNotContainsString( 'credential-secret-canary', implode( ' ', $results[0]->to_array() ) );

		self::assertSame( ProviderDiagnosticResult::WARNING, $results[1]->status );
		self::assertSame( 'bb.repository.unavailable', $results[1]->code );
		self::assertSame( $repository_error, $results[1]->failure );
		self::assertSame( LogicException::class, $results[1]->failure::class );
		self::assertSame( 72, $results[1]->failure->getCode() );
		self::assertStringNotContainsString( 'repository-secret-canary', implode( ' ', $results[1]->to_array() ) );
	}

	public function test_credential_diagnostic_distinguishes_401_403_404_and_carries_rate_limit_failure(): void {
		$secrets = new BitbucketCredentialValidationSecretsStub(
			array(
				'profile' => array(
					'provider'      => 'bb',
					'kind'          => 'api-token',
					'configuration' => array(
						'workspace' => 'acme',
						'email'     => 'deploy@example.test',
					),
					'secret'        => 'bitbucket-diagnostic-token-canary',
				),
			)
		);

		$fixtures = array(
			'401'              => array(
				'response'       => $this->http_response( 401, '{"error":"secret-401-canary"}' ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.credential.invalid',
				'failure_reason' => 'credential_rejected',
				'retry_after'    => null,
			),
			'401 expired'      => array(
				'response'       => $this->http_response( 401, '{"error":"secret-401-canary"}', array( 'WWW-Authenticate' => 'Bearer error="expired_token"' ) ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.credential.invalid',
				'failure_reason' => 'credential_expired',
				'retry_after'    => null,
			),
			'403'              => array(
				'response'       => $this->http_response( 403, '{"error":"secret-403-canary"}' ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.credential.denied',
				'failure_reason' => 'permission_denied',
				'retry_after'    => null,
			),
			'403 rate limited' => array(
				'response'       => $this->http_response( 403, '{"error":"secret-403-canary"}', array( 'Retry-After' => '90' ) ),
				'status'         => ProviderDiagnosticResult::WARNING,
				'code'           => 'bb.credential.rate_limited',
				'failure_reason' => 'rate_limited_secondary',
				'retry_after'    => 90,
			),
			'404'              => array(
				'response'       => $this->http_response( 404, '{"error":"secret-404-canary"}' ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.credential.workspace_not_found',
				'failure_reason' => 'http_4xx_other',
				'retry_after'    => null,
			),
			'429'              => array(
				'response'       => $this->http_response( 429, '{"error":"secret-429-canary"}', array( 'Retry-After' => '180' ) ),
				'status'         => ProviderDiagnosticResult::WARNING,
				'code'           => 'bb.credential.rate_limited',
				'failure_reason' => 'rate_limited',
				'retry_after'    => 180,
			),
		);

		foreach ( $fixtures as $name => $fixture ) {
			$context = (string) $name;
			\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array( $fixture['response'] ) );
			$results    = $this->diagnostics( $secrets )->diagnose( new ProviderDiagnosticRequest( 'profile', null ) );
			$credential = $results[0];

			self::assertSame( $fixture['status'], $credential->status, $context );
			self::assertSame( $fixture['code'], $credential->code, $context );
			self::assertInstanceOf( ProviderRequestFailed::class, $credential->failure, $context );
			$carried = ProviderFailure::carried( $credential->failure );
			self::assertNotNull( $carried, $context );
			self::assertSame( $fixture['failure_reason'], $carried->reason, $context );
			self::assertSame( $fixture['retry_after'], $carried->retry_after, $context );
			self::assertStringNotContainsString( 'canary', implode( ' ', $credential->to_array() ), $context );
		}
	}

	public function test_repository_diagnostic_distinguishes_401_403_4xx_and_5xx_and_carries_unexpected_throwables(): void {
		$fixtures = array(
			'401'              => array(
				'response'       => $this->http_response( 401, '{"error":"secret-401-canary"}' ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.repository.credential_rejected',
				'failure_code'   => 401,
				'failure_reason' => 'credential_rejected',
				'retry_after'    => null,
			),
			'403'              => array(
				'response'       => $this->http_response( 403, '{"error":"secret-403-canary"}' ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.repository.denied',
				'failure_code'   => 403,
				'failure_reason' => 'permission_denied',
				'retry_after'    => null,
			),
			'403 rate limited' => array(
				'response'       => $this->http_response(
					403,
					'{"error":"secret-403-canary"}',
					array(
						'X-RateLimit-Remaining' => '0',
						'Retry-After'           => '120',
					)
				),
				'status'         => ProviderDiagnosticResult::WARNING,
				'code'           => 'bb.repository.rate_limited',
				'failure_code'   => 403,
				'failure_reason' => 'rate_limited',
				'retry_after'    => 120,
			),
			'404'              => array(
				'response'       => $this->http_response( 404, '{"error":"secret-404-canary"}' ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.repository.not_found',
				'failure_code'   => 404,
				'failure_reason' => 'repository_not_found_or_no_access',
				'retry_after'    => null,
			),
			'429'              => array(
				'response'       => $this->http_response( 429, '{"error":"secret-429-canary"}', array( 'Retry-After' => '180' ) ),
				'status'         => ProviderDiagnosticResult::WARNING,
				'code'           => 'bb.repository.rate_limited',
				'failure_code'   => 429,
				'failure_reason' => 'rate_limited',
				'retry_after'    => 180,
			),
			'400'              => array(
				'response'       => $this->http_response( 400, '{"error":"secret-400-canary"}' ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.repository.request_invalid',
				'failure_code'   => 400,
				'failure_reason' => 'http_4xx_other',
				'retry_after'    => null,
			),
			'422 empty repo'   => array(
				'response'       => $this->http_response( 200, '{"uuid":"{empty}","full_name":"acme/plugin","is_private":false,"mainbranch":null}' ),
				'status'         => ProviderDiagnosticResult::FAILED,
				'code'           => 'bb.repository.request_invalid',
				'failure_code'   => 422,
				'failure_reason' => null,
				'retry_after'    => null,
			),
			'500'              => array(
				'response'       => $this->http_response( 500, '{"error":"secret-500-canary"}' ),
				'status'         => ProviderDiagnosticResult::WARNING,
				'code'           => 'bb.repository.server_error',
				'failure_code'   => 500,
				'failure_reason' => 'http_5xx',
				'retry_after'    => null,
			),
			'transport error'  => array(
				'response'       => new BitbucketCredentialValidationTransportError(),
				'status'         => ProviderDiagnosticResult::WARNING,
				'code'           => 'bb.repository.server_error',
				'failure_code'   => 502,
				'failure_reason' => null,
				'retry_after'    => null,
			),
		);

		foreach ( $fixtures as $name => $fixture ) {
			$context = (string) $name;
			\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array( $fixture['response'] ) );
			$results = $this->diagnostics( new BitbucketCredentialValidationSecretsStub( array() ) )
				->diagnose( new ProviderDiagnosticRequest( null, 'acme/plugin' ) );

			$repository_result = $results[1];
			self::assertSame( $fixture['status'], $repository_result->status, $context );
			self::assertSame( $fixture['code'], $repository_result->code, $context );
			self::assertStringNotContainsString( 'canary', implode( ' ', $repository_result->to_array() ), $context );
			self::assertInstanceOf( RuntimeException::class, $repository_result->failure, $context );
			self::assertSame( $fixture['failure_code'], $repository_result->failure->getCode(), $context );

			if ( null !== $fixture['failure_reason'] ) {
				self::assertInstanceOf( ProviderRequestFailed::class, $repository_result->failure, $context );
				$carried = ProviderFailure::carried( $repository_result->failure );
				self::assertNotNull( $carried, $context );
				self::assertSame( $fixture['failure_reason'], $carried->reason, $context );
				self::assertSame( $fixture['retry_after'], $carried->retry_after, $context );
			}
		}
	}

	/** @return iterable<string, array{string, ?string, ?string, string}> */
	public static function access_token_diagnostic_cases(): iterable {
		yield 'workspace' => array( 'workspace-access-token', null, null, 'bb.credential.workspace_not_found' );
		yield 'project' => array( 'project-access-token', 'project', 'PROJ', 'bb.credential.project_not_found' );
		yield 'repository' => array( 'repository-access-token', 'repository', 'plugin', 'bb.credential.repository_not_found' );
	}

	#[DataProvider( 'access_token_diagnostic_cases' )]
	public function test_access_token_diagnostics_avoid_account_email_and_distinguish_404_scopes( string $kind, ?string $scope_key, ?string $scope_value, string $expected_404_code ): void {
		$token         = 'ATCTT3' . str_repeat( '0a1b', 8 );
		$configuration = array( 'workspace' => 'acme' );
		if ( null !== $scope_key && null !== $scope_value ) {
			$configuration[ $scope_key ] = $scope_value;
		}
		$secrets = new BitbucketCredentialValidationSecretsStub(
			array(
				'profile' => array(
					'provider'      => 'bb',
					'kind'          => $kind,
					'configuration' => $configuration,
					'secret'        => $token,
				),
			)
		);

		foreach ( array(
			401 => 'bb.credential.invalid',
			403 => 'bb.credential.denied',
			404 => $expected_404_code,
		) as $status => $expected_code ) {
			$error = $this->http_response( $status, '{"error":"' . $token . '"}' );
			\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array( $error, $error ) );
			$results = $this->diagnostics( $secrets )->diagnose( new ProviderDiagnosticRequest( 'profile', 'acme/plugin' ) );

			self::assertSame( $expected_code, $results[0]->code );
			foreach ( $results as $result ) {
				self::assertSame( $result->message, FailureText::display( $result->message, 255 ) );
				self::assertSame( $result->remediation, FailureText::display( $result->remediation, 255 ) );
				self::assertStringNotContainsString( 'account email', strtolower( $result->remediation ) );
				self::assertStringNotContainsString( $token, implode( ' ', $result->to_array() ) );
			}
		}
	}

	public function test_unexpected_error_on_diagnostic_kind_lookup_falls_back_without_escaping(): void {
		$token   = 'ATCTT3' . str_repeat( '0a1b', 8 );
		$secrets = new class( $token ) extends SecretsFile {
			private int $calls = 0;

			public function __construct( private string $token ) {
				parent::__construct( null, array() );
			}

			/** @return array<string, mixed> */
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): array {
				unset( $provider, $id );
				++$this->calls;
				if ( 1 === $this->calls ) {
					return array(
						'provider'      => 'bb',
						'kind'          => 'workspace-access-token',
						'configuration' => array( 'workspace' => 'acme' ),
						'secret'        => $this->token,
					);
				}
				throw new LogicException( 'second-read-canary' );
			}
		};

		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array( $this->http_response( 401, '{"error":"denied"}' ) ) );
		$results = $this->diagnostics( $secrets )->diagnose( new ProviderDiagnosticRequest( 'profile', null ) );

		self::assertSame( ProviderDiagnosticResult::FAILED, $results[0]->status );
		self::assertSame( 'bb.credential.invalid', $results[0]->code );
		self::assertStringNotContainsString( 'second-read-canary', implode( ' ', $results[0]->to_array() ) );
	}

	private function diagnostics( SecretsFile $secrets ): BitbucketDiagnostics {
		$store  = new BitbucketProviderCredentialStore( $secrets );
		$loader = new BitbucketCredentialLoader( $store );
		$api    = new BitbucketApiClient();

		return new BitbucketDiagnostics(
			new BitbucketCredentialValidator( $loader, $api ),
			new BitbucketRepositoryBrowser( $loader, $api )
		);
	}

	/**
	 * @param array<string, mixed> $headers Optional HTTP response headers.
	 * @return array<string, mixed>
	 */
	private function http_response( int $status, string $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => $body,
			'headers'  => $headers,
		);
	}
}
