<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

require_once __DIR__ . '/BitbucketCredentialValidatorWordPressFunctions.php';
require_once __DIR__ . '/BitbucketCredentialValidationSecretsStub.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialValidationTransportError;
use RAN\Booster\Bitbucket\BitbucketWebhookLifecycle;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\Support\OperationRefused;
use RuntimeException;

final class BitbucketWebhookLifecycleTest extends TestCase {

	private const WORKSPACE        = 'acme';
	private const REPO_SLUG        = 'my-plugin';
	private const REPOSITORY       = 'acme/my-plugin';
	private const REPO_UUID        = '{5a314489-3bbb-4914-9568-01ee989751e1}';
	private const HOOK_UUID_RAW    = '{A1B2C3D4-E5F6-4789-ABCD-EF0123456789}';
	private const HOOK_UUID_LOWER  = '{a1b2c3d4-e5f6-4789-abcd-ef0123456789}';
	private const HOOK_ID          = 'a1b2c3d4-e5f6-4789-abcd-ef0123456789';
	private const CALLBACK_URL     = 'https://site.example/wp-json/ran-booster/v1/webhooks/bb?rest_route=%2Fran-booster%2Fv1%2Fwebhooks%2Fbb';
	private const SIGNING_SECRET   = 'webhook-signing-secret-canary-0123456789';
	private const BASIC_EMAIL      = 'deploy@example.test';
	private const BASIC_TOKEN      = 'ATATT3bitbucket-basic-token-canary';
	private const BEARER_TOKEN     = 'ATCTT3bitbucket-bearer-token-canary';
	private const FIXED_OBSERVED   = '2026-12-30T08:00:00Z';
	private const HOOKS_URL        = 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin/hooks';
	private const ENCODED_HOOK_URL = 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin/hooks/%7Ba1b2c3d4-e5f6-4789-abcd-ef0123456789%7D';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Preserve the PHPUnit lifecycle override signature.
	protected function setUp(): void {
		parent::setUp();

		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array() );
	}

	public function test_upsert_creates_hook_normalizes_braced_uuid_and_verifies_readback(): void {
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array( $this->hook_payload( '{11111111-2222-4333-8444-555555555555}', 'https://other.example/hook' ) ) ),
				$this->json_response( 201, $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ) ),
				$this->json_response( 200, $this->hook_payload( self::HOOK_UUID_LOWER, self::CALLBACK_URL ) ),
			)
		);

		$result   = $this->lifecycle()->upsert( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api', self::SIGNING_SECRET );
		$payload  = $result->to_array();
		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();

		self::assertSame( 'succeeded', $payload['state'] );
		self::assertSame( 'configured_pending_delivery', $payload['code'] );
		self::assertSame( self::HOOK_ID, $payload['hook_id'] );
		self::assertSame( 'configured_pending_delivery', $payload['delivery'] );
		self::assertSame(
			array(
				'endpoint'     => 'matched',
				'events'       => 'matched',
				'content_type' => 'matched',
				'active'       => 'matched',
			),
			$payload['configuration']
		);
		self::assertCount( 4, $requests );
		self::assertSame( 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin?fields=uuid%2Cfull_name', $requests[0]['url'] );
		self::assertSame( self::HOOKS_URL . '?pagelen=100', $requests[1]['url'] );
		self::assertSame( 'POST', $requests[2]['arguments']['method'] );
		self::assertSame( self::HOOKS_URL, $requests[2]['url'] );
		self::assertSame(
			array(
				'description'            => 'RAN Booster',
				'url'                    => self::CALLBACK_URL,
				'active'                 => true,
				'events'                 => array( 'repo:push' ),
				'secret'                 => self::SIGNING_SECRET,
				'skip_cert_verification' => false,
			),
			json_decode( (string) $requests[2]['arguments']['body'], true, 32, JSON_THROW_ON_ERROR )
		);
		self::assertSame( self::ENCODED_HOOK_URL, $requests[3]['url'] );
		self::assertStringStartsWith( 'Basic ', (string) $requests[2]['arguments']['headers']['Authorization'] );
	}

	public function test_upsert_repairs_exact_verbatim_match_with_put_and_ignores_similar_foreign_hooks(): void {
		$foreign_variants = array(
			$this->hook_payload( '{11111111-1111-4111-8111-111111111111}', self::CALLBACK_URL . '/' ),
			$this->hook_payload( '{22222222-2222-4222-8222-222222222222}', strtoupper( self::CALLBACK_URL ) ),
			$this->hook_payload( '{33333333-3333-4333-8333-333333333333}', 'https://site.example:443/wp-json/ran-booster/v1/webhooks/bb?rest_route=%2Fran-booster%2Fv1%2Fwebhooks%2Fbb' ),
		);
		$matching_drifted = $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL, active: false, secret_set: false, skip_cert_verification: true );

		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array_merge( $foreign_variants, array( $matching_drifted ) ) ),
				$this->json_response( 200, $this->hook_payload( self::HOOK_UUID_LOWER, self::CALLBACK_URL ) ),
				$this->json_response( 200, $this->hook_payload( self::HOOK_UUID_LOWER, self::CALLBACK_URL ) ),
			)
		);

		$result   = $this->lifecycle()->upsert( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'repo-bearer', self::SIGNING_SECRET );
		$payload  = $result->to_array();
		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();

		self::assertSame( 'succeeded', $payload['state'] );
		self::assertSame( 'repaired_pending_delivery', $payload['code'] );
		self::assertSame( self::HOOK_ID, $payload['hook_id'] );
		self::assertSame( 'configured_pending_delivery', $payload['delivery'] );
		self::assertCount( 4, $requests );
		self::assertSame( 'PUT', $requests[2]['arguments']['method'] );
		self::assertSame( self::ENCODED_HOOK_URL, $requests[2]['url'] );
		self::assertSame( 'Bearer ' . self::BEARER_TOKEN, $requests[2]['arguments']['headers']['Authorization'] );
		self::assertSame( self::ENCODED_HOOK_URL, $requests[3]['url'] );
	}

	/** @return array<string, array{0: array<string, mixed>, 1: string, 2: string, 3: array<string, string>}> */
	public static function check_configuration_cases(): array {
		$matched = array(
			'endpoint'     => 'matched',
			'events'       => 'matched',
			'content_type' => 'matched',
			'active'       => 'matched',
		);

		return array(
			'confirmed'                     => array(
				array(),
				'succeeded',
				'configuration_confirmed',
				$matched,
			),
			'drift extra events'            => array(
				array( 'events' => array( 'repo:push', 'pullrequest:created' ) ),
				'succeeded',
				'configuration_drift',
				array_merge( $matched, array( 'events' => 'mismatched' ) ),
			),
			'drift inactive'                => array(
				array( 'active' => false ),
				'succeeded',
				'configuration_drift',
				array_merge( $matched, array( 'active' => 'mismatched' ) ),
			),
			'drift missing secret_set'      => array(
				array( 'secret_set' => false ),
				'succeeded',
				'configuration_drift',
				$matched,
			),
			'drift skip_cert_verification'  => array(
				array( 'skip_cert_verification' => true ),
				'succeeded',
				'configuration_drift',
				$matched,
			),
			'unknown secret_set omitted'    => array(
				array( 'secret_set' => null ),
				'failed',
				'hook_readback_invalid',
				$matched,
			),
			'unknown skip_cert omitted'     => array(
				array( 'skip_cert_verification' => null ),
				'failed',
				'hook_readback_invalid',
				$matched,
			),
			'unknown subject uuid mismatch' => array(
				array( 'subject' => array( 'uuid' => '{99999999-9999-4999-8999-999999999999}' ) ),
				'failed',
				'hook_readback_invalid',
				array(
					'endpoint'     => 'matched',
					'events'       => 'unknown',
					'content_type' => 'unknown',
					'active'       => 'unknown',
				),
			),
		);
	}

	/**
	 * @param array<string, mixed>  $overrides
	 * @param array<string, string> $expected_configuration
	 */
	#[DataProvider( 'check_configuration_cases' )]
	public function test_check_classifies_confirmed_drift_and_unknown_readback(
		array $overrides,
		string $expected_state,
		string $expected_code,
		array $expected_configuration
	): void {
		$hook = array_merge( $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ), $overrides );
		foreach ( array( 'secret_set', 'skip_cert_verification' ) as $nullable ) {
			if ( array_key_exists( $nullable, $overrides ) && null === $overrides[ $nullable ] ) {
				unset( $hook[ $nullable ] );
			}
		}

		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array( $hook ) ),
			)
		);

		$result  = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		$payload = $result->to_array();

		self::assertSame( $expected_state, $payload['state'] );
		self::assertSame( $expected_code, $payload['code'] );
		self::assertSame( 'unknown', $payload['delivery'] );
		self::assertSame( $expected_configuration, $payload['configuration'] );
	}

	public function test_check_handles_absence_duplicate_ambiguity_and_multi_page_pagination(): void {
		// Absent (with foreign hook only).
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array( $this->hook_payload( self::HOOK_UUID_LOWER, 'https://other.example/hook' ) ) ),
			)
		);
		$absent = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertTrue( $absent->confirms_absence() );
		self::assertSame( 'hook_absent', $absent->code() );

		// Found on page 2 via validated next cursor.
		$page2_url = self::HOOKS_URL . '?pagelen=100&page=2';
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array( $this->hook_payload( '{11111111-1111-4111-8111-111111111111}', 'https://other.example/hook' ) ), $page2_url ),
				$this->hooks_page_response( array( $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ) ) ),
			)
		);
		$paged = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertSame( 'configuration_confirmed', $paged->code() );
		self::assertSame( self::HOOK_ID, $paged->hook_id() );

		// Duplicate matching hooks fail closed with matching_hooks_ambiguous.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response(
					array(
						$this->hook_payload( '{11111111-1111-4111-8111-111111111111}', self::CALLBACK_URL ),
						$this->hook_payload( '{22222222-2222-4222-8222-222222222222}', self::CALLBACK_URL ),
					)
				),
			)
		);
		$duplicate = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertSame( 'failed', $duplicate->state() );
		self::assertSame( 'matching_hooks_ambiguous', $duplicate->code() );
	}

	public function test_pagination_rejects_incomplete_cycles_and_hostile_next_links(): void {
		$page2 = self::HOOKS_URL . '?pagelen=100&page=2';
		$page3 = self::HOOKS_URL . '?pagelen=100&page=3';
		$page4 = self::HOOKS_URL . '?pagelen=100&page=4';

		// >3 pages -> hook_inventory_incomplete.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array(), $page2 ),
				$this->hooks_page_response( array(), $page3 ),
				$this->hooks_page_response( array(), $page4 ),
			)
		);
		$incomplete = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertSame( 'failed', $incomplete->state() );
		self::assertSame( 'hook_inventory_incomplete', $incomplete->code() );
		self::assertCount( 4, \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );

		// Cycle, off-origin, off-repo, and credential-query next URLs fail closed before calling them.
		foreach ( array(
			self::HOOKS_URL . '?pagelen=100'         => 'hook_inventory_invalid',
			'https://evil.example/2.0/repositories/acme/my-plugin/hooks?page=2' => 'hook_inventory_invalid',
			'https://api.bitbucket.org/2.0/repositories/other/repo/hooks?page=2' => 'hook_inventory_invalid',
			self::HOOKS_URL . '?page=2&token=leaked' => 'response_invalid',
		) as $bad_next => $expected_code ) {
			\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
				array(
					$this->repo_response(),
					$this->hooks_page_response( array(), $bad_next ),
				)
			);
			$result = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
			self::assertSame( 'failed', $result->state(), $bad_next );
			self::assertSame( $expected_code, $result->code(), $bad_next );
			self::assertCount( 2, \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests(), $bad_next );
		}
	}

	public function test_ping_returns_ping_unsupported_with_zero_http_and_zero_credential_reads(): void {
		$reads     = 0;
		$lifecycle = $this->lifecycle(
			credential_read_counter: $reads
		);

		$result = $lifecycle->ping( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );

		self::assertSame( 'failed', $result->state() );
		self::assertSame( 'ping_unsupported', $result->code() );
		self::assertStringContainsString( 'Bitbucket Cloud does not support remote webhook pings', $result->to_array()['remediation'] );
		self::assertSame( 0, $reads );
		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );

		// Operation guard still refuses ping() before returning a result.
		$refused = $this->lifecycle( operation_allowed: static fn (): bool => false );
		$this->expectException( OperationRefused::class );
		$refused->ping( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
	}

	public function test_delete_proves_absence_handles_already_absent_and_flags_partial_or_ambiguous_readback(): void {
		// Standard delete: preflight -> list -> DELETE 204 -> post-delete list without match.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array( $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ) ) ),
				$this->json_response( 204, array() ),
				$this->hooks_page_response( array() ),
			)
		);
		$deleted  = $this->lifecycle()->delete( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();
		self::assertTrue( $deleted->confirms_absence() );
		self::assertSame( 'absence_confirmed', $deleted->code() );
		self::assertSame( self::HOOK_ID, $deleted->hook_id() );
		self::assertSame( 'DELETE', $requests[2]['arguments']['method'] );
		self::assertSame( self::ENCODED_HOOK_URL, $requests[2]['url'] );

		// Already absent -> succeeds without issuing DELETE.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array() ),
			)
		);
		$already_absent = $this->lifecycle()->delete( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertTrue( $already_absent->confirms_absence() );
		self::assertSame( 'absence_confirmed', $already_absent->code() );
		self::assertCount( 2, \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );

		// Hook still present after DELETE -> partial.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array( $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ) ) ),
				$this->json_response( 204, array() ),
				$this->hooks_page_response( array( $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ) ) ),
			)
		);
		$still_present = $this->lifecycle()->delete( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertSame( 'partial', $still_present->state() );
		self::assertSame( 'hook_still_present', $still_present->code() );

		// Post-delete list fails -> ambiguous remove_readback_unavailable.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array( $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ) ) ),
				$this->json_response( 204, array() ),
				$this->raw_response( 503, '{}' ),
			)
		);
		$unconfirmed = $this->lifecycle()->delete( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertSame( 'ambiguous', $unconfirmed->state() );
		self::assertSame( 'remove_readback_unavailable', $unconfirmed->code() );
	}

	public function test_create_readback_failure_triggers_compensating_delete(): void {
		// Readback 500 -> compensating DELETE 204 -> post-delete readback 404 => setup_compensated.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array() ),
				$this->json_response( 201, $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ) ),
				$this->raw_response( 500, '{}' ),
				$this->json_response( 204, array() ),
				$this->raw_response( 404, '{}' ),
			)
		);
		$compensated = $this->lifecycle()->upsert( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api', self::SIGNING_SECRET );
		self::assertSame( 'failed', $compensated->state() );
		self::assertSame( 'setup_compensated', $compensated->code() );
		self::assertSame( 'absent', $compensated->to_array()['delivery'] );

		// Compensating DELETE fails (500) => partial setup_compensation_incomplete.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array() ),
				$this->json_response( 201, $this->hook_payload( self::HOOK_UUID_RAW, self::CALLBACK_URL ) ),
				$this->raw_response( 500, '{}' ),
				$this->raw_response( 500, '{}' ),
			)
		);
		$incomplete = $this->lifecycle()->upsert( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api', self::SIGNING_SECRET );
		self::assertSame( 'partial', $incomplete->state() );
		self::assertSame( 'setup_compensation_incomplete', $incomplete->code() );
		self::assertSame( self::HOOK_ID, $incomplete->hook_id() );
	}

	public function test_resource_scoped_access_token_scopes_and_repository_identity_preflight(): void {
		// Project access token enforces project.key on preflight repository lookup.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response( project_key: 'OTHER' ),
			)
		);
		$wrong_project = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'project-bearer' );
		self::assertSame( 'failed', $wrong_project->state() );
		self::assertSame( 'permission_denied', $wrong_project->code() );
		self::assertCount( 1, \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );

		// Matching project access token proceeds with Bearer auth.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response( project_key: 'PROJ' ),
				$this->hooks_page_response( array( $this->hook_payload( self::HOOK_UUID_LOWER, self::CALLBACK_URL ) ) ),
			)
		);
		$matching_project = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'project-bearer' );
		self::assertSame( 'configuration_confirmed', $matching_project->code() );
		$requests = \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();
		self::assertCount( 2, $requests );
		self::assertSame( 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin?fields=uuid%2Cfull_name%2Cproject.key', $requests[0]['url'] );
		self::assertSame( 'Bearer ' . self::BEARER_TOKEN, $requests[0]['arguments']['headers']['Authorization'] );

		// Mismatched repository UUID or full_name fails BEFORE listing or mutating hooks (no secret sent).
		foreach ( array(
			$this->repo_response( uuid: '{00000000-0000-4000-8000-000000000000}' ),
			$this->repo_response( full_name: 'acme/renamed-repo' ),
		) as $mismatch_response ) {
			\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array( $mismatch_response ) );
			$mismatch = $this->lifecycle()->upsert( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api', self::SIGNING_SECRET );
			self::assertSame( 'failed', $mismatch->state() );
			self::assertSame( 'repository_identity_mismatch', $mismatch->code() );
			self::assertCount( 1, \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
		}

		// Workspace & repository scope mismatches fail closed with 0 HTTP calls.
		foreach ( array( 'wrong-workspace-bearer', 'wrong-repo-bearer' ) as $profile ) {
			\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array() );
			$result = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, $profile );
			self::assertSame( 'failed', $result->state(), $profile );
			self::assertSame( 'permission_denied', $result->code(), $profile );
			self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests(), $profile );
		}
	}

	/** @return array<string, array{0: mixed, 1: string, 2: string, 3: string}> */
	public static function http_and_transport_error_cases(): array {
		return array(
			'401 rejected'       => array(
				array(
					'response' => array( 'code' => 401 ),
					'body'     => '{"error":"' . self::BASIC_TOKEN . '"}',
					'headers'  => array(),
				),
				'failed',
				'failed',
				'credential_rejected',
			),
			'401 expired bearer' => array(
				array(
					'response' => array( 'code' => 401 ),
					'body'     => '{}',
					'headers'  => array( 'WWW-Authenticate' => 'Bearer error="expired_token", error_description="' . self::BEARER_TOKEN . '"' ),
				),
				'failed',
				'failed',
				'credential_expired',
			),
			'403 permission'     => array(
				array(
					'response' => array( 'code' => 403 ),
					'body'     => '{}',
					'headers'  => array(),
				),
				'failed',
				'failed',
				'permission_denied',
			),
			'404 not found'      => array(
				array(
					'response' => array( 'code' => 404 ),
					'body'     => '{}',
					'headers'  => array(),
				),
				'failed',
				'failed',
				'repository_not_found_or_no_access',
			),
			'429 rate limited'   => array(
				array(
					'response' => array( 'code' => 429 ),
					'body'     => '{}',
					'headers'  => array( 'Retry-After' => '60' ),
				),
				'failed',
				'ambiguous',
				'rate_limited',
			),
			'302 redirect'       => array(
				array(
					'response' => array( 'code' => 302 ),
					'body'     => '',
					'headers'  => array( 'Location' => 'https://evil.example/steal' ),
				),
				'failed',
				'ambiguous',
				'redirect_blocked',
			),
			'502 server error'   => array(
				array(
					'response' => array( 'code' => 502 ),
					'body'     => self::SIGNING_SECRET,
					'headers'  => array(),
				),
				'failed',
				'ambiguous',
				'http_5xx',
			),
			'site blocked'       => array(
				new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ),
				'failed',
				'failed',
				'blocked_by_site',
			),
			'transport failure'  => array(
				new BitbucketCredentialValidationTransportError( 'http_request_failed' ),
				'failed',
				'ambiguous',
				'transport_other',
			),
		);
	}

	#[DataProvider( 'http_and_transport_error_cases' )]
	public function test_http_and_transport_failures_map_honestly_and_never_leak_secrets(
		mixed $error_response,
		string $pre_mutation_state,
		string $post_mutation_state,
		string $expected_code
	): void {
		$canaries = array( self::BASIC_EMAIL, self::BASIC_TOKEN, self::BEARER_TOKEN, self::SIGNING_SECRET );

		// Pre-mutation failure during check() always has state 'failed'.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array( $error_response ) );
		$pre = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertSame( $pre_mutation_state, $pre->state() );
		self::assertSame( $expected_code, $pre->code() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone unit test fixture without WordPress.
		$pre_serialized = json_encode( $pre->to_array(), JSON_THROW_ON_ERROR );
		foreach ( $canaries as $canary ) {
			self::assertStringNotContainsString( $canary, $pre_serialized );
		}

		// Post-mutation failure during POST /hooks maps definite 4xx/blocked to failed and uncertain 5xx/429/302/transport to ambiguous.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array() ),
				$error_response,
			)
		);
		$post = $this->lifecycle()->upsert( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api', self::SIGNING_SECRET );
		self::assertSame( $post_mutation_state, $post->state() );
		self::assertSame( $expected_code, $post->code() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone unit test fixture without WordPress.
		$post_serialized = json_encode( $post->to_array(), JSON_THROW_ON_ERROR );
		foreach ( $canaries as $canary ) {
			self::assertStringNotContainsString( $canary, $post_serialized );
		}
	}

	public function test_input_credential_store_and_operation_guard_refusals(): void {
		// Empty or control-char signing secret fails before HTTP.
		$bad_secret = $this->lifecycle()->upsert( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api', "bad\nsecret" );
		self::assertSame( 'failed', $bad_secret->state() );
		self::assertSame( 'missing_webhook_secret', $bad_secret->code() );
		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );

		// Malformed UTF-8 in signing secret fails closed with request_encoding_failed without sending a mutated secret.
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue(
			array(
				$this->repo_response(),
				$this->hooks_page_response( array() ),
			)
		);
		$bad_utf8 = $this->lifecycle()->upsert( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api', "secret-\xC3\x28-canary" );
		self::assertSame( 'failed', $bad_utf8->state() );
		self::assertSame( 'request_encoding_failed', $bad_utf8->code() );
		self::assertCount( 2, \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( array() );

		// Null/empty credential ID fails with invalid_token before HTTP.
		$no_cred = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, null );
		self::assertSame( 'failed', $no_cred->state() );
		self::assertSame( 'invalid_token', $no_cred->code() );

		// Missing profile fails with credential_missing before HTTP.
		$missing = $this->lifecycle()->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'unknown-profile' );
		self::assertSame( 'failed', $missing->state() );
		self::assertSame( 'credential_missing', $missing->code() );

		// Unavailable credential store fails with credential_store_unavailable before HTTP.
		$failing_store = new class() implements ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}

			public function credential_material( ?string $id = null ): ?array {
				unset( $id );
				throw new RuntimeException( 'Sidecar unreadable.' );
			}
		};
		$store_down    = $this->lifecycle( store: $failing_store )->check( self::REPO_UUID, self::REPOSITORY, self::CALLBACK_URL, 'api' );
		self::assertSame( 'failed', $store_down->state() );
		self::assertSame( 'credential_store_unavailable', $store_down->code() );

		// Invalid repository coordinates throw RuntimeException(400) before HTTP.
		try {
			$this->lifecycle()->check( self::REPO_UUID, 'invalid-locator', self::CALLBACK_URL, 'api' );
			self::fail( 'Expected invalid repository locator exception.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
		}
		self::assertSame( array(), \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests() );
	}

	private function lifecycle(
		?ProviderCredentialStore $store = null,
		?callable $operation_allowed = null,
		?int &$credential_read_counter = null
	): BitbucketWebhookLifecycle {
		if ( null === $store ) {
			$delegate = new BitbucketProviderCredentialStore(
				new BitbucketCredentialValidationSecretsStub(
					array(
						'api'                    => array(
							'provider'      => 'bb',
							'kind'          => 'api-token',
							'configuration' => array(
								'workspace' => self::WORKSPACE,
								'email'     => self::BASIC_EMAIL,
							),
							'secret'        => self::BASIC_TOKEN,
						),
						'workspace-bearer'       => array(
							'provider'      => 'bb',
							'kind'          => 'workspace-access-token',
							'configuration' => array( 'workspace' => self::WORKSPACE ),
							'secret'        => self::BEARER_TOKEN,
						),
						'project-bearer'         => array(
							'provider'      => 'bb',
							'kind'          => 'project-access-token',
							'configuration' => array(
								'workspace' => self::WORKSPACE,
								'project'   => 'PROJ',
							),
							'secret'        => self::BEARER_TOKEN,
						),
						'repo-bearer'            => array(
							'provider'      => 'bb',
							'kind'          => 'repository-access-token',
							'configuration' => array(
								'workspace'  => self::WORKSPACE,
								'repository' => self::REPO_SLUG,
							),
							'secret'        => self::BEARER_TOKEN,
						),
						'wrong-workspace-bearer' => array(
							'provider'      => 'bb',
							'kind'          => 'workspace-access-token',
							'configuration' => array( 'workspace' => 'other-ws' ),
							'secret'        => self::BEARER_TOKEN,
						),
						'wrong-repo-bearer'      => array(
							'provider'      => 'bb',
							'kind'          => 'repository-access-token',
							'configuration' => array(
								'workspace'  => self::WORKSPACE,
								'repository' => 'other-repo',
							),
							'secret'        => self::BEARER_TOKEN,
						),
					)
				)
			);

			$store = new class( $delegate, $credential_read_counter ) implements ProviderCredentialStore {
				/** @var int|null */
				private mixed $counter;

				public function __construct( private BitbucketProviderCredentialStore $delegate, ?int &$counter ) {
					$this->counter = &$counter;
				}

				public function credential_profiles(): array {
					return $this->delegate->credential_profiles();
				}

				public function credential_material( ?string $id = null ): ?array {
					if ( is_int( $this->counter ) ) {
						++$this->counter;
					}

					return $this->delegate->credential_material( $id );
				}
			};
		}

		return new BitbucketWebhookLifecycle(
			new BitbucketCredentialLoader( $store ),
			new BitbucketApiClient( $operation_allowed ),
			$operation_allowed,
			static fn (): string => self::FIXED_OBSERVED
		);
	}

	/** @return array<string, mixed> */
	private function repo_response(
		string $uuid = self::REPO_UUID,
		string $full_name = self::REPOSITORY,
		?string $project_key = null
	): array {
		$body = array(
			'uuid'      => $uuid,
			'full_name' => $full_name,
		);
		if ( null !== $project_key ) {
			$body['project'] = array( 'key' => $project_key );
		}

		return $this->json_response( 200, $body );
	}

	/**
	 * @param list<array<string, mixed>> $hooks
	 * @return array<string, mixed>
	 */
	private function hooks_page_response( array $hooks, ?string $next = null ): array {
		$body = array( 'values' => $hooks );
		if ( null !== $next ) {
			$body['next'] = $next;
		}

		return $this->json_response( 200, $body );
	}

	/** @return array<string, mixed> */
	private function hook_payload(
		string $uuid,
		string $url,
		bool $active = true,
		bool $secret_set = true,
		bool $skip_cert_verification = false
	): array {
		return array(
			'type'                   => 'webhook_subscription',
			'uuid'                   => $uuid,
			'url'                    => $url,
			'description'            => 'RAN Booster',
			'active'                 => $active,
			'events'                 => array( 'repo:push' ),
			'secret_set'             => $secret_set,
			'skip_cert_verification' => $skip_cert_verification,
			'subject'                => array(
				'type' => 'repository',
				'uuid' => self::REPO_UUID,
			),
		);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 */
	private function json_response( int $status, array $body ): array {
		return $this->raw_response(
			$status,
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone unit test fixture without WordPress.
			204 === $status ? '' : json_encode( $body, JSON_THROW_ON_ERROR )
		);
	}

	/** @return array<string, mixed> */
	private function raw_response( int $status, string $body ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => $body,
			'headers'  => array(),
		);
	}
}
