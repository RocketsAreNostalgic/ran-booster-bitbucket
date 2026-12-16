<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

require_once __DIR__ . '/BitbucketCredentialValidatorWordPressFunctions.php';
require_once __DIR__ . '/BitbucketRepositoryBrowserSecretsStub.php';
require_once __DIR__ . '/AuthenticatedPreparedArchiveWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityProgress;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketArchivePreparer;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialValidationTransportError;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RuntimeException;

final class BitbucketArchivePreparerTest extends TestCase {

	private const EMAIL           = 'deploy@example.test';
	private const TOKEN           = 'bitbucket-archive-token-canary';
	private const RESPONSE_CANARY = 'bitbucket-archive-response-canary';
	private const COMMIT          = '0123456789abcdef0123456789abcdef01234567';
	private const OTHER_COMMIT    = '89abcdef0123456789abcdef0123456789abcdef';
	private const REPOSITORY_UUID = '{repository-uuid}';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Preserve the PHPUnit lifecycle override signature.
	protected function setUp(): void {
		parent::setUp();

		$this->reset_harness();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Preserve the PHPUnit lifecycle override signature.
	protected function tearDown(): void {
		$this->reset_harness();

		parent::tearDown();
	}

	public function test_archive_progress_reports_verified_revision_without_terminal_authority(): void {
		$progress = new class() implements ActivityProgress {
			/** @var list<string> */
			public array $stages = array();
			public function progress( string $code, string $message = '' ): void {
				$this->stages[] = $code . $message;
			}
		};
		$this->queue( array( $this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ) ) );
		$archive = $this->preparer()->prepare_archive( new ArchiveRequest( new RepositoryReference( 'acme/example', self::REPOSITORY_UUID, false, null ), self::COMMIT, progress: $progress ) );
		self::assertSame( array( 'bb.resolving_revision', 'bb.revision_verified' ), $progress->stages );
		self::assertCount( 1, $this->requests() );
		$archive->cleanup();
	}

