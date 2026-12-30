<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

require_once __DIR__ . '/BitbucketCredentialValidatorWordPressFunctions.php';
require_once __DIR__ . '/BitbucketRepositoryBrowserSecretsStub.php';

use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketArchivePreparer;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialValidationTransportError;
use RAN\Booster\Bitbucket\BitbucketRepositoryBrowser;
use RAN\Booster\Bitbucket\BitbucketWebhookLifecycle;
use RAN\Booster\Bitbucket\BitbucketWebhookNormalizer;
use RAN\Booster\Bitbucket\BitbucketProvider;
use RAN\Booster\Bitbucket\BitbucketReleases;
use RAN\Booster\Bitbucket\BitbucketCredentialValidator;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\ProviderBoundWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\Support\OperationRefused;
use RuntimeException;

final class BitbucketRepositoryBrowserTest extends TestCase {

	private const TOKEN_CANARY    = 'bitbucket-browser-token-canary';
	private const RESPONSE_CANARY = 'bitbucket-browser-response-canary';
	private const PATH_COMMIT     = '0123456789abcdef0123456789abcdef01234567';
	private const PATH_UUID       = '{11111111-2222-3333-4444-555555555555}';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Preserve the PHPUnit lifecycle override signature.
	protected function setUp(): void {
		parent::setUp();

		$this->queue( array() );
	}

