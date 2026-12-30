<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

require_once __DIR__ . '/BitbucketCredentialValidatorWordPressFunctions.php';
require_once __DIR__ . '/BitbucketRepositoryBrowserSecretsStub.php';
require_once __DIR__ . '/AuthenticatedPreparedArchiveWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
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
use RAN\UpdaterSupport\V1\FailureText;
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
				409,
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
				if ( 'uuid mismatch' === $context ) {
					self::assertSame( 'repository_identity_changed', ProviderFailure::carried( $exception )?->reason );
				}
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
		/** @var array<string, array{0: mixed, 1: int, 2: ?string, 3: ?string}> $fixtures */
		$fixtures = array(
			'transport'           => array( new BitbucketCredentialValidationTransportError(), 502, 'Bitbucket could not resolve the requested revision.', null ),
			'blocked transport'   => array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ), 504, null, 'blocked_by_site' ),
			'local policy error'  => array( new BitbucketCredentialValidationTransportError( 'local_policy_canary' ), 502, 'Bitbucket could not resolve the requested revision.', null ),
			'no transport'        => array( new BitbucketCredentialValidationTransportError( 'http_failure' ), 502, 'Bitbucket could not resolve the requested revision.', null ),
			'301'                 => array( $this->response( 301, $this->error_body() ), 301, null, 'redirect_blocked' ),
			'400'                 => array( $this->response( 400, $this->error_body() ), 400, null, 'http_4xx_other' ),
			'401'                 => array( $this->response( 401, $this->error_body() ), 401, null, 'credential_rejected' ),
			'403'                 => array( $this->response( 403, $this->error_body() ), 403, null, 'permission_denied' ),
			'404'                 => array( $this->response( 404, $this->error_body() ), 404, null, 'repository_not_found_or_no_access' ),
			'410'                 => array( $this->response( 410, $this->error_body() ), 410, null, 'http_4xx_other' ),
			'429'                 => array( $this->response( 429, $this->error_body() ), 429, null, 'rate_limited' ),
			'503'                 => array( $this->response( 503, $this->error_body() ), 503, null, 'http_5xx' ),
			'502'                 => array( $this->response( 502, $this->error_body() ), 502, null, 'http_5xx' ),
			'504'                 => array( $this->response( 504, $this->error_body() ), 504, null, 'http_5xx' ),
			'500'                 => array( $this->response( 500, $this->error_body() ), 500, null, 'http_5xx' ),
			'501'                 => array( $this->response( 501, $this->error_body() ), 501, null, 'http_5xx' ),
			'505'                 => array( $this->response( 505, $this->error_body() ), 505, null, 'http_5xx' ),
			'not json'            => array( $this->response( 200, self::RESPONSE_CANARY ), 502, null, null ),
			'null json'           => array( $this->response( 200, 'null' ), 502, null, null ),
			'scalar json'         => array( $this->response( 200, '42' ), 502, null, null ),
			'scalar target'       => array( $this->response( 200, '{"name":"main","target":42}' ), 502, null, null ),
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
				null,
			),
			'missing target'      => array( $this->response( 200, '{"name":"main"}' ), 502, null, null ),
			'branch mismatch'     => array( $this->response( 200, $this->branch_body( 'other', self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ), 502, null, null ),
			'invalid hash'        => array( $this->response( 200, $this->branch_body( 'main', 'not-a-hash', 'acme/example', self::REPOSITORY_UUID ) ), 502, null, null ),
			'repository mismatch' => array( $this->response( 200, $this->branch_body( 'main', self::COMMIT, 'other/example', self::REPOSITORY_UUID ) ), 502, null, null ),
			'uuid mismatch'       => array( $this->response( 200, $this->branch_body( 'main', self::COMMIT, 'acme/example', '{other-uuid}' ) ), 409, null, 'repository_identity_changed' ),
		);

		foreach ( $fixtures as $name => [$response, $code, $expected_message, $expected_reason] ) {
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
				if ( null !== $expected_reason ) {
					self::assertInstanceOf( ProviderRequestFailed::class, $exception, $context );
					self::assertSame( $expected_reason, $exception->failure->reason, $context );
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
		/** @var array<string, array{0: mixed, 1: int, 2: ?string, 3: ?string}> $fixtures */
		$fixtures = array(
			'transport'           => array( new BitbucketCredentialValidationTransportError(), 502, 'Bitbucket could not resolve the requested revision.', null ),
			'blocked transport'   => array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ), 504, null, 'blocked_by_site' ),
			'local policy error'  => array( new BitbucketCredentialValidationTransportError( 'local_policy_canary' ), 502, 'Bitbucket could not resolve the requested revision.', null ),
			'no transport'        => array( new BitbucketCredentialValidationTransportError( 'http_failure' ), 502, 'Bitbucket could not resolve the requested revision.', null ),
			'301'                 => array( $this->response( 301, $this->error_body() ), 301, null, 'redirect_blocked' ),
			'400'                 => array( $this->response( 400, $this->error_body() ), 400, null, 'http_4xx_other' ),
			'401'                 => array( $this->response( 401, $this->error_body() ), 401, null, 'credential_rejected' ),
			'403'                 => array( $this->response( 403, $this->error_body() ), 403, null, 'permission_denied' ),
			'404'                 => array( $this->response( 404, $this->error_body() ), 404, null, 'repository_not_found_or_no_access' ),
			'410'                 => array( $this->response( 410, $this->error_body() ), 410, null, 'http_4xx_other' ),
			'429'                 => array( $this->response( 429, $this->error_body() ), 429, null, 'rate_limited' ),
			'503'                 => array( $this->response( 503, $this->error_body() ), 503, null, 'http_5xx' ),
			'502'                 => array( $this->response( 502, $this->error_body() ), 502, null, 'http_5xx' ),
			'504'                 => array( $this->response( 504, $this->error_body() ), 504, null, 'http_5xx' ),
			'500'                 => array( $this->response( 500, $this->error_body() ), 500, null, 'http_5xx' ),
			'501'                 => array( $this->response( 501, $this->error_body() ), 501, null, 'http_5xx' ),
			'505'                 => array( $this->response( 505, $this->error_body() ), 505, null, 'http_5xx' ),
			'not json'            => array( $this->response( 200, self::RESPONSE_CANARY ), 502, null, null ),
			'missing repository'  => array( $this->response( 200, $this->json( array( 'hash' => self::COMMIT ) ) ), 502, null, null ),
			'hash mismatch'       => array( $this->response( 200, $this->commit_body( self::OTHER_COMMIT, 'acme/example', self::REPOSITORY_UUID ) ), 502, null, null ),
			'repository mismatch' => array( $this->response( 200, $this->commit_body( self::COMMIT, 'other/example', self::REPOSITORY_UUID ) ), 502, null, null ),
			'uuid mismatch'       => array( $this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', '{other-uuid}' ) ), 409, null, 'repository_identity_changed' ),
		);

		foreach ( $fixtures as $name => [$response, $code, $expected_message, $expected_reason] ) {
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
				if ( null !== $expected_reason ) {
					self::assertInstanceOf( ProviderRequestFailed::class, $exception, $context );
					self::assertSame( $expected_reason, $exception->failure->reason, $context );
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

	/**
	 * @return array<string, array{
	 *     ref: string,
	 *     expected_branch: ?string,
	 *     probe_response: mixed,
	 *     expected_code: int,
	 *     expected_reason: ?string,
	 *     expected_http_status: ?int,
	 *     expected_retry_after: ?int,
	 *     expected_reset_at: ?int,
	 *     expected_request_count: int
	 * }>
	 */
	public static function missing_branch_probe_cases(): array {
		$error_body = '{"error":"' . self::RESPONSE_CANARY . '"}';

		return array(
			'200 matching uuid after tag fallback' => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"uuid":"' . self::REPOSITORY_UUID . '","full_name":"acme/example"}',
					'headers'  => array(),
				),
				'expected_code'          => 404,
				'expected_reason'        => 'ref_not_found',
				'expected_http_status'   => 404,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'200 matching uuid webhook branch'     => array(
				'ref'                    => self::COMMIT,
				'expected_branch'        => 'deleted-branch',
				'probe_response'         => array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"uuid":"' . self::REPOSITORY_UUID . '","full_name":"acme/example"}',
					'headers'  => array(),
				),
				'expected_code'          => 404,
				'expected_reason'        => 'ref_not_found',
				'expected_http_status'   => 404,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 2,
			),
			'200 mismatched uuid'                  => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"uuid":"{other-uuid}","full_name":"acme/example"}',
					'headers'  => array(),
				),
				'expected_code'          => 409,
				'expected_reason'        => 'repository_identity_changed',
				'expected_http_status'   => null,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'200 non-json body'                    => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 200 ),
					'body'     => 'not-json-' . self::RESPONSE_CANARY,
					'headers'  => array(),
				),
				'expected_code'          => 502,
				'expected_reason'        => null,
				'expected_http_status'   => null,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'404 unreadable repository'            => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 404 ),
					'body'     => $error_body,
					'headers'  => array(),
				),
				'expected_code'          => 404,
				'expected_reason'        => 'repository_not_found_or_no_access',
				'expected_http_status'   => 404,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'403 permission denied'                => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 403 ),
					'body'     => $error_body,
					'headers'  => array(),
				),
				'expected_code'          => 403,
				'expected_reason'        => 'permission_denied',
				'expected_http_status'   => 403,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'410 gone'                             => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 410 ),
					'body'     => $error_body,
					'headers'  => array(),
				),
				'expected_code'          => 410,
				'expected_reason'        => 'http_4xx_other',
				'expected_http_status'   => 410,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'301 redirect'                         => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 301 ),
					'body'     => $error_body,
					'headers'  => array(),
				),
				'expected_code'          => 301,
				'expected_reason'        => 'redirect_blocked',
				'expected_http_status'   => 301,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'408 request timeout'                  => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 408 ),
					'body'     => $error_body,
					'headers'  => array(),
				),
				'expected_code'          => 408,
				'expected_reason'        => 'http_timeout',
				'expected_http_status'   => 408,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'429 rate limited'                     => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 429 ),
					'body'     => $error_body,
					'headers'  => array(
						'Retry-After'       => '300',
						'X-RateLimit-Reset' => '1765856000',
					),
				),
				'expected_code'          => 429,
				'expected_reason'        => 'rate_limited',
				'expected_http_status'   => 429,
				'expected_retry_after'   => 300,
				'expected_reset_at'      => 1765856000,
				'expected_request_count' => 3,
			),
			'504 gateway timeout'                  => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => array(
					'response' => array( 'code' => 504 ),
					'body'     => $error_body,
					'headers'  => array(),
				),
				'expected_code'          => 504,
				'expected_reason'        => 'http_5xx',
				'expected_http_status'   => 504,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
			'blocked by site'                      => array(
				'ref'                    => 'missing-branch',
				'expected_branch'        => null,
				'probe_response'         => new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ),
				'expected_code'          => 504,
				'expected_reason'        => 'blocked_by_site',
				'expected_http_status'   => null,
				'expected_retry_after'   => null,
				'expected_reset_at'      => null,
				'expected_request_count' => 3,
			),
		);
	}

	#[DataProvider( 'missing_branch_probe_cases' )]
	public function test_missing_branch_probe_classifies_repository_outcomes(
		string $ref,
		?string $expected_branch,
		mixed $probe_response,
		int $expected_code,
		?string $expected_reason,
		?int $expected_http_status,
		?int $expected_retry_after,
		?int $expected_reset_at,
		int $expected_request_count
	): void {
		$responses = null === $expected_branch
			? array( $this->response( 404, $this->error_body() ), $this->response( 404, $this->error_body() ), $probe_response )
			: array( $this->response( 404, $this->error_body() ), $probe_response );
		$this->queue( $responses );

		try {
			$this->preparer()->prepare_archive( $this->request( $ref, false, null, 'acme/example', $expected_branch ) );
			self::fail( 'Expected missing branch probe to fail.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( $expected_code, $exception->getCode() );
			self::assertStringNotContainsString( 'tag', strtolower( $exception->getMessage() ) );
			$this->assert_safe_failure( $exception );

			if ( null !== $expected_reason ) {
				self::assertInstanceOf( ProviderRequestFailed::class, $exception );
				$carried = ProviderFailure::carried( $exception );
				self::assertNotNull( $carried );
				self::assertSame( $expected_reason, $carried->reason );
				self::assertSame( $expected_http_status, $carried->http_status );
				self::assertSame( $expected_retry_after, $carried->retry_after );
				self::assertSame( $expected_reset_at, $carried->reset_at );
			} else {
				self::assertNotInstanceOf( ProviderRequestFailed::class, $exception );
			}
		}

		$requests = $this->requests();
		self::assertCount( $expected_request_count, $requests );
		self::assertStringContainsString( '/refs/branches/', $requests[0]['url'] );
		if ( 3 === $expected_request_count ) {
			self::assertStringContainsString( '/refs/tags/', $requests[1]['url'] );
		}
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/example?fields=uuid%2Cfull_name',
			$requests[ $expected_request_count - 1 ]['url']
		);
		$this->assert_no_archive_hooks();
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

		$this->queue(
			array(
				$this->response(
					403,
					$this->error_body(),
					array( 'Retry-After' => '55' )
				),
			)
		);

		try {
			$this->preparer()->prepare_archive( $this->request( 'main', false ) );
			self::fail( 'Expected 403 secondary rate-limited branch resolution to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 403, $exception->getCode() );
			self::assertSame( 'rate_limited_secondary', $exception->failure->reason );
			self::assertSame( 55, $exception->failure->retry_after );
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

	/**
	 * Read the HTTP requests recorded so far; each prepare_archive() call can add more.
	 *
	 * @return list<array{url: string, arguments: array<string, mixed>}>
	 * @phpstan-impure
	 */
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

	public function test_selected_commit_and_operation_guard_support_archive_api_v2(): void {
		$this->queue(
			array(
				$this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
				$this->response( 200, $this->commit_body( self::COMMIT, 'acme/example', self::REPOSITORY_UUID ) ),
			)
		);
		$allowed  = true;
		$preparer = new BitbucketArchivePreparer(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $this->secrets() ) ),
			new BitbucketApiClient(
				static function () use ( &$allowed ): bool {
					return $allowed;
				}
			),
			static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);
		$archive  = $preparer->prepare_archive(
			new ArchiveRequest(
				new RepositoryReference( 'acme/example', self::REPOSITORY_UUID, false, null ),
				self::COMMIT,
				null,
				null,
				self::COMMIT
			)
		);

		self::assertSame( self::COMMIT, $archive->get_resolved_ref() );
		self::assertSame( 'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip', $archive->get_url() );
		$archive->verify_current_head();
		self::assertCount( 2, $this->requests() );
		$archive->cleanup();

		$allowed = false;
		$this->expectException( \RAN\RepositoryProvider\Support\OperationRefused::class );
		$preparer->prepare_archive(
			new ArchiveRequest(
				new RepositoryReference( 'acme/example', self::REPOSITORY_UUID, false, null ),
				self::COMMIT,
				null,
				null,
				self::COMMIT
			)
		);
	}

	public function test_selected_commit_requires_repository_uuid_and_probes_missing_commit(): void {
		$preparer = $this->preparer( $this->secrets() );

		$missing_uuid_rejected = false;
		try {
			$preparer->prepare_archive(
				new ArchiveRequest(
					new RepositoryReference( 'acme/example', null, false, null ),
					self::COMMIT,
					null,
					null,
					self::COMMIT
				)
			);
		} catch ( RuntimeException $exception ) {
			$missing_uuid_rejected = 400 === $exception->getCode();
		}
		self::assertTrue( $missing_uuid_rejected );
		self::assertSame( array(), $this->requests() );

		// 404 on selected commit probes repository identity and emits ref_not_found when repository exists.
		$this->queue(
			array(
				$this->response( 404, $this->error_body() ),
				$this->response(
					200,
					$this->json(
						array(
							'full_name' => 'acme/example',
							'uuid'      => self::REPOSITORY_UUID,
						)
					)
				),
			)
		);
		try {
			$preparer->prepare_archive(
				new ArchiveRequest(
					new RepositoryReference( 'acme/example', self::REPOSITORY_UUID, false, null ),
					self::COMMIT,
					null,
					null,
					self::COMMIT
				)
			);
			self::fail( 'Expected missing selected commit to fail with ref_not_found.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'ref_not_found', $exception->failure->reason );
			self::assertSame( 404, $exception->failure->http_status );
		}
	}

	/** @return iterable<string, array{string, ?string, ?string}> */
	public static function access_token_kinds(): iterable {
		yield 'workspace' => array( 'workspace-access-token', null, null );
		yield 'project' => array( 'project-access-token', 'project', 'PROJ' );
		yield 'repository' => array( 'repository-access-token', 'repository', 'example' );
	}

	#[DataProvider( 'access_token_kinds' )]
	public function test_private_branch_archive_with_access_token_fails_closed_before_http_with_guidance( string $kind, ?string $scope_key, ?string $scope_value ): void {
		$token   = 'ATCTT3' . str_repeat( '0a1b', 8 );
		$secrets = $this->secrets( array( 'at' => $this->access_token( $kind, $token, $scope_key, $scope_value ) ) );

		try {
			$this->preparer( $secrets )->prepare_archive( $this->request( 'main', true, 'at' ) );
			self::fail( 'Expected Option A fail-closed refusal for private branch archive with access token.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
			self::assertSame( 'bb_private_branch_archive_unsupported', $exception->failure->source_code );
			self::assertSame( 403, $exception->getCode() );
			$guidance = $exception->getPrevious()?->getMessage();
			self::assertIsString( $guidance );
			self::assertSame( $guidance, FailureText::display( $guidance, 255 ) );
			self::assertStringContainsString( 'Atlassian API token', $guidance );
			self::assertStringContainsString( 'Published Releases', $guidance );
			self::assertStringNotContainsString( $token, $guidance );
		}

		self::assertSame( array(), $this->requests() );
		$this->assert_no_archive_hooks();
	}

	public function test_public_archive_with_access_token_enforces_scope_and_blocks_private_visibility_flip(): void {
		$token   = 'ATCTT3' . str_repeat( '0a1b', 7 ) . '02';
		$secrets = $this->secrets(
			array(
				'repo'    => $this->access_token( 'repository-access-token', $token, 'repository', 'example' ),
				'project' => $this->access_token( 'project-access-token', $token, 'project', 'PROJ' ),
			)
		);

		try {
			$this->preparer( $secrets )->prepare_archive( $this->request( self::COMMIT, false, 'repo', 'acme/other' ) );
			self::fail( 'Expected repository-access-token scope mismatch.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			self::assertSame( array(), $this->requests() );
		}

		$public_commit = '{"hash":"' . self::COMMIT . '","repository":{"full_name":"acme/example","uuid":"' . self::REPOSITORY_UUID . '","is_private":false,"project":{"key":"PROJ"}}}';
		$flipped_priv  = '{"name":"main","target":{"hash":"' . self::COMMIT . '","repository":{"full_name":"acme/example","uuid":"' . self::REPOSITORY_UUID . '","is_private":true,"project":{"key":"PROJ"}}}}';
		$this->queue( array( $this->response( 200, $public_commit ) ) );
		$archive = $this->preparer( $secrets )->prepare_archive( $this->request( self::COMMIT, false, 'project' ) );
		self::assertSame( 'Bearer ' . $token, $this->requests()[0]['arguments']['headers']['Authorization'] );
		self::assertSame( 'https://bitbucket.org/acme/example/get/' . self::COMMIT . '.zip', $archive->get_url() );
		$this->assert_no_archive_hooks();
		$archive->cleanup();

		$this->queue( array( $this->response( 200, $flipped_priv ) ) );
		try {
			$this->preparer( $secrets )->prepare_archive( $this->request( 'main', false, 'project' ) );
			self::fail( 'Expected remotely private repo to fail closed with Option A reason.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
			self::assertSame( 'bb_private_branch_archive_unsupported', $exception->failure->source_code );
		}
		$this->assert_no_archive_hooks();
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

	private function reset_harness(): void {
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		$this->queue( array() );
	}
}