	public function test_public_immutable_commit_is_verified_anonymously_without_credential_or_hooks(): void {
		$this->queue(
			array(
				$this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$secrets  = $this->secrets( array( 'profile' => $this->credential() ) );
		$archive  = $this->preparer( $secrets )->prepare_archive(
			$this->request( strtoupper( self::COMMIT ), false, null )
		);
		$requests = $this->requests();

		self::assertSame(
			'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip',
			$archive->get_url()
		);
		self::assertCount( 1, $requests );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example/commit/' . self::COMMIT . '?fields=hash%2Crepository.uuid%2Crepository.full_name',
			$requests[0]['url']
		);
		self::assertArrayNotHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertSame( array(), $secrets->material_lookups );
		$this->assert_no_archive_hooks();

		$archive->cleanup();
		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_public_immutable_commit_with_explicit_credential_authenticates_api_and_archive(): void {
		$this->queue(
			array(
				$this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$secrets  = $this->secrets( array( 'profile' => $this->credential() ) );
		$archive  = $this->preparer( $secrets )->prepare_archive(
			$this->request( strtoupper( self::COMMIT ), false, 'profile' )
		);
		$requests = $this->requests();

		self::assertSame(
			'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip',
			$archive->get_url()
		);
		self::assertCount( 1, $requests );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example/commit/' . self::COMMIT . '?fields=hash%2Crepository.uuid%2Crepository.full_name',
			$requests[0]['url']
		);
		self::assertSame( $this->basic_authorization(), $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( array( array( 'bb', 'profile' ) ), $secrets->material_lookups );
		self::assertCount( 1, $this->archive_filters() );
		self::assertCount( 1, $this->archive_actions() );

		$callback  = $this->archive_filters()[0]['callback'];
		$arguments = $callback( array( 'headers' => array() ), $archive->get_url() );
		self::assertSame( $this->basic_authorization(), $arguments['headers']['Authorization'] );

		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_public_immutable_commit_with_cross_workspace_credential_authenticates_api_and_archive(): void {
		$this->queue(
			array(
				$this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$secrets  = $this->secrets( array( 'public_lookup' => $this->credential( 'other' ) ) );
		$archive  = $this->preparer( $secrets )->prepare_archive(
			$this->request( strtoupper( self::COMMIT ), false, 'public_lookup' )
		);
		$requests = $this->requests();

		self::assertSame(
			'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip',
			$archive->get_url()
		);
		self::assertCount( 1, $requests );
		self::assertSame( $this->basic_authorization(), $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( array( array( 'bb', 'public_lookup' ) ), $secrets->material_lookups );
		self::assertCount( 1, $this->archive_filters() );
		self::assertCount( 1, $this->archive_actions() );

		$callback  = $this->archive_filters()[0]['callback'];
		$arguments = $callback( array( 'headers' => array() ), $archive->get_url() );
		self::assertSame( $this->basic_authorization(), $arguments['headers']['Authorization'] );

		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_public_slash_branch_resolves_an_immutable_repository_bound_commit_without_auth(): void {
		$this->queue(
			array(
				$this->response(
					200,
					$this->branch_body( 'feature/candidate', self::COMMIT, 'acme/example', self::REPOSITORY_UUID )
				),
			)
		);

		$archive  = $this->preparer()->prepare_archive( request: $this->request( 'feature/candidate', false ) );
		$requests = $this->requests();

		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example/refs/branches/feature/candidate?fields=name%2Ctarget.hash%2Ctarget.repository.uuid%2Ctarget.repository.full_name',
			$requests[0]['url']
		);
		self::assertArrayNotHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertSame( 'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip', $archive->get_url() );
		self::assertSame( self::COMMIT, $archive->get_resolved_ref() );
		$this->assert_no_archive_hooks();
	}

	public function test_manual_tag_falls_back_from_branch_and_resolves_an_immutable_commit(): void {
		$this->queue(
			array(
				$this->response( 404, $this->error_body() ),
				$this->response( 200, $this->branch_body( 'v1.2.3', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);

		$archive  = $this->preparer()->prepare_archive( $this->request( 'v1.2.3', false ) );
		$requests = $this->requests();

		self::assertCount( 2, $requests );
		self::assertStringContainsString( '/refs/branches/v1.2.3?', $requests[0]['url'] );
		self::assertStringContainsString( '/refs/tags/v1.2.3?', $requests[1]['url'] );
		self::assertSame( self::COMMIT, $archive->get_resolved_ref() );
		self::assertStringEndsWith( '/' . self::COMMIT . '.zip', $archive->get_url() );
	}

	public function test_private_branch_resolution_uses_exact_basic_auth_then_prepares_immutable_archive_auth(): void {
		$this->queue(
			array(
				$this->response( 200, $this->branch_body( 'main', strtoupper( self::COMMIT ), 'ACME/EXAMPLE', self::REPOSITORY_UUID ) ),
			)
		);
		$secrets = $this->secrets( array( 'profile' => $this->credential() ) );

		$archive  = $this->preparer( $secrets )->prepare_archive( $this->request( 'main', true, 'profile' ) );
		$requests = $this->requests();

		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example/refs/branches/main?fields=name%2Ctarget.hash%2Ctarget.repository.uuid%2Ctarget.repository.full_name',
			$requests[0]['url']
		);
		self::assertSame( $this->basic_authorization(), $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( 'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip', $archive->get_url() );
		self::assertStringNotContainsString( self::TOKEN, $archive->get_url() );
		self::assertStringNotContainsString( self::EMAIL, $archive->get_url() );
		self::assertCount( 1, $this->archive_filters() );
		self::assertCount( 1, $this->archive_actions() );
	}

	public function test_manual_full_commit_without_expected_branch_uses_commit_verification(): void {
		$this->queue(
			array(
				$this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$archive  = $this->preparer( $this->secrets( array( 'profile' => $this->credential() ) ) )
			->prepare_archive( $this->request( strtoupper( self::COMMIT ), true, 'profile' ) );
		$requests = $this->requests();

		self::assertCount( 1, $requests );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example/commit/' . self::COMMIT . '?fields=hash%2Crepository.uuid%2Crepository.full_name',
			$requests[0]['url']
		);
		self::assertSame( $this->basic_authorization(), $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( 'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip', $archive->get_url() );
		self::assertCount( 1, $this->archive_filters() );
		self::assertCount( 1, $this->archive_actions() );
	}

	public function test_webhook_commit_checks_the_configured_branch_head_before_preparing_archive_authentication(): void {
		$branch = 'release/candidate';
		$this->queue(
			array(
				$this->response(
					200,
					$this->branch_body( $branch, strtoupper( self::COMMIT ), 'ACME/EXAMPLE', self::REPOSITORY_UUID )
				),
			)
		);
		$archive  = $this->preparer( $this->secrets( array( 'profile' => $this->credential() ) ) )
			->prepare_archive( $this->request( strtoupper( self::COMMIT ), true, 'profile', 'acme/example', $branch ) );
		$requests = $this->requests();

		self::assertCount( 1, $requests );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example/refs/branches/release/candidate?fields=name%2Ctarget.hash%2Ctarget.repository.uuid%2Ctarget.repository.full_name',
			$requests[0]['url']
		);
		self::assertSame( $this->basic_authorization(), $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( 'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip', $archive->get_url() );
		self::assertCount( 1, $this->archive_filters() );
		self::assertCount( 1, $this->archive_actions() );
	}

	public function test_public_webhook_commit_checks_the_configured_branch_anonymously(): void {
		$this->queue(
			array(
				$this->response(
					200,
					$this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID )
				),
			)
		);
		$archive  = $this->preparer()->prepare_archive(
			$this->request( self::COMMIT, false, null, 'acme/example', 'main' )
		);
		$requests = $this->requests();

		self::assertCount( 1, $requests );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example/refs/branches/main?fields=name%2Ctarget.hash%2Ctarget.repository.uuid%2Ctarget.repository.full_name',
			$requests[0]['url']
		);
		self::assertArrayNotHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertSame( 'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip', $archive->get_url() );
		$this->assert_no_archive_hooks();
	}

	public function test_automatic_archive_rechecks_the_branch_immediately_before_mutation(): void {
		$this->queue(
			array(
				$this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
				$this->response( 200, $this->branch_body( 'main', self::OTHER_COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$archive = $this->preparer()->prepare_archive(
			$this->request( self::COMMIT, false, null, 'acme/example', 'main' )
		);

		try {
			$archive->verify_current_head();
			self::fail( 'The second Bitbucket head check must reject a branch that moved before mutation.' );
		} catch ( \RAN\RepositoryProvider\StaleDeployment $exception ) {
			self::assertSame( 409, $exception->getCode() );
		}

		self::assertCount( 2, $this->requests() );
	}

	public function test_private_head_recheck_uses_rotated_credentials_but_archive_keeps_its_initial_authorization(): void {
		$this->queue(
			array(
				$this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
				$this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$secrets           = $this->secrets( array( 'profile' => $this->credential() ) );
		$archive           = $this->preparer( $secrets )->prepare_archive(
			$this->request( self::COMMIT, true, 'profile', 'acme/example', 'main' )
		);
		$rotated           = $this->credential( 'ACME' );
		$rotated['secret'] = 'rotated-bitbucket-archive-token-canary';
		$secrets->replace_material( 'profile', $rotated );

		$archive->verify_current_head();

		self::assertSame( array( array( 'bb', 'profile' ), array( 'bb', 'profile' ) ), $secrets->material_lookups );
		$requests = $this->requests();
		self::assertCount( 2, $requests );
		self::assertSame( $requests[0]['url'], $requests[1]['url'] );
		self::assertSame( $this->basic_authorization(), $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( $this->basic_authorization( $rotated['secret'] ), $requests[1]['arguments']['headers']['Authorization'] );
		$callback  = $this->archive_filters()[0]['callback'];
		$arguments = $callback( array( 'headers' => array() ), $archive->get_url() );
		self::assertSame( $this->basic_authorization(), $arguments['headers']['Authorization'] );
		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_private_head_recheck_rejects_removed_invalid_or_wrong_workspace_credentials_before_http(): void {
		$fixtures = array(
			'removed'         => array( null, 'The selected Bitbucket credential is unavailable or invalid.' ),
			'invalid'         => array( array(), 'The selected Bitbucket credential is unavailable or invalid.' ),
			'other workspace' => array( $this->credential( 'other' ), 'The selected Bitbucket credential belongs to another workspace.' ),
		);

		foreach ( $fixtures as $context => [$replacement, $message] ) {
			$this->reset_harness();
			$this->queue( array( $this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ) ) );
			$secrets = $this->secrets( array( 'profile' => $this->credential() ) );
			$archive = $this->preparer( $secrets )->prepare_archive(
				$this->request( self::COMMIT, true, 'profile', 'acme/example', 'main' )
			);
			$secrets->replace_material( 'profile', $replacement );

			try {
				$archive->verify_current_head();
				self::fail( 'Expected a changed credential to reject the late head check: ' . $context );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 400, $exception->getCode(), $context );
				self::assertSame( $message, $exception->getMessage(), $context );
				$this->assert_safe_failure( $exception, $context );
			} finally {
				$archive->cleanup();
			}

			self::assertSame( array( array( 'bb', 'profile' ), array( 'bb', 'profile' ) ), $secrets->material_lookups, $context );
			self::assertCount( 1, $this->requests(), $context );
			$this->assert_no_archive_hooks( $context );
		}
	}

	public function test_public_head_recheck_without_credential_stays_anonymous_at_both_reads(): void {
		$this->queue(
			array(
				$this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
				$this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$secrets = $this->secrets( array( 'profile' => $this->credential( 'other' ) ) );
		$archive = $this->preparer( $secrets )->prepare_archive(
			$this->request( self::COMMIT, false, null, 'acme/example', 'main' )
		);
		$secrets->replace_material( 'profile', null );
		$archive->verify_current_head();

		self::assertSame( array(), $secrets->material_lookups );
		self::assertCount( 2, $this->requests() );
		foreach ( $this->requests() as $request ) {
			self::assertArrayNotHasKey( 'Authorization', $request['arguments']['headers'] );
		}
		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_public_head_recheck_with_explicit_credential_authenticates_both_reads_and_validates_credential(): void {
		$this->queue(
			array(
				$this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
				$this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$secrets           = $this->secrets( array( 'profile' => $this->credential( 'other' ) ) );
		$archive           = $this->preparer( $secrets )->prepare_archive(
			$this->request( self::COMMIT, false, 'profile', 'acme/example', 'main' )
		);
		$rotated           = $this->credential( 'another' );
		$rotated['secret'] = 'rotated-public-archive-token-canary';
		$secrets->replace_material( 'profile', $rotated );

		$archive->verify_current_head();

		self::assertSame( array( array( 'bb', 'profile' ), array( 'bb', 'profile' ) ), $secrets->material_lookups );
		$requests = $this->requests();
		self::assertCount( 2, $requests );
		self::assertSame( $this->basic_authorization(), $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( $this->basic_authorization( $rotated['secret'] ), $requests[1]['arguments']['headers']['Authorization'] );

		$secrets->replace_material( 'profile', null );

		try {
			$archive->verify_current_head();
			self::fail( 'Expected a removed explicit credential to fail public head recheck.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			self::assertSame( 'The selected Bitbucket credential is unavailable or invalid.', $exception->getMessage() );
			$this->assert_safe_failure( $exception );
		} finally {
			$archive->cleanup();
		}

		self::assertCount( 2, $this->requests() );
		$this->assert_no_archive_hooks();
	}

	public function test_expected_branch_rejects_non_commit_ref_before_http_or_archive_authentication(): void {
		try {
			$this->preparer( $this->secrets( array( 'profile' => $this->credential() ) ) )
				->prepare_archive( $this->request( 'main', true, 'profile', 'acme/example', 'main' ) );
			self::fail( 'An expected branch must be paired with an immutable commit.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			self::assertSame( 'The Bitbucket deployment event does not contain a valid commit.', $exception->getMessage() );
		}

		self::assertSame( array(), $this->requests() );
		$this->assert_no_archive_hooks();
	}

	public function test_stale_or_mismatched_webhook_branch_responses_fail_before_archive_authentication(): void {
		$fixtures = array(
			'stale head'          => array(
				$this->branch_body( 'main', self::OTHER_COMMIT, 'acme/example', self::REPOSITORY_UUID ),
				409,
				'The Bitbucket deployment event is stale because the configured branch has moved.',
			),
			'branch mismatch'     => array(
				$this->branch_body( 'other', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ),
				502,
				null,
			),
			'repository mismatch' => array(
				$this->branch_body( 'main', self::COMMIT, 'other/example', self::REPOSITORY_UUID ),
				502,
				null,
			),
			'uuid mismatch'       => array(
				$this->branch_body( 'main', self::COMMIT, 'acme/example', '{other-uuid}' ),
				502,
				null,
			),
		);

		foreach ( $fixtures as $name => [$body, $code, $expected_message] ) {
			$context = (string) $name;
			$this->reset_harness();
			$this->queue( array( $this->response( 200, $body ) ) );

			try {
				$this->preparer( $this->secrets( array( 'profile' => $this->credential() ) ) )
					->prepare_archive( $this->request( self::COMMIT, true, 'profile', 'acme/example', 'main' ) );
				self::fail( 'Expected the webhook branch guard to reject: ' . $context );
			} catch ( RuntimeException $exception ) {
				self::assertSame( $code, $exception->getCode(), $context );
				if ( null !== $expected_message ) {
					self::assertSame( $expected_message, $exception->getMessage(), $context );
				}
				$this->assert_safe_failure( $exception, $context );
			}

			self::assertCount( 1, $this->requests(), $context );
			self::assertSame(
				'https://api.bitbucket.org/2.0/repositories/acme/example/refs/branches/main?fields=name%2Ctarget.hash%2Ctarget.repository.uuid%2Ctarget.repository.full_name',
				$this->requests()[0]['url'],
				$context
			);
			self::assertSame( $this->basic_authorization(), $this->requests()[0]['arguments']['headers']['Authorization'], $context );
			$this->assert_no_archive_hooks( $context );
		}
	}

	public function test_invalid_provider_repository_ref_credential_and_workspace_fail_before_http_or_hooks(): void {
		$fixtures = array(
			'repository traversal'      => array(
				fn (): ArchiveRequest => $this->request( self::COMMIT, false, null, 'acme/../example' ),
				null,
			),
			'ref traversal'             => array(
				fn (): ArchiveRequest => $this->request( '../main', false ),
				null,
			),
			'ref repeated slash'        => array(
				fn (): ArchiveRequest => $this->request( 'feature//candidate', false ),
				null,
			),
			'ref control'               => array(
				fn (): ArchiveRequest => $this->request( "main\n", false ),
				null,
			),
			'missing credential'        => array(
				fn (): ArchiveRequest => $this->request( self::COMMIT, true, 'missing' ),
				'The selected Bitbucket credential is unavailable or invalid.',
			),
			'public missing credential' => array(
				fn (): ArchiveRequest => $this->request( self::COMMIT, false, 'missing' ),
				'The selected Bitbucket credential is unavailable or invalid.',
			),
			'implicit credential'       => array(
				fn (): ArchiveRequest => $this->request( self::COMMIT, true ),
				'A private Bitbucket repository requires an explicit credential.',
			),
		);

		foreach ( $fixtures as $name => [$request_factory, $expected_message] ) {
			$this->reset_harness();

			try {
				$this->preparer()->prepare_archive( $request_factory() );
				self::fail( 'Expected invalid archive input to fail: ' . $name );
			} catch ( \Throwable $exception ) {
				if ( null !== $expected_message ) {
					self::assertSame( 400, $exception->getCode(), $name );
					self::assertSame( $expected_message, $exception->getMessage(), $name );
				}
				$this->assert_safe_failure( $exception, $name );
			}

			self::assertSame( array(), $this->requests(), $name );
			$this->assert_no_archive_hooks( $name );
		}

		$this->reset_harness();
		$secrets = $this->secrets( array( 'other' => $this->credential( 'other' ) ) );

		try {
			$this->preparer( $secrets )->prepare_archive( $this->request( self::COMMIT, true, 'other' ) );
			self::fail( 'Expected a credential for another workspace to fail for a private repository.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode(), 'private workspace mismatch' );
			self::assertSame( 'The selected Bitbucket credential belongs to another workspace.', $exception->getMessage(), 'private workspace mismatch' );
			$this->assert_safe_failure( $exception, 'private workspace mismatch' );
		}

		self::assertSame( array(), $this->requests() );
		$this->assert_no_archive_hooks();
	}

	public function test_branch_status_transport_and_malformed_responses_fail_safely_without_archive_hooks(): void {
		$fixtures = array(
			'transport'           => array( new BitbucketCredentialValidationTransportError(), 502, 'Bitbucket could not resolve the requested revision.' ),
			'blocked transport'   => array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ), 502, 'This site blocked the Bitbucket API request.' ),
			'local policy error'  => array( new BitbucketCredentialValidationTransportError( 'local_policy_canary' ), 502, 'Bitbucket could not resolve the requested revision.' ),
			'no transport'        => array( new BitbucketCredentialValidationTransportError( 'http_failure' ), 502, 'Bitbucket could not resolve the requested revision.' ),
			'400'                 => array( $this->response( 400, $this->error_body() ), 400, null ),
			'401'                 => array( $this->response( 401, $this->error_body() ), 401, null ),
			'403'                 => array( $this->response( 403, $this->error_body() ), 403, null ),
			'404'                 => array( $this->response( 404, $this->error_body() ), 404, null ),
			'410'                 => array( $this->response( 410, $this->error_body() ), 410, null ),
			'429'                 => array( $this->response( 429, $this->error_body() ), 429, null ),
			'503'                 => array( $this->response( 503, $this->error_body() ), 502, 'Bitbucket could not resolve the requested revision.' ),
			'502'                 => array( $this->response( 502, $this->error_body() ), 502, 'Bitbucket could not resolve the requested revision.' ),
			'504'                 => array( $this->response( 504, $this->error_body() ), 504, 'Bitbucket could not resolve the requested revision.' ),
			'500'                 => array( $this->response( 500, $this->error_body() ), 502, null ),
			'501'                 => array( $this->response( 501, $this->error_body() ), 502, null ),
			'505'                 => array( $this->response( 505, $this->error_body() ), 502, null ),
			'not json'            => array( $this->response( 200, self::RESPONSE_CANARY ), 502, null ),
			'null json'           => array( $this->response( 200, 'null' ), 502, null ),
			'scalar json'         => array( $this->response( 200, '42' ), 502, null ),
			'scalar target'       => array( $this->response( 200, '{"name":"main","target":42}' ), 502, null ),
			'scalar repository'   => array(
				$this->response(
					200,
					$this->json(
						array(
							'name'   => 'main',
							'target' => array(
								'hash'       => self::COMMIT,
								'repository' => 42,
							),
						)
					)
				),
				502,
				null,
			),
			'missing repository'  => array(
				$this->response(
					200,
					$this->json(
						array(
							'name'   => 'main',
							'target' => array( 'hash' => self::COMMIT ),
						)
					)
				),
				502,
				null,
			),
			'missing target'      => array( $this->response( 200, '{"name":"main"}' ), 502, null ),
			'branch mismatch'     => array( $this->response( 200, $this->branch_body( 'other', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ), 502, null ),
			'invalid hash'        => array( $this->response( 200, $this->branch_body( 'main', 'not-a-hash', 'acme/example', self::REPOSITORY_UUID ) ), 502, null ),
			'repository mismatch' => array( $this->response( 200, $this->branch_body( 'main', self::COMMIT, 'other/example', self::REPOSITORY_UUID ) ), 502, null ),
			'uuid mismatch'       => array( $this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', '{other-uuid}' ) ), 502, null ),
		);

		foreach ( $fixtures as $name => [$response, $code, $expected_message] ) {
			$context = (string) $name;
			$this->reset_harness();
			$this->queue( '404' === $context ? array( $response, $response, $response ) : array( $response ) );

			try {
				$this->preparer( $this->secrets( array( 'profile' => $this->credential() ) ) )
					->prepare_archive( $this->request( 'main', true, 'profile' ) );
				self::fail( 'Expected branch resolution failure: ' . $context );
			} catch ( RuntimeException $exception ) {
				self::assertSame( $code, $exception->getCode(), $context );
				if ( null !== $expected_message ) {
					self::assertSame( $expected_message, $exception->getMessage(), $context );
				}
				$this->assert_safe_failure( $exception, $context );
			}

			self::assertCount( '404' === $context ? 3 : 1, $this->requests(), $context );
			self::assertStringNotContainsString( self::TOKEN, $this->requests()[0]['url'], $context );
			self::assertStringNotContainsString( self::EMAIL, $this->requests()[0]['url'], $context );
			$this->assert_no_archive_hooks( $context );
		}
	}

	public function test_direct_commit_status_transport_and_identity_failures_are_safe_and_hook_free(): void {
		$fixtures = array(
			'transport'           => array( new BitbucketCredentialValidationTransportError(), 502, 'Bitbucket could not resolve the requested revision.' ),
			'blocked transport'   => array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ), 502, 'This site blocked the Bitbucket API request.' ),
			'local policy error'  => array( new BitbucketCredentialValidationTransportError( 'local_policy_canary' ), 502, 'Bitbucket could not resolve the requested revision.' ),
			'no transport'        => array( new BitbucketCredentialValidationTransportError( 'http_failure' ), 502, 'Bitbucket could not resolve the requested revision.' ),
			'400'                 => array( $this->response( 400, $this->error_body() ), 400, null ),
			'401'                 => array( $this->response( 401, $this->error_body() ), 401, null ),
			'403'                 => array( $this->response( 403, $this->error_body() ), 403, null ),
			'404'                 => array( $this->response( 404, $this->error_body() ), 404, null ),
			'410'                 => array( $this->response( 410, $this->error_body() ), 410, null ),
			'429'                 => array( $this->response( 429, $this->error_body() ), 429, null ),
			'503'                 => array( $this->response( 503, $this->error_body() ), 502, 'Bitbucket could not resolve the requested revision.' ),
			'502'                 => array( $this->response( 502, $this->error_body() ), 502, 'Bitbucket could not resolve the requested revision.' ),
			'504'                 => array( $this->response( 504, $this->error_body() ), 504, 'Bitbucket could not resolve the requested revision.' ),
			'500'                 => array( $this->response( 500, $this->error_body() ), 502, null ),
			'501'                 => array( $this->response( 501, $this->error_body() ), 502, null ),
			'505'                 => array( $this->response( 505, $this->error_body() ), 502, null ),
			'not json'            => array( $this->response( 200, self::RESPONSE_CANARY ), 502, null ),
			'missing repository'  => array( $this->response( 200, $this->json( array( 'hash' => self::COMMIT ) ) ), 502, null ),
			'hash mismatch'       => array( $this->response( 200, $this->commit_body( self::OTHER_COMMIT, 'acme/example', self::REPOSITORY_UUID ) ), 502, null ),
			'repository mismatch' => array( $this->response( 200, $this->commit_body( self::COMMIT, 'other/example', self::REPOSITORY_UUID ) ), 502, null ),
			'uuid mismatch'       => array( $this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', '{other-uuid}' ) ), 502, null ),
		);

		foreach ( $fixtures as $name => [$response, $code, $expected_message] ) {
			$context = (string) $name;
			$this->reset_harness();
			$this->queue( array( $response ) );

			try {
				$this->preparer( $this->secrets( array( 'profile' => $this->credential() ) ) )
					->prepare_archive( $this->request( self::COMMIT, true, 'profile' ) );
				self::fail( 'Expected direct commit verification failure: ' . $context );
			} catch ( RuntimeException $exception ) {
				self::assertSame( $code, $exception->getCode(), $context );
				if ( null !== $expected_message ) {
					self::assertSame( $expected_message, $exception->getMessage(), $context );
				}
				$this->assert_safe_failure( $exception, $context );
			}

			self::assertCount( 1, $this->requests(), $context );
			self::assertSame(
				'https://api.bitbucket.org/2.0/repositories/acme/example/commit/' . self::COMMIT . '?fields=hash%2Crepository.uuid%2Crepository.full_name',
				$this->requests()[0]['url'],
				$context
			);
			self::assertSame( $this->basic_authorization(), $this->requests()[0]['arguments']['headers']['Authorization'], $context );
			self::assertStringNotContainsString( self::TOKEN, $this->requests()[0]['url'], $context );
			self::assertStringNotContainsString( self::EMAIL, $this->requests()[0]['url'], $context );
			$this->assert_no_archive_hooks( $context );
		}
	}

	public function test_invalid_url_has_distinct_fixed_code_and_message_without_http_or_hooks(): void {
		\RAN\Booster\Bitbucket\bitbucket_credential_validation_parse_url_override( static fn (): false => false );

		try {
			$this->preparer( $this->secrets( array( 'profile' => $this->credential() ) ) )
				->prepare_archive( $this->request( 'main', true, 'profile' ) );
			self::fail( 'Expected invalid API URL guard to reject archive resolution.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 500, $exception->getCode() );
			self::assertSame( 'The Bitbucket API request URL is not allowed.', $exception->getMessage() );
			$this->assert_safe_failure( $exception );
		}

		self::assertSame( array(), $this->requests() );
		$this->assert_no_archive_hooks();
	}

	public function test_credential_store_failure_is_distinguished_from_missing_or_malformed_credential(): void {
		$failing_secrets = new class() extends \RAN\Secrets\SecretsFile {
			public function __construct() {
				parent::__construct( null, array() );
			}

			/** @return array<string, mixed>|null */
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
				unset( $provider, $id );
				throw new RuntimeException( 'store-failure-secret-canary' );
			}
		};

		$preparer = new BitbucketArchivePreparer(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $failing_secrets ) ),
			new BitbucketApiClient()
		);

		try {
			$preparer->prepare_archive( $this->request( self::COMMIT, true, 'profile' ) );
			self::fail( 'Expected credential store failure to throw 503.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 503, $exception->getCode() );
			self::assertSame( 'The Bitbucket credential store is unavailable.', $exception->getMessage() );
			self::assertStringNotContainsString( 'store-failure-secret-canary', $exception->getMessage() );
			$this->assert_safe_failure( $exception );
		}

		self::assertSame( array(), $this->requests() );
		$this->assert_no_archive_hooks();

		$this->reset_harness();
		$this->queue( array( $this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ) ) );
		$toggle_secrets = new class( $this->credential() ) extends \RAN\Secrets\SecretsFile {
			public bool $fail_store = false;

			/** @param array<string, mixed> $material */
			public function __construct( private array $material ) {
				parent::__construct( null, array() );
			}

			/** @return array<string, mixed> */
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): array {
				unset( $provider, $id );
				if ( $this->fail_store ) {
					throw new RuntimeException( 'head-recheck-store-canary' );
				}

				return $this->material;
			}
		};

		$head_preparer              = new BitbucketArchivePreparer(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $toggle_secrets ) ),
			new BitbucketApiClient()
		);
		$archive                    = $head_preparer->prepare_archive( $this->request( self::COMMIT, true, 'profile', 'acme/example', 'main' ) );
		$toggle_secrets->fail_store = true;

		try {
			$archive->verify_current_head();
			self::fail( 'Expected credential store failure during head recheck to throw 503.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 503, $exception->getCode() );
			self::assertSame( 'The Bitbucket credential store is unavailable.', $exception->getMessage() );
			self::assertStringNotContainsString( 'head-recheck-store-canary', $exception->getMessage() );
		} finally {
			$archive->cleanup();
		}

		self::assertCount( 1, $this->requests() );
		$this->assert_no_archive_hooks();
	}

	public function test_private_authentication_is_one_shot_and_bound_to_the_exact_immutable_archive(): void {
		$archive  = $this->private_immutable_archive();
		$callback = $this->archive_filters()[0]['callback'];
		$url      = $archive->get_url();
		$hostile  = array(
			'https://example.test/archive.zip',
			'https://bitbucket.org.evil.test/acme/example/get/' . self::COMMIT . '.zip',
			'https://bitbucket.org/acme/other/get/' . self::COMMIT . '.zip',
			'https://bitbucket.org/acme/example/get/' . self::OTHER_COMMIT . '.zip',
			'http://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip',
			$url . '?download=1',
			$url . '#fragment',
		);

		foreach ( $hostile as $candidate ) {
			$arguments = $callback( array( 'headers' => array( 'Existing' => 'value' ) ), $candidate );

			self::assertSame( array( 'Existing' => 'value' ), $arguments['headers'], $candidate );
			self::assertCount( 1, $this->archive_filters(), $candidate );
		}

		$arguments = $callback( array( 'headers' => array( 'Existing' => 'value' ) ), $url );

		self::assertSame( 'value', $arguments['headers']['Existing'] );
		self::assertSame( $this->basic_authorization(), $arguments['headers']['Authorization'] );
		self::assertSame( array(), $this->archive_filters() );
		self::assertCount( 1, $this->archive_actions() );

		try {
			$callback( array( 'headers' => array() ), $url );
			self::fail( 'Expected consumed archive authentication to remain unavailable.' );
		} catch ( RuntimeException $exception ) {
			$this->assert_safe_failure( $exception );
		}
	}

	public function test_redirect_scrubber_only_removes_auth_inherited_from_the_exact_archive_origin(): void {
		$archive           = $this->private_immutable_archive();
		$request_callback  = $this->archive_filters()[0]['callback'];
		$redirect_callback = $this->archive_actions()[0]['callback'];
		$url               = $archive->get_url();
		$arguments         = $request_callback( array( 'headers' => array() ), $url );
		$location          = 'https://bbuseruploads.example.test/signed/archive.zip';
		$unrelated_headers = $arguments['headers'];
		$archive_headers   = array(
			'authorization' => $arguments['headers']['Authorization'],
			'Existing'      => 'value',
		);

		call_user_func_array(
			$redirect_callback,
			array( &$location, &$unrelated_headers, null, array(), (object) array( 'url' => 'https://example.test/' ) )
		);
		self::assertArrayHasKey( 'Authorization', $unrelated_headers );

		call_user_func_array(
			$redirect_callback,
			array( &$location, &$archive_headers, null, array(), (object) array( 'url' => $url ) )
		);
		self::assertArrayNotHasKey( 'authorization', $archive_headers );
		self::assertSame( 'value', $archive_headers['Existing'] );
		self::assertStringNotContainsString( self::TOKEN, $location );

		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_cleanup_is_idempotent_before_and_after_authentication(): void {
		$cancelled = $this->private_immutable_archive();
		$callback  = $this->archive_filters()[0]['callback'];

		$cancelled->cleanup();
		$cancelled->cleanup();
		$this->assert_no_archive_hooks();

		try {
			$callback( array( 'headers' => array() ), $cancelled->get_url() );
			self::fail( 'Expected cleaned archive authentication to remain unavailable.' );
		} catch ( RuntimeException $exception ) {
			$this->assert_safe_failure( $exception );
		}

		$consumed = $this->private_immutable_archive();
		$this->archive_filters()[0]['callback']( array( 'headers' => array() ), $consumed->get_url() );
		$consumed->cleanup();
		$consumed->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_private_archive_exposes_only_its_immutable_resolved_ref(): void {
		$archive = $this->private_immutable_archive();

		self::assertSame( self::COMMIT, $archive->get_resolved_ref() );
		self::assertStringNotContainsString( self::TOKEN, $archive->get_url() );
		self::assertStringNotContainsString( self::EMAIL, $archive->get_url() );
		$archive->cleanup();

		$this->assert_no_archive_hooks();
	}

	private function private_immutable_archive(): AuthenticatedPreparedArchive {
		$this->queue(
			array(
				$this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$archive = $this->preparer( $this->secrets( array( 'profile' => $this->credential() ) ) )
			->prepare_archive( $this->request( self::COMMIT, true, 'profile' ) );

		self::assertInstanceOf( AuthenticatedPreparedArchive::class, $archive );

		return $archive;
	}

	private function preparer( ?BitbucketRepositoryBrowserSecretsStub $secrets = null ): BitbucketArchivePreparer {
		return new BitbucketArchivePreparer(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $secrets ?? $this->secrets() ) ),
			new BitbucketApiClient()
		);
	}

	private function request(
		string $ref,
		bool $is_private,
		?string $credential_id = null,
		string $full_name = 'acme/example',
		?string $expected_branch = null
	): ArchiveRequest {
		return new ArchiveRequest(
			new RepositoryReference( $full_name, self::REPOSITORY_UUID, $is_private, $credential_id ),
			$ref,
			$expected_branch
		);
	}

	/** @param array<string, array<string, mixed>> $materials */
	private function secrets( array $materials = array() ): BitbucketRepositoryBrowserSecretsStub {
		return new BitbucketRepositoryBrowserSecretsStub( $materials );
	}

	/** @return array<string, mixed> */
	private function credential( string $workspace = 'acme' ): array {
		return array(
			'id'            => 'profile',
			'provider'      => 'bb',
			'label'         => 'Archive deployment',
			'kind'          => 'api-token',
			'configuration' => array(
				'workspace' => $workspace,
				'email'     => self::EMAIL,
			),
			'secret'        => self::TOKEN,
			'source'        => 'file',
			'immutable'     => false,
			'configured'    => true,
		);
	}

	private function basic_authorization( string $token = self::TOKEN ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Assert Bitbucket's required Basic wire value.
		return 'Basic ' . base64_encode( self::EMAIL . ':' . $token );
	}

	private function branch_body( string $name, string $hash, string $full_name, string $uuid ): string {
		return $this->json(
			array(
				'name'   => $name,
				'target' => array(
					'hash'       => $hash,
					'repository' => array(
						'full_name' => $full_name,
						'uuid'      => $uuid,
					),
				),
			)
		);
	}

	private function commit_body( string $hash, string $full_name, string $uuid ): string {
		return $this->json(
			array(
				'hash'       => $hash,
				'repository' => array(
					'full_name' => $full_name,
					'uuid'      => $uuid,
				),
			)
		);
	}

	public function test_commit_validation_rejects_trailing_newline_in_request_and_response(): void {
		$sha_with_newline = self::COMMIT . "\n";

		try {
			$this->preparer()->prepare_archive(
				new ArchiveRequest(
					new RepositoryReference( 'acme/example', self::REPOSITORY_UUID, false, null ),
					$sha_with_newline,
					'main'
				)
			);
			self::fail( 'Expected commit with trailing newline to fail with expected branch.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'The Bitbucket deployment event does not contain a valid commit.', $exception->getMessage() );
			self::assertSame( array(), $this->requests() );
		}

		try {
			$this->preparer()->prepare_archive( $this->request( $sha_with_newline, false ) );
			self::fail( 'Expected commit with trailing newline to fail without expected branch.' );
		} catch ( RuntimeException ) {
			self::assertSame( array(), $this->requests() );
		}

		$this->queue(
			array(
				$this->response(
					200,
					$this->branch_body( 'main', $sha_with_newline, 'acme/example', self::REPOSITORY_UUID )
				),
			)
		);
		try {
			$this->preparer()->prepare_archive( $this->request( 'main', false ) );
			self::fail( 'Expected branch response commit hash with trailing newline to fail.' );
		} catch ( RuntimeException $exception ) {
			$this->assert_safe_failure( $exception );
		}
	}

	public function test_missing_branch_after_tag_fallback_distinguishes_ref_not_found_from_no_access(): void {
		// Readable repository: branch 404 + tag 404 + matching repository probe 200 -> ref_not_found.
		$this->queue(
			array(
				$this->response( 404, $this->error_body() ),
				$this->response( 404, $this->error_body() ),
				$this->response(
					200,
					$this->json(
						array(
							'uuid'      => self::REPOSITORY_UUID,
							'full_name' => 'acme/example',
						)
					)
				),
			)
		);

		try {
			$this->preparer()->prepare_archive( $this->request( 'missing-branch', false ) );
			self::fail( 'Expected missing branch on readable repository to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 404, $exception->getCode() );
			self::assertSame( 'ref_not_found', $exception->failure->reason );
			self::assertSame( 404, $exception->failure->http_status );
			self::assertStringNotContainsString( 'tag', strtolower( $exception->getMessage() ) );
			$this->assert_safe_failure( $exception );
		}

		$requests = $this->requests();
		self::assertCount( 3, $requests );
		self::assertStringContainsString( '/refs/branches/missing-branch?', $requests[0]['url'] );
		self::assertStringContainsString( '/refs/tags/missing-branch?', $requests[1]['url'] );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example?fields=uuid%2Cfull_name',
			$requests[2]['url']
		);
		$this->assert_no_archive_hooks();

		// Unreadable or missing repository: branch 404 + tag 404 + repository probe 404 -> repository_not_found_or_no_access.
		$this->reset_harness();
		$this->queue(
			array(
				$this->response( 404, $this->error_body() ),
				$this->response( 404, $this->error_body() ),
				$this->response( 404, $this->error_body() ),
			)
		);

		try {
			$this->preparer()->prepare_archive( $this->request( 'missing-branch', false ) );
			self::fail( 'Expected missing branch on unreadable repository to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 404, $exception->getCode() );
			self::assertSame( 'repository_not_found_or_no_access', $exception->failure->reason );
			self::assertSame( 404, $exception->failure->http_status );
			self::assertStringNotContainsString( 'tag', strtolower( $exception->getMessage() ) );
			$this->assert_safe_failure( $exception );
		}

		// Mismatched repository identity on probe never claims ref_not_found.
		$this->reset_harness();
		$this->queue(
			array(
				$this->response( 404, $this->error_body() ),
				$this->response( 404, $this->error_body() ),
				$this->response(
					200,
					$this->json(
						array(
							'uuid'      => '{other-uuid}',
							'full_name' => 'acme/example',
						)
					)
				),
			)
		);

		try {
			$this->preparer()->prepare_archive( $this->request( 'missing-branch', false ) );
			self::fail( 'Expected mismatched probe identity to fail as repository_not_found_or_no_access.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 404, $exception->getCode() );
			self::assertSame( 'repository_not_found_or_no_access', $exception->failure->reason );
		}

		// Webhook expected_branch 404 probes directly without tag fallback.
		$this->reset_harness();
		$this->queue(
			array(
				$this->response( 404, $this->error_body() ),
				$this->response(
					200,
					$this->json(
						array(
							'uuid'      => self::REPOSITORY_UUID,
							'full_name' => 'acme/example',
						)
					)
				),
			)
		);

		try {
			$this->preparer()->prepare_archive( $this->request( self::COMMIT, false, null, 'acme/example', 'deleted-branch' ) );
			self::fail( 'Expected missing webhook branch on readable repository to throw ref_not_found.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 404, $exception->getCode() );
			self::assertSame( 'ref_not_found', $exception->failure->reason );
		}

		self::assertCount( 2, $this->requests() );
		self::assertStringContainsString( '/refs/branches/deleted-branch?', $this->requests()[0]['url'] );
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example?fields=uuid%2Cfull_name',
			$this->requests()[1]['url']
		);

		// Tag fallback or probe 429 carries typed rate-limit headers without swallowing them.
		$this->reset_harness();
		$this->queue(
			array(
				$this->response( 404, $this->error_body() ),
				$this->response( 404, $this->error_body() ),
				$this->response(
					429,
					$this->error_body(),
					array(
						'Retry-After'       => '300',
						'X-RateLimit-Reset' => '1765856000',
					)
				),
			)
		);

		try {
			$this->preparer()->prepare_archive( $this->request( 'missing-branch', false ) );
			self::fail( 'Expected rate-limited repository probe to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			$carried = ProviderFailure::carried( $exception );
			self::assertNotNull( $carried );
			self::assertSame( 429, $exception->getCode() );
			self::assertSame( 'rate_limited', $carried->reason );
			self::assertSame( 300, $carried->retry_after );
			self::assertSame( 1765856000, $carried->reset_at );
			$this->assert_safe_failure( $exception );
		}
	}

	public function test_rate_limited_archive_resolution_carries_typed_retry_headers(): void {
		$this->queue(
			array(
				$this->response(
					429,
					$this->error_body(),
					array(
						'Retry-After'       => '90',
						'X-RateLimit-Reset' => '1765857000',
					)
				),
			)
		);

		try {
			$this->preparer()->prepare_archive( $this->request( 'main', false ) );
			self::fail( 'Expected rate-limited branch resolution to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 429, $exception->getCode() );
			self::assertSame( 'rate_limited', $exception->failure->reason );
			self::assertSame( 90, $exception->failure->retry_after );
			self::assertSame( 1765857000, $exception->failure->reset_at );
			$this->assert_safe_failure( $exception );
		}

		$this->assert_no_archive_hooks();
	}

	private function error_body(): string {
		return '{"error":"' . self::RESPONSE_CANARY . '"}';
	}

	private function json( mixed $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated JSON fixture encoding outside WordPress runtime.
		$json = json_encode( $value );

		self::assertIsString( $json );

		return $json;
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

	/** @param list<mixed> $responses */
	private function queue( array $responses ): void {
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( $responses );
	}

	/** @return list<array{url: string, arguments: array<string, mixed>}> */
	private function requests(): array {
		return \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();
	}

	/** @return list<array{callback: callable, priority: int, accepted_args: int}> */
	private function archive_filters(): array {
		return \RAN\RepositoryProvider\authenticated_archive_filters( 'http_request_args' );
	}

	/** @return list<array{callback: callable, priority: int, accepted_args: int}> */
	private function archive_actions(): array {
		return \RAN\RepositoryProvider\authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK );
	}

	private function assert_no_archive_hooks( string $context = '' ): void {
		self::assertSame( array(), $this->archive_filters(), $context );
		self::assertSame( array(), $this->archive_actions(), $context );
	}

	private function assert_safe_failure( \Throwable $exception, string $context = '' ): void {
		self::assertNotSame( '', trim( $exception->getMessage() ), $context );
		self::assertStringNotContainsString( self::TOKEN, $exception->getMessage(), $context );
		self::assertStringNotContainsString( self::EMAIL, $exception->getMessage(), $context );
		self::assertStringNotContainsString( self::RESPONSE_CANARY, $exception->getMessage(), $context );
	}

	private function reset_harness(): void {
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		$this->queue( array() );
	}
}