	public function test_anonymous_workspace_browse_uses_exact_url_without_auth_and_filters_private_rows(): void {
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								$this->item( '{public}', 'acme/public-plugin', false ),
								$this->item( '{private}', 'acme/private-plugin', true ),
								$this->item( '{other}', 'other/wrong-workspace', false ),
							),
						)
					)
				),
			)
		);

		$repositories = $this->public_repositories( $this->browser(), 'acme' );
		$requests     = $this->requests();

		self::assertSame( array( 'acme/public-plugin' ), array_column( $this->rows( $repositories ), 'locator' ) );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&fields=values.uuid%2Cvalues.full_name%2Cvalues.is_private%2Cvalues.mainbranch.name%2Cnext',
			$requests[0]['url']
		);
		self::assertArrayNotHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertNull( $repositories[0]->credential_id );
	}

	public function test_provider_supports_a_global_credentialed_public_browse_default(): void {
		$secrets  = $this->secrets();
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

		self::assertInstanceOf( RepositoryBrowser::class, $provider );
		self::assertTrue( $provider->get_public_repository_browse_metadata()->supports_provider_default_profile );
	}

	public function test_selected_public_lookup_credential_authenticates_across_workspaces_and_keeps_results_credential_free(): void {
		$next    = 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=opaque%3Acursor';
		$secrets = $this->secrets(
			array( 'public_lookup' => $this->credential( 'another-workspace', self::TOKEN_CANARY ) )
		);
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								$this->item( '{one}', 'acme/one' ),
								$this->item( '{private}', 'acme/private', true ),
							),
							'next'   => $next,
						)
					)
				),
				$this->response(
					200,
					$this->json( array( 'values' => array( $this->item( '{two}', 'acme/two' ) ) ) )
				),
			)
		);

		$result   = $this->browser( $secrets )->browse(
			RepositoryBrowseRequest::public_owner( 'acme', 'public_lookup' )
		);
		$requests = $this->requests();

		self::assertSame( array( 'acme/one', 'acme/two' ), array_column( $this->rows( $result->repositories ), 'locator' ) );
		self::assertSame( array( null, null ), array_column( $this->rows( $result->repositories ), 'credential_id' ) );
		self::assertSame( array( array( 'bb', 'public_lookup' ) ), $secrets->material_lookups );
		self::assertCount( 2, $requests );

		foreach ( $requests as $request ) {
			self::assertSame(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Assert Bitbucket's required Basic wire value.
				'Basic ' . base64_encode( 'deploy@example.test:' . self::TOKEN_CANARY ),
				$request['arguments']['headers']['Authorization']
			);
			self::assertSame( 0, $request['arguments']['redirection'] );
			self::assertStringNotContainsString( self::TOKEN_CANARY, $request['url'] );
		}
	}

	public function test_missing_public_lookup_credential_fails_before_http(): void {
		try {
			$this->browser()->browse(
				RepositoryBrowseRequest::public_owner( 'acme', 'missing_profile' )
			);
			self::fail( 'An unavailable public lookup credential must fail closed.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			$this->assert_safe_message( $exception->getMessage() );
		}

		self::assertSame( array(), $this->requests() );
	}

	public function test_rejected_public_lookup_credential_never_retries_anonymously(): void {
		$secrets = $this->secrets(
			array( 'public_lookup' => $this->credential( 'acme', self::TOKEN_CANARY ) )
		);

		foreach ( array( 401, 403, 429 ) as $status ) {
			$this->queue(
				array( $this->response( $status, '{"error":"' . self::RESPONSE_CANARY . '"}' ) )
			);

			try {
				$this->browser( $secrets )->browse(
					RepositoryBrowseRequest::public_owner( 'acme', 'public_lookup' )
				);
				self::fail( 'A rejected public lookup credential must not retry anonymously.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( $status, $exception->getCode() );
				$this->assert_safe_message( $exception->getMessage() );
			}

			$requests = $this->requests();
			self::assertCount( 1, $requests );
			self::assertArrayHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		}
	}

	public function test_later_public_lookup_authorization_failure_does_not_return_partial_rows(): void {
		$next    = 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=next';
		$secrets = $this->secrets(
			array( 'public_lookup' => $this->credential( 'acme', self::TOKEN_CANARY ) )
		);

		foreach ( array( 401, 403, 429 ) as $status ) {
			$this->queue(
				array(
					$this->response(
						200,
						$this->json(
							array(
								'values' => array( $this->item( '{one}', 'acme/one' ) ),
								'next'   => $next,
							)
						)
					),
					$this->response( $status, '{"error":"' . self::RESPONSE_CANARY . '"}' ),
				)
			);

			try {
				$this->browser( $secrets )->browse(
					RepositoryBrowseRequest::public_owner( 'acme', 'public_lookup' )
				);
				self::fail( 'A later authenticated public lookup failure must not return partial rows.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( $status, $exception->getCode() );
				$this->assert_safe_message( $exception->getMessage() );
			}

			$requests = $this->requests();
			self::assertCount( 2, $requests );
			foreach ( $requests as $request ) {
				self::assertArrayHasKey( 'Authorization', $request['arguments']['headers'] );
			}
		}
	}

	public function test_selected_credential_uses_its_workspace_basic_auth_and_identity(): void {
		$secrets = $this->secrets( array( 'primary' => $this->credential( 'acme', self::TOKEN_CANARY ) ) );
		$this->queue(
			array(
				$this->response( 200, $this->json( array( 'values' => array( $this->item( '{private}', 'acme/private-plugin', true ) ) ) ) ),
			)
		);

		$repositories = $this->accessible_repositories( $this->browser( $secrets ), 'primary' );
		$requests     = $this->requests();

		self::assertSame( 'primary', $repositories[0]->credential_id );
		self::assertTrue( $repositories[0]->private );
		self::assertSame( array( array( 'bb', 'primary' ) ), $secrets->material_lookups );
		self::assertSame(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Assert Bitbucket's required Basic wire value.
			'Basic ' . base64_encode( 'deploy@example.test:' . self::TOKEN_CANARY ),
			$requests[0]['arguments']['headers']['Authorization']
		);
		self::assertStringNotContainsString( self::TOKEN_CANARY, $requests[0]['url'] );
	}

	public function test_literal_all_credential_id_loads_only_that_profile(): void {
		$secrets = $this->secrets(
			array(
				'all'   => $this->credential( 'selected', self::TOKEN_CANARY ),
				'other' => $this->credential( 'other', 'other-token' ),
			)
		);
		$this->queue(
			array(
				$this->response(
					200,
					$this->json( array( 'values' => array( $this->item( '{selected}', 'selected/repository' ) ) ) )
				),
			)
		);

		$repositories = $this->accessible_repositories( $this->browser( $secrets ), 'all' );

		self::assertSame( array( 'selected/repository' ), array_column( $this->rows( $repositories ), 'locator' ) );
		self::assertSame( array( 'all' ), array_column( $this->rows( $repositories ), 'credential_id' ) );
		self::assertSame( array( array( 'bb', 'all' ) ), $secrets->material_lookups );
		self::assertSame( array(), $secrets->profile_lookups );
		self::assertCount( 1, $this->requests() );
	}

	public function test_exact_lookup_supports_anonymous_public_and_selected_private_repositories(): void {
		$secrets = $this->secrets( array( 'primary' => $this->credential( 'acme', self::TOKEN_CANARY ) ) );
		$this->queue(
			array(
				$this->response( 200, $this->json( $this->item( '{public}', 'acme/public-plugin', false ) ) ),
				$this->response( 200, $this->json( $this->item( '{private}', 'acme/private-plugin', true ) ) ),
			)
		);

		$browser            = $this->browser( $secrets );
		$public             = $browser->repository( '  acme/public-plugin  ' );
		$private_repository = $browser->repository( full_name: 'acme/private-plugin', credential_id: 'primary', timeout: 15, response_size: 262144, public_only: false );
		$requests           = $this->requests();

		self::assertFalse( $public->private );
		self::assertNull( $public->credential_id );
		self::assertTrue( $private_repository->private );
		self::assertSame( 'primary', $private_repository->credential_id );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/public-plugin?fields=uuid%2Cfull_name%2Cis_private%2Cmainbranch.name',
			$requests[0]['url']
		);
		self::assertArrayNotHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertArrayHasKey( 'Authorization', $requests[1]['arguments']['headers'] );
	}

	public function test_exact_lookup_rejects_workspace_mismatch_malformed_rows_and_empty_branches(): void {
		$fixtures = array(
			array( $this->item( '{mismatch}', 'other/repository', false, '' ), 502, 'Bitbucket returned an invalid repository response.' ),
			array( $this->item( '{wrong-slug}', 'acme/other-repository', false, '' ), 502, 'Bitbucket returned an invalid repository response.' ),
			array( array( 'uuid' => '{missing-fields}' ), 502, 'Bitbucket returned an invalid repository response.' ),
			array( $this->item( '{' . str_repeat( 'a', 192 ) . '}', 'acme/repository' ), 502, 'Bitbucket returned an invalid repository response.' ),
			array( $this->item( "{bad\nuuid}", 'acme/repository' ), 502, 'Bitbucket returned an invalid repository response.' ),
			array( $this->item( '{empty-branch}', 'acme/repository', false, '' ), 422, 'That Bitbucket repository has no default branch to deploy.' ),
			array(
				array(
					'uuid'       => '{null-branch}',
					'full_name'  => 'acme/repository',
					'is_private' => false,
					'mainbranch' => null,
				),
				422,
				'That Bitbucket repository has no default branch to deploy.',
			),
			array(
				array(
					'uuid'       => '{missing-branch}',
					'full_name'  => 'acme/repository',
					'is_private' => false,
				),
				422,
				'That Bitbucket repository has no default branch to deploy.',
			),
		);

		foreach ( $fixtures as [$fixture, $expected_status, $expected_message] ) {
			$this->queue( array( $this->response( 200, $this->json( $fixture ) ) ) );

			try {
				$this->browser()->repository( 'acme/repository' );
				self::fail( 'Expected an invalid exact Bitbucket repository response.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( $expected_status, $exception->getCode() );
				self::assertSame( $expected_message, $exception->getMessage() );
				$this->assert_safe_message( $exception->getMessage() );
			}
		}
	}

	public function test_exact_private_lookup_rejects_a_credential_from_another_workspace_before_http(): void {
		$secrets = $this->secrets( array( 'other' => $this->credential( 'other', self::TOKEN_CANARY ) ) );

		try {
			$this->browser( $secrets )->repository( 'acme/repository', 'other' );
			self::fail( 'Expected a differently scoped Bitbucket credential to be rejected.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			$this->assert_safe_message( $exception->getMessage() );
		}

		self::assertSame( array(), $this->requests() );
	}

	public function test_exact_public_lookup_uses_a_credential_from_another_workspace(): void {
		$secrets = $this->secrets( array( 'public_lookup' => $this->credential( 'other', self::TOKEN_CANARY ) ) );
		$this->queue(
			array(
				$this->response( 200, $this->json( $this->item( '{public}', 'acme/repository', false ) ) ),
			)
		);

		$repository = $this->browser( $secrets )->repository(
			'acme/repository',
			'public_lookup',
			public_only: true
		);

		self::assertFalse( $repository->private );
		self::assertSame( 'public_lookup', $repository->credential_id );
		self::assertArrayHasKey( 'Authorization', $this->requests()[0]['arguments']['headers'] );
	}

	public function test_exact_public_lookup_rejects_a_private_repository_after_authenticated_verification(): void {
		$secrets = $this->secrets( array( 'public_lookup' => $this->credential( 'other', self::TOKEN_CANARY ) ) );
		$this->queue(
			array(
				$this->response( 200, $this->json( $this->item( '{private}', 'acme/repository', true ) ) ),
			)
		);

		try {
			$this->browser( $secrets )->repository(
				'acme/repository',
				'public_lookup',
				public_only: true
			);
			self::fail( 'Public-only exact verification must reject private repositories.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			$this->assert_safe_message( $exception->getMessage() );
		}

		self::assertCount( 1, $this->requests() );
		self::assertArrayHasKey( 'Authorization', $this->requests()[0]['arguments']['headers'] );
	}

	public function test_pagination_follows_only_opaque_next_urls_for_the_same_collection(): void {
		$next = 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=opaque%3Acursor';
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array( $this->item( '{one}', 'acme/one' ) ),
							'next'   => $next,
						)
					)
				),
				$this->response( 200, $this->json( array( 'values' => array( $this->item( '{two}', 'acme/two' ) ) ) ) ),
			)
		);

		$repositories = $this->public_repositories( $this->browser(), 'acme' );

		self::assertSame( array( 'acme/one', 'acme/two' ), array_column( $this->rows( $repositories ), 'locator' ) );
		self::assertSame( $next, $this->requests()[1]['url'] );
	}

	public function test_later_rate_limit_returns_earlier_repositories_as_partial(): void {
		$next = 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=next';
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array( $this->item( '{one}', 'acme/one' ) ),
							'next'   => $next,
						)
					)
				),
				$this->response( 429, '{"error":"' . self::RESPONSE_CANARY . '"}' ),
			)
		);

		$result = $this->browser()->browse( RepositoryBrowseRequest::public_owner( 'acme' ) );

		self::assertTrue( $result->is_partial() );
		self::assertSame( RepositoryBrowseResult::RATE_LIMIT, $result->partial_reason );
		self::assertSame( array( 'acme/one' ), array_column( $this->rows( $result->repositories ), 'locator' ) );
		self::assertCount( 2, $this->requests() );
	}

	public function test_pagination_stops_after_five_calls_and_returns_an_explicit_partial_result(): void {
		$responses = array();
		for ( $page = 1; $page <= RepositoryBrowseRequest::MAX_REMOTE_CALLS; ++$page ) {
			$responses[] = $this->response(
				200,
				$this->json(
					array(
						'values' => 1 === $page ? array( $this->item( '{one}', 'acme/one' ) ) : array(),
						'next'   => 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=page-' . $page,
					)
				)
			);
		}
		$this->queue( $responses );

		$result = $this->browser()->browse( RepositoryBrowseRequest::public_owner( 'acme' ) );

		self::assertTrue( $result->is_partial() );
		self::assertSame( RepositoryBrowseResult::LIMIT, $result->partial_reason );
		self::assertCount( 1, $result->repositories );
		self::assertCount( RepositoryBrowseRequest::MAX_REMOTE_CALLS, $this->requests() );
	}

	public function test_pagination_rejects_other_collections_loops_and_the_page_cap(): void {
		$hostile_next = 'https://api.bitbucket.org/2.0/repositories/other?pagelen=100&after=cursor';
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(),
							'next'   => $hostile_next,
						)
					)
				),
			)
		);
		$this->expect_browse_failure_after_requests( 1 );

		$initial = 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&fields=values.uuid%2Cvalues.full_name%2Cvalues.is_private%2Cvalues.mainbranch.name%2Cnext';
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(),
							'next'   => $initial,
						)
					)
				),
			)
		);
		$this->expect_browse_failure_after_requests( 1 );

		$responses = array();
		for ( $page = 1; $page <= 10; ++$page ) {
			$responses[] = $this->response(
				200,
				$this->json(
					array(
						'values' => array(),
						'next'   => 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=page-' . $page,
					)
				)
			);
		}
		$this->queue( $responses );
		$this->expect_browse_failure_after_requests( 5, 504 );
	}

	public function test_pagination_rejects_credential_and_unlisted_query_parameters_in_next_url(): void {
		$blocked_parameters = array(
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
			'extra_param',
		);

		$secrets = $this->secrets( array( 'primary' => $this->credential( 'acme', self::TOKEN_CANARY ) ) );

		foreach ( $blocked_parameters as $parameter ) {
			foreach ( array( $parameter, ucfirst( $parameter ), strtoupper( $parameter ) ) as $variant ) {
				$hostile_next = 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=cursor&' . $variant . '=leaked';

				$this->queue(
					array(
						$this->response(
							200,
							$this->json(
								array(
									'values' => array(),
									'next'   => $hostile_next,
								)
							)
						),
					)
				);

				try {
					$this->accessible_repositories( $this->browser( $secrets ), 'primary' );
					self::fail( 'Expected hostile pagination parameter to be rejected: ' . $variant );
				} catch ( RuntimeException $exception ) {
					self::assertSame( 500, $exception->getCode(), $variant );
					self::assertSame( 'The Bitbucket API request URL is not allowed.', $exception->getMessage(), $variant );
					$this->assert_safe_message( $exception->getMessage() );
				}

				self::assertCount( 1, $this->requests(), $variant );
			}
		}

		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array( $this->item( '{one}', 'acme/one' ) ),
							'next'   => 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=cursor&Api_Key=leaked',
						)
					)
				),
			)
		);

		$result = $this->browser( $secrets )->browse( RepositoryBrowseRequest::accessible( 'primary' ) );
		self::assertTrue( $result->is_partial() );
		self::assertSame( RepositoryBrowseResult::PROVIDER, $result->partial_reason );
		self::assertCount( 1, $this->requests() );
	}

	public function test_invalid_url_guard_in_exact_lookup_has_distinct_fixed_code_and_message(): void {
		\RAN\Booster\Bitbucket\bitbucket_credential_validation_parse_url_override( static fn (): false => false );

		try {
			$this->browser()->repository( 'acme/repository' );
			self::fail( 'Expected invalid API URL guard to reject exact lookup.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 500, $exception->getCode() );
			self::assertSame( 'The Bitbucket API request URL is not allowed.', $exception->getMessage() );
			$this->assert_safe_message( $exception->getMessage() );
		}

		self::assertSame( array(), $this->requests() );
	}

	public function test_malformed_lists_fail_and_skipped_empty_bad_shape_or_duplicate_rows_mark_partial(): void {
		foreach ( array( '', 'not-json', '{}', '{"values":"invalid"}' ) as $body ) {
			$this->queue( array( $this->response( 200, $body ) ) );

			try {
				$this->public_repositories( $this->browser(), 'acme' );
				self::fail( 'Expected a malformed Bitbucket list to fail.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 422, $exception->getCode() );
				$this->assert_safe_message( $exception->getMessage() );
			}
		}

		$partial_cases = array(
			'empty repository (blank branch)'    => array(
				array(
					$this->item( '{blank}', 'acme/blank', false, '' ),
					$this->item( '{valid}', 'acme/valid' ),
				),
				array( 'acme/valid' ),
			),
			'empty repository (null mainbranch)' => array(
				array(
					array(
						'uuid'       => '{null-branch}',
						'full_name'  => 'acme/empty',
						'is_private' => false,
						'mainbranch' => null,
					),
					$this->item( '{valid}', 'acme/valid' ),
				),
				array( 'acme/valid' ),
			),
			'only empty repository'              => array(
				array(
					array(
						'uuid'       => '{only-empty}',
						'full_name'  => 'acme/empty',
						'is_private' => false,
						'mainbranch' => null,
					),
				),
				array(),
			),
			'bad shape row'                      => array(
				array(
					array( 'uuid' => '{missing}' ),
					$this->item( '{valid}', 'acme/valid' ),
				),
				array( 'acme/valid' ),
			),
			'oversized uuid row'                 => array(
				array(
					$this->item( '{' . str_repeat( 'a', 192 ) . '}', 'acme/oversized-uuid' ),
					$this->item( '{valid}', 'acme/valid' ),
				),
				array( 'acme/valid' ),
			),
			'control-char uuid row'              => array(
				array(
					$this->item( "{bad\nuuid}", 'acme/control-uuid' ),
					$this->item( '{valid}', 'acme/valid' ),
				),
				array( 'acme/valid' ),
			),
			'duplicate uuid'                     => array(
				array(
					$this->item( '{dup}', 'acme/first' ),
					$this->item( '{dup}', 'acme/second' ),
				),
				array( 'acme/first' ),
			),
			'duplicate full_name'                => array(
				array(
					$this->item( '{one}', 'acme/same' ),
					$this->item( '{two}', 'ACME/SAME' ),
				),
				array( 'acme/same' ),
			),
		);

		foreach ( $partial_cases as $name => [$values, $expected_locators] ) {
			$this->queue( array( $this->response( 200, $this->json( array( 'values' => $values ) ) ) ) );

			$result = $this->browser()->browse( RepositoryBrowseRequest::public_owner( 'acme' ) );

			self::assertSame( $expected_locators, array_column( $this->rows( $result->repositories ), 'locator' ), $name );
			self::assertTrue( $result->is_partial(), $name );
			self::assertSame( RepositoryBrowseResult::PROVIDER, $result->partial_reason, $name );
		}

		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								$this->item( '{public}', 'acme/public', false ),
								array(
									'uuid'       => '{private-empty}',
									'full_name'  => 'acme/private-empty',
									'is_private' => true,
									'mainbranch' => null,
								),
							),
						)
					)
				),
			)
		);
		$clean = $this->browser()->browse( RepositoryBrowseRequest::public_owner( 'acme' ) );
		self::assertSame( array( 'acme/public' ), array_column( $this->rows( $clean->repositories ), 'locator' ) );
		self::assertFalse( $clean->is_partial() );
		self::assertNull( $clean->partial_reason );
	}

	public function test_accessible_browse_marks_private_repository_with_missing_default_branch_as_partial(): void {
		$secrets = $this->secrets( array( 'primary' => $this->credential( 'acme', self::TOKEN_CANARY ) ) );
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								$this->item( '{private-valid}', 'acme/private-valid', true ),
								array(
									'uuid'       => '{private-missing-branch}',
									'full_name'  => 'acme/private-empty',
									'is_private' => true,
								),
							),
						)
					)
				),
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'uuid'       => '{private-null-branch}',
									'full_name'  => 'acme/private-null-branch',
									'is_private' => true,
									'mainbranch' => null,
								),
							),
						)
					)
				),
			)
		);

		$mixed = $this->browser( $secrets )->browse( RepositoryBrowseRequest::accessible( 'primary' ) );

		self::assertSame( array( 'acme/private-valid' ), array_column( $this->rows( $mixed->repositories ), 'locator' ) );
		self::assertTrue( $mixed->repositories[0]->private );
		self::assertSame( 'primary', $mixed->repositories[0]->credential_id );
		self::assertTrue( $mixed->is_partial() );
		self::assertSame( RepositoryBrowseResult::PROVIDER, $mixed->partial_reason );

		$only_missing = $this->browser( $secrets )->browse( RepositoryBrowseRequest::accessible( 'primary' ) );

		self::assertSame( array(), $only_missing->repositories );
		self::assertTrue( $only_missing->is_partial() );
		self::assertSame( RepositoryBrowseResult::PROVIDER, $only_missing->partial_reason );
	}

	public function test_credential_store_failure_is_distinguished_from_missing_or_malformed_credential(): void {
		$failing_secrets = new class() extends \RAN\Secrets\SecretsFile {
			public function __construct() {
				parent::__construct( null, array() );
			}

			/** @return array<string, mixed>|null */
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
				unset( $provider, $id );
				throw new RuntimeException( 'browser-store-failure-canary' );
			}
		};

		$failing_browser = new BitbucketRepositoryBrowser(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $failing_secrets ) ),
			new BitbucketApiClient()
		);

		$operations = array(
			'public owner with credential' => static fn (): mixed => $failing_browser->browse( RepositoryBrowseRequest::public_owner( 'acme', 'profile' ) ),
			'accessible browse'            => static fn (): mixed => $failing_browser->browse( RepositoryBrowseRequest::accessible( 'profile' ) ),
			'exact lookup'                 => static fn (): mixed => $failing_browser->repository( 'acme/plugin', 'profile' ),
		);

		foreach ( $operations as $name => $operation ) {
			try {
				$operation();
				self::fail( 'Expected credential store failure to throw 503: ' . $name );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 503, $exception->getCode(), $name );
				self::assertSame( 'The Bitbucket credential store is unavailable.', $exception->getMessage(), $name );
				self::assertStringNotContainsString( 'browser-store-failure-canary', $exception->getMessage(), $name );
			}
		}

		try {
			$failing_browser->path_exists( new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, 'profile' ), self::PATH_COMMIT, 'packages/app' );
			self::fail( 'Expected credential store failure on path_exists.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'credential_store_unavailable', $exception->failure->reason );
		}

		$malformed_secrets = $this->secrets(
			array( 'wrong-kind' => array_replace( $this->credential( 'acme', self::TOKEN_CANARY ), array( 'kind' => 'app-password' ) ) )
		);
		$malformed_browser = $this->browser( $malformed_secrets );

		foreach ( array(
			'missing accessible'   => static fn (): mixed => $malformed_browser->browse( RepositoryBrowseRequest::accessible( 'missing' ) ),
			'malformed accessible' => static fn (): mixed => $malformed_browser->browse( RepositoryBrowseRequest::accessible( 'wrong-kind' ) ),
			'malformed lookup'     => static fn (): mixed => $malformed_browser->repository( 'acme/plugin', 'wrong-kind' ),
		) as $name => $operation ) {
			try {
				$operation();
				self::fail( 'Expected missing or malformed credential to throw 400: ' . $name );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 400, $exception->getCode(), $name );
				self::assertSame( 'The selected Bitbucket credential is unavailable or invalid.', $exception->getMessage(), $name );
				$this->assert_safe_message( $exception->getMessage() );
			}
		}

		self::assertSame( array(), $this->requests() );
	}

	public function test_transport_and_statuses_use_fixed_redacted_errors(): void {
		/** @var list<array{0: mixed, 1: int, 2: ?string, 3: ?string}> $fixtures */
		$fixtures = array(
			array( new BitbucketCredentialValidationTransportError(), 504, 'Bitbucket could not be reached. Please try again.', null ),
			array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ), 504, null, 'blocked_by_site' ),
			array( new BitbucketCredentialValidationTransportError( 'http_failure' ), 504, 'Bitbucket could not be reached. Please try again.', null ),
			array( $this->response( 301, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 301, null, 'redirect_blocked' ),
			array( $this->response( 400, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 400, null, 'http_4xx_other' ),
			array( $this->response( 401, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 401, null, 'credential_rejected' ),
			array( $this->response( 403, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 403, null, 'permission_denied' ),
			array( $this->response( 404, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 404, null, 'owner_not_found' ),
			array( $this->response( 410, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 410, null, 'http_4xx_other' ),
			array( $this->response( 422, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 422, null, 'http_4xx_other' ),
			array( $this->response( 429, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 429, null, 'rate_limited' ),
			array( $this->response( 500, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 500, null, 'http_5xx' ),
			array( $this->response( 503, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 503, null, 'http_5xx' ),
			array( $this->response( 504, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 504, null, 'http_5xx' ),
		);

		foreach ( $fixtures as [$response, $code, $expected_message, $expected_reason] ) {
			$this->queue( array( $response ) );

			try {
				$this->public_repositories( $this->browser(), 'acme' );
				self::fail( 'Expected a safe Bitbucket request failure.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( $code, $exception->getCode() );
				if ( null !== $expected_message ) {
					self::assertSame( $expected_message, $exception->getMessage() );
				}
				if ( null !== $expected_reason ) {
					self::assertInstanceOf( ProviderRequestFailed::class, $exception );
					self::assertSame( $expected_reason, $exception->failure->reason );
				}
				$this->assert_safe_message( $exception->getMessage() );
			}
		}
	}

	public function test_rate_limited_browse_and_lookup_carry_typed_provider_failure_headers(): void {
		$this->queue(
			array(
				$this->response(
					429,
					'{"error":"' . self::RESPONSE_CANARY . '"}',
					array(
						'Retry-After'       => '240',
						'X-RateLimit-Reset' => '1765855000',
					)
				),
			)
		);

		try {
			$this->public_repositories( $this->browser(), 'acme' );
			self::fail( 'Expected rate-limited browse to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 429, $exception->getCode() );
			self::assertSame( 'rate_limited', $exception->failure->reason );
			self::assertSame( 429, $exception->failure->http_status );
			self::assertSame( 240, $exception->failure->retry_after );
			self::assertSame( 1765855000, $exception->failure->reset_at );
			$this->assert_safe_message( $exception->getMessage() );
		}

		$this->queue(
			array(
				$this->response(
					429,
					'{"error":"' . self::RESPONSE_CANARY . '"}',
					array( 'Retry-After' => '999999' )
				),
			)
		);

		try {
			$this->browser()->repository( 'acme/plugin' );
			self::fail( 'Expected rate-limited lookup to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			$carried = ProviderFailure::carried( $exception );
			self::assertNotNull( $carried );
			self::assertSame( 'rate_limited', $carried->reason );
			self::assertSame( BitbucketApiClient::MAX_RETRY_AFTER, $carried->retry_after );
			self::assertNull( $carried->reset_at );
			$this->assert_safe_message( $exception->getMessage() );
		}

		$this->queue(
			array(
				$this->response(
					403,
					'{"error":"' . self::RESPONSE_CANARY . '"}',
					array(
						'X-RateLimit-Remaining' => '0',
						'Retry-After'           => '75',
					)
				),
			)
		);

		try {
			$this->browser()->repository( 'acme/plugin' );
			self::fail( 'Expected 403 rate-limited lookup to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 403, $exception->getCode() );
			self::assertSame( 'rate_limited', $exception->failure->reason );
			self::assertSame( 75, $exception->failure->retry_after );
			$this->assert_safe_message( $exception->getMessage() );
		}
	}

	public function test_repository_path_exists_verifies_directories_files_and_provider_delegation(): void {
		$secrets  = $this->secrets(
			array(
				'primary'       => $this->credential( 'acme', self::TOKEN_CANARY ),
				'public_lookup' => $this->credential( 'other', self::TOKEN_CANARY ),
			)
		);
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
		self::assertInstanceOf( RepositoryPathInspector::class, $provider );

		$this->queue( array( $this->response( 200, $this->path_meta_body( 'commit_directory', 'packages/My Plugin' ) ) ) );
		self::assertTrue(
			$provider->repository_path_exists(
				new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, 'primary' ),
				strtoupper( self::PATH_COMMIT ),
				'  packages/My Plugin/  '
			)
		);
		$requests = $this->requests();
		self::assertCount( 1, $requests );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/plugin/src/' . self::PATH_COMMIT . '/packages/My%20Plugin?format=meta&fields=type%2Cpath%2Ccommit.hash%2Ccommit.repository.uuid%2Ccommit.repository.full_name',
			$requests[0]['url']
		);
		self::assertArrayHasKey( 'Authorization', $requests[0]['arguments']['headers'] );

		// Cross-workspace public lookup credential and anonymous public directory checks.
		$this->queue(
			array(
				$this->response( 200, $this->path_meta_body( 'commit_directory', 'packages/app' ) ),
				$this->response( 200, $this->path_meta_body( 'commit_directory', 'packages/app' ) ),
			)
		);
		$browser = $this->browser( $secrets );
		self::assertTrue( $browser->path_exists( new RepositoryReference( 'acme/plugin', self::PATH_UUID, false, 'public_lookup' ), self::PATH_COMMIT, 'packages/app' ) );
		self::assertTrue( $browser->path_exists( new RepositoryReference( 'acme/plugin', null, false, null ), self::PATH_COMMIT, 'packages/app' ) );
		$requests = $this->requests();
		self::assertArrayHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertArrayNotHasKey( 'Authorization', $requests[1]['arguments']['headers'] );

		// Regular files, symlinks, and submodules return commit_file -> false.
		foreach ( array( array(), array( 'link' ), array( 'subrepository' ) ) as $attributes ) {
			$this->queue( array( $this->response( 200, $this->path_meta_body( 'commit_file', 'packages/entry', attributes: $attributes ) ) ) );
			self::assertFalse(
				$browser->path_exists( new RepositoryReference( 'acme/plugin', self::PATH_UUID, false, null ), self::PATH_COMMIT, 'packages/entry' )
			);
		}
	}

	public function test_repository_path_404_requires_verified_commit_probe_before_reporting_absence(): void {
		$secrets = $this->secrets( array( 'primary' => $this->credential( 'acme', self::TOKEN_CANARY ) ) );
		$browser = $this->browser( $secrets );

		foreach ( array(
			new RepositoryReference( 'acme/plugin', self::PATH_UUID, false, null ),
			new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, 'primary' ),
			new RepositoryReference( 'acme/plugin', null, false, null ),
		) as $reference ) {
			$this->queue(
				array(
					$this->response( 404, '' ),
					$this->response( 200, $this->commit_probe_body() ),
				)
			);
			self::assertFalse( $browser->path_exists( $reference, self::PATH_COMMIT, 'packages/missing' ) );
			$requests = $this->requests();
			self::assertCount( 2, $requests );
			self::assertSame(
				'https://api.bitbucket.org/2.0/repositories/acme/plugin/commit/' . self::PATH_COMMIT . '?fields=hash%2Crepository.uuid%2Crepository.full_name',
				$requests[1]['url']
			);
			if ( null === $reference->credential_id ) {
				self::assertArrayNotHasKey( 'Authorization', $requests[1]['arguments']['headers'] );
			} else {
				self::assertArrayHasKey( 'Authorization', $requests[1]['arguments']['headers'] );
			}
		}

		$probe_failures = array(
			'probe 401'             => array( $this->response( 401, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 'credential_rejected' ),
			'probe 401 expired'     => array( $this->response( 401, '', array( 'WWW-Authenticate' => 'Bearer error="expired_token"' ) ), 'credential_expired' ),
			'probe 403'             => array( $this->response( 403, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 'permission_denied' ),
			'probe 404'             => array( $this->response( 404, '' ), 'repository_not_found_or_no_access' ),
			'probe 429'             => array( $this->response( 429, '', array( 'Retry-After' => '60' ) ), 'rate_limited' ),
			'probe 503'             => array( $this->response( 503, '' ), 'http_5xx' ),
			'probe transport error' => array( new BitbucketCredentialValidationTransportError(), 'transport_other' ),
			'probe blocked by site' => array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ), 'blocked_by_site' ),
			'probe wrong uuid'      => array( $this->response( 200, $this->commit_probe_body( uuid: '{other-uuid}' ) ), 'repository_identity_changed' ),
			'probe missing uuid'    => array( $this->response( 200, $this->commit_probe_body( uuid: null ) ), 'response_invalid' ),
			'probe wrong hash'      => array( $this->response( 200, $this->commit_probe_body( hash: str_repeat( 'f', 40 ) ) ), 'response_invalid' ),
			'probe wrong full_name' => array( $this->response( 200, $this->commit_probe_body( full_name: 'other/plugin' ) ), 'response_invalid' ),
			'probe malformed json'  => array( $this->response( 200, 'not-json' ), 'response_invalid' ),
		);
		$reference      = new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, 'primary' );

		foreach ( $probe_failures as $case => [$probe_response, $expected_reason] ) {
			$this->queue( array( $this->response( 404, '' ), $probe_response ) );
			try {
				$browser->path_exists( $reference, self::PATH_COMMIT, 'packages/missing' );
				self::fail( 'Failing commit probe must not report absence: ' . $case );
			} catch ( ProviderRequestFailed $exception ) {
				self::assertSame( $expected_reason, $exception->failure->reason, $case );
				$this->assert_safe_message( $exception->getMessage() );
			}
			self::assertCount( 2, $this->requests(), $case );
		}
	}

	public function test_repository_path_exists_fails_closed_on_hostile_payloads_http_errors_and_guards(): void {
		$secrets   = $this->secrets(
			array(
				'primary' => $this->credential( 'acme', self::TOKEN_CANARY ),
				'other'   => $this->credential( 'other', self::TOKEN_CANARY ),
			)
		);
		$browser   = $this->browser( $secrets );
		$reference = new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, 'primary' );

		$hostile_responses = array(
			'paginated listing'    => array( $this->response( 200, '{"values":[],"pagelen":10}' ), 'response_invalid' ),
			'unexpected type'      => array( $this->response( 200, $this->path_meta_body( 'commit', 'packages/app' ) ), 'response_invalid' ),
			'mismatched path'      => array( $this->response( 200, $this->path_meta_body( 'commit_directory', 'packages/other' ) ), 'response_invalid' ),
			'mismatched hash'      => array( $this->response( 200, $this->path_meta_body( 'commit_directory', 'packages/app', hash: str_repeat( 'b', 40 ) ) ), 'response_invalid' ),
			'mismatched full_name' => array( $this->response( 200, $this->path_meta_body( 'commit_directory', 'packages/app', full_name: 'other/plugin' ) ), 'response_invalid' ),
			'missing uuid'         => array( $this->response( 200, $this->path_meta_body( 'commit_directory', 'packages/app', uuid: null ) ), 'response_invalid' ),
			'mismatched uuid'      => array( $this->response( 200, $this->path_meta_body( 'commit_directory', 'packages/app', uuid: '{other-uuid}' ) ), 'repository_identity_changed' ),
			'json list'            => array( $this->response( 200, '[{"type":"commit_directory"}]' ), 'response_invalid' ),
			'non-json body'        => array( $this->response( 200, '<html>error</html>' ), 'response_invalid' ),
			'204 no content'       => array( $this->response( 204, '' ), 'response_invalid' ),
			'401 rejected'         => array( $this->response( 401, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 'credential_rejected' ),
			'401 expired'          => array( $this->response( 401, '', array( 'WWW-Authenticate' => 'Bearer error="expired_token"' ) ), 'credential_expired' ),
			'403 denied'           => array( $this->response( 403, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 'permission_denied' ),
			'403 rate limited'     => array( $this->response( 403, '', array( 'X-RateLimit-Remaining' => '0' ) ), 'rate_limited' ),
			'429 rate limited'     => array( $this->response( 429, '', array( 'Retry-After' => '120' ) ), 'rate_limited' ),
			'500 server error'     => array( $this->response( 500, '{"error":"' . self::RESPONSE_CANARY . '"}' ), 'http_5xx' ),
			'transport error'      => array( new BitbucketCredentialValidationTransportError(), 'transport_other' ),
			'blocked by site'      => array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ), 'blocked_by_site' ),
		);

		foreach ( $hostile_responses as $case => [$response, $expected_reason] ) {
			$this->queue( array( $response ) );
			try {
				$browser->path_exists( $reference, self::PATH_COMMIT, 'packages/app' );
				self::fail( 'Expected path_exists failure: ' . $case );
			} catch ( ProviderRequestFailed $exception ) {
				self::assertSame( $expected_reason, $exception->failure->reason, $case );
				$this->assert_safe_message( $exception->getMessage() );
			}
			self::assertCount( 1, $this->requests(), $case );
		}

		// Invalid coordinates, traversal/unsafe paths, and non-40-hex refs fail before HTTP.
		foreach ( array(
			array( new RepositoryReference( 'acme/plugin/extra', self::PATH_UUID, false, null ), self::PATH_COMMIT, 'packages/app' ),
			array( $reference, 'main', 'packages/app' ),
			array( $reference, substr( self::PATH_COMMIT, 0, 39 ), 'packages/app' ),
			array( $reference, str_repeat( 'g', 40 ), 'packages/app' ),
			array( $reference, self::PATH_COMMIT, '' ),
			array( $reference, self::PATH_COMMIT, '../outside' ),
			array( $reference, self::PATH_COMMIT, 'packages/%2e%2e/outside' ),
			array( $reference, self::PATH_COMMIT, '/absolute' ),
			array( $reference, self::PATH_COMMIT, 'packages\\windows' ),
		) as [$bad_ref, $bad_commit, $bad_path] ) {
			$this->queue( array() );
			try {
				$browser->path_exists( $bad_ref, $bad_commit, $bad_path );
				self::fail( 'Expected invalid path check input to fail before HTTP.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 400, $exception->getCode() );
			}
			self::assertSame( array(), $this->requests() );
		}

		// Credential and workspace boundaries fail closed before HTTP with no anonymous fallback.
		foreach ( array(
			'private without credential' => array( new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, null ), 'credential_missing' ),
			'private wrong workspace'    => array( new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, 'other' ), 'permission_denied' ),
			'private missing profile'    => array( new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, 'missing' ), 'credential_missing' ),
			'public missing profile'     => array( new RepositoryReference( 'acme/plugin', self::PATH_UUID, false, 'missing' ), 'credential_missing' ),
		) as $case => [$bad_ref, $expected_reason] ) {
			$this->queue( array() );
			try {
				$browser->path_exists( $bad_ref, self::PATH_COMMIT, 'packages/app' );
				self::fail( 'Expected credential guard to fail before HTTP: ' . $case );
			} catch ( ProviderRequestFailed $exception ) {
				self::assertSame( $expected_reason, $exception->failure->reason, $case );
			}
			self::assertSame( array(), $this->requests(), $case );
		}

		// operation_allowed refuses both before initial request and before 404 commit probe.
		$allowed         = false;
		$guarded_browser = new BitbucketRepositoryBrowser(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $secrets ) ),
			new BitbucketApiClient(),
			static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);
		$this->queue( array() );
		try {
			$guarded_browser->path_exists( $reference, self::PATH_COMMIT, 'packages/app' );
			self::fail( 'Refused operation must throw OperationRefused before HTTP.' );
		} catch ( OperationRefused ) {
			self::assertSame( array(), $this->requests() );
		}

		$calls          = 0;
		$second_refused = new BitbucketRepositoryBrowser(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $secrets ) ),
			new BitbucketApiClient(),
			static function () use ( &$calls ): bool {
				++$calls;
				return $calls <= 2;
			}
		);
		$this->queue( array( $this->response( 404, '' ), $this->response( 200, $this->commit_probe_body() ) ) );
		try {
			$second_refused->path_exists( $reference, self::PATH_COMMIT, 'packages/missing' );
			self::fail( 'Refused operation before commit probe must throw OperationRefused.' );
		} catch ( OperationRefused ) {
			self::assertCount( 1, $this->requests() );
		}
	}

	public function test_access_tokens_enforce_scope_in_browse_lookup_and_path_exists(): void {
		$token   = 'ATCTT3' . str_repeat( '0a1b', 8 );
		$secrets = $this->secrets(
			array(
				'repo'    => $this->access_token( 'repository-access-token', $token, 'repository', 'plugin' ),
				'project' => $this->access_token( 'project-access-token', $token, 'project', 'PROJ' ),
				'ws'      => $this->access_token( 'workspace-access-token', $token ),
			)
		);
		$browser = $this->browser( $secrets );

		// Repository access token accessible browse resolves single repo with Bearer; never enumerates workspace.
		$this->queue( array( $this->response( 200, $this->json( $this->item( '{r}', 'acme/plugin', true ) ) ) ) );
		$single = $browser->browse( RepositoryBrowseRequest::accessible( 'repo' ) );
		self::assertSame( array( 'acme/plugin' ), array_column( $this->rows( $single->repositories ), 'locator' ) );
		self::assertSame( 'https://api.bitbucket.org/2.0/repositories/acme/plugin?fields=uuid%2Cfull_name%2Cis_private%2Cmainbranch.name', $this->requests()[0]['url'] );
		self::assertSame( 'Bearer ' . $token, $this->requests()[0]['arguments']['headers']['Authorization'] );

		// Repository access token public_owner hides private repo and rejects cross-workspace before HTTP.
		$this->queue( array( $this->response( 200, $this->json( $this->item( '{r}', 'acme/plugin', true ) ) ) ) );
		self::assertSame( array(), $browser->browse( RepositoryBrowseRequest::public_owner( 'acme', 'repo' ) )->repositories );
		$this->queue( array() );
		try {
			$browser->browse( RepositoryBrowseRequest::public_owner( 'other', 'ws' ) );
			self::fail( 'Expected cross-workspace access token public browse to fail.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			self::assertSame( array(), $this->requests() );
		}

		// Project access token browse filters with q=project.key="PROJ", drops wrong-project rows, and rejects hostile cursor.
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								$this->item( '{ok}', 'acme/in-proj', true ) + array( 'project' => array( 'key' => 'PROJ' ) ),
								$this->item( '{bad}', 'acme/other-proj', true ) + array( 'project' => array( 'key' => 'OTHER' ) ),
							),
							'next'   => 'https://api.bitbucket.org/2.0/repositories/acme?pagelen=100&after=next',
						)
					)
				),
			)
		);
		$proj_result = $browser->browse( RepositoryBrowseRequest::accessible( 'project' ) );
		self::assertSame( array( 'acme/in-proj' ), array_column( $this->rows( $proj_result->repositories ), 'locator' ) );
		self::assertTrue( $proj_result->is_partial() );
		self::assertStringContainsString( 'q=project.key%3D%22PROJ%22', $this->requests()[0]['url'] );
		self::assertCount( 1, $this->requests() );

		// repository() enforces repository and project scope fail-closed (no anonymous fallback).
		$this->queue( array() );
		try {
			$browser->repository( 'acme/other', 'repo', public_only: true );
			self::fail( 'Expected repository-access-token mismatch to fail before HTTP.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			self::assertSame( array(), $this->requests() );
		}
		$this->queue( array( $this->response( 200, $this->json( $this->item( '{p}', 'acme/plugin', true ) + array( 'project' => array( 'key' => 'OTHER' ) ) ) ) ) );
		try {
			$browser->repository( 'acme/plugin', 'project' );
			self::fail( 'Expected project-access-token project mismatch to fail.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
		}

		// path_exists() enforces repository scope before HTTP and project.key on response.
		$this->queue( array() );
		try {
			$browser->path_exists( new RepositoryReference( 'acme/other', self::PATH_UUID, false, 'repo' ), self::PATH_COMMIT, 'packages/app' );
			self::fail( 'Expected repository-access-token path_exists mismatch to fail before HTTP.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
			self::assertSame( array(), $this->requests() );
		}
		$this->queue( array( $this->response( 200, '{"type":"commit_directory","path":"packages/app","commit":{"hash":"' . self::PATH_COMMIT . '","repository":{"full_name":"acme/plugin","uuid":"' . self::PATH_UUID . '","project":{"key":"OTHER"}}}}' ) ) );
		try {
			$browser->path_exists( new RepositoryReference( 'acme/plugin', self::PATH_UUID, true, 'project' ), self::PATH_COMMIT, 'packages/app' );
			self::fail( 'Expected project-access-token path_exists mismatch to fail.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
		}
	}

	/** @return array<string, mixed> */
	private function access_token( string $kind, string $token, ?string $scope_key = null, ?string $scope_value = null ): array {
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

	private function browser( ?BitbucketRepositoryBrowserSecretsStub $secrets = null ): BitbucketRepositoryBrowser {
		return new BitbucketRepositoryBrowser(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $secrets ?? $this->secrets() ) ),
			new BitbucketApiClient()
		);
	}

	/** @return list<\RAN\RepositoryProvider\RepositoryDescriptor> */
	private function public_repositories( BitbucketRepositoryBrowser $browser, string $workspace ): array {
		return $browser->browse( RepositoryBrowseRequest::public_owner( $workspace ) )->repositories;
	}

	/** @return list<\RAN\RepositoryProvider\RepositoryDescriptor> */
	private function accessible_repositories( BitbucketRepositoryBrowser $browser, string $credential_id ): array {
		return $browser->browse( RepositoryBrowseRequest::accessible( $credential_id ) )->repositories;
	}

	/** @param array<string, array<string, mixed>> $materials */
	private function secrets( array $materials = array() ): BitbucketRepositoryBrowserSecretsStub {
		return new BitbucketRepositoryBrowserSecretsStub( $materials );
	}

	/** @return array<string, mixed> */
	private function credential( string $workspace, string $token ): array {
		return array(
			'id'            => strtolower( $workspace ),
			'provider'      => 'bb',
			'label'         => $workspace,
			'kind'          => 'api-token',
			'configuration' => array(
				'workspace' => $workspace,
				'email'     => 'deploy@example.test',
			),
			'secret'        => $token,
			'source'        => 'file',
			'immutable'     => false,
			'configured'    => true,
		);
	}

	/** @return array<string, mixed> */
	private function item( string $uuid, string $full_name, bool $is_private = false, string $branch = 'main' ): array {
		return array(
			'uuid'       => $uuid,
			'full_name'  => $full_name,
			'is_private' => $is_private,
			'mainbranch' => array( 'name' => $branch ),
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

	private function json( mixed $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated JSON fixture encoding outside WordPress runtime.
		$json = json_encode( $value );

		self::assertIsString( $json );

		return $json;
	}

	/** @param list<mixed> $responses */
	private function queue( array $responses ): void {
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( $responses );
	}

	/** @return list<array{url: string, arguments: array<string, mixed>}> */
	private function requests(): array {
		return \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();
	}

	/**
	 * @param list<\RAN\RepositoryProvider\RepositoryDescriptor> $repositories
	 * @return list<array<string, string|bool|null>> Descriptor values from Core to_array().
	 */
	private function rows( array $repositories ): array {
		return array_map( static fn ( $repository ): array => $repository->to_array(), $repositories );
	}

	private function assert_safe_message( string $message ): void {
		self::assertNotSame( '', trim( $message ) );
		self::assertStringNotContainsString( self::TOKEN_CANARY, $message );
		self::assertStringNotContainsString( self::RESPONSE_CANARY, $message );
	}

	/** @param list<string> $attributes */
	private function path_meta_body(
		string $type,
		string $path,
		string $hash = self::PATH_COMMIT,
		string $full_name = 'acme/plugin',
		?string $uuid = self::PATH_UUID,
		array $attributes = array()
	): string {
		$repo = array( 'full_name' => $full_name );
		if ( null !== $uuid ) {
			$repo['uuid'] = $uuid;
		}
		$payload = array(
			'type'   => $type,
			'path'   => $path,
			'commit' => array(
				'hash'       => $hash,
				'repository' => $repo,
			),
		);
		if ( array() !== $attributes ) {
			$payload['attributes'] = $attributes;
		}
		return $this->json( $payload );
	}

	private function commit_probe_body(
		string $hash = self::PATH_COMMIT,
		string $full_name = 'acme/plugin',
		?string $uuid = self::PATH_UUID
	): string {
		$repo = array( 'full_name' => $full_name );
		if ( null !== $uuid ) {
			$repo['uuid'] = $uuid;
		}
		return $this->json(
			array(
				'hash'       => $hash,
				'repository' => $repo,
			)
		);
	}

	private function expect_browse_failure_after_requests( int $request_count, int $status = 422 ): void {
		try {
			$this->public_repositories( $this->browser(), 'acme' );
			self::fail( 'Expected unsafe Bitbucket pagination to fail.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( $status, $exception->getCode() );
			$this->assert_safe_message( $exception->getMessage() );
		}

		self::assertCount( $request_count, $this->requests() );
	}
}
