<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

require_once __DIR__ . '/BitbucketCredentialValidatorWordPressFunctions.php';
require_once __DIR__ . '/BitbucketRepositoryBrowserSecretsStub.php';

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialValidationTransportError;
use RAN\Booster\Bitbucket\BitbucketReleases;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\Support\OperationRefused;

final class BitbucketReleasesTest extends TestCase {

	private const EMAIL           = 'deploy@example.test';
	private const TOKEN           = 'bitbucket-releases-token-canary';
	private const REPOSITORY_UUID = '{bb-repo-uuid-0001}';
	private const COMMIT          = '0123456789abcdef0123456789abcdef01234567';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Preserve the PHPUnit lifecycle override signature.
	protected function setUp(): void {
		parent::setUp();
		$this->queue( array() );
	}

	public function test_expected_update_uri_and_query_free_release_details_url(): void {
		$releases   = $this->releases();
		$repository = new RepositoryReference( 'acme-team/my.plugin', self::REPOSITORY_UUID, false, null );

		self::assertSame(
			'https://bitbucket.org/acme-team/my.plugin',
			$releases->expected_update_uri( $repository )
		);
		self::assertSame(
			'https://bitbucket.org/acme-team/my.plugin/src/v1.2.3-beta.1',
			$releases->release_details_url( $repository, 'v1.2.3-beta.1' )
		);
		self::assertStringNotContainsString( '?', $releases->release_details_url( $repository, 'v1.2.3' ) );
		self::assertSame( '', $releases->expected_update_uri( new RepositoryReference( 'invalid', null, false, null ) ) );
		self::assertSame( '', $releases->release_details_url( $repository, "v1.0.0\n" ) );
		self::assertSame( '', $releases->release_details_url( $repository, '../../other-workspace/repo' ) );
		self::assertSame( '', $releases->release_details_url( $repository, 'v1.0.0/' ) );
	}

	public function test_list_releases_matches_versioned_slug_downloads_normalizes_timestamps_and_emits_asset_binding(): void {
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'name'       => 'my-plugin-1.2.0.zip',
									'size'       => 54321,
									'created_on' => '2026-06-18T17:58:37.550+02:00',
								),
								array(
									'name'       => 'my-plugin-v1.3.0-beta.1.zip',
									'size'       => 65432,
									'created_on' => '2026-07-01T10:00:00+00:00',
								),
								array(
									'name'       => 'my-plugin.zip',
									'size'       => 11111,
									'created_on' => '2026-07-02T10:00:00+00:00',
								),
								array(
									'name'       => 'other-plugin-1.2.0.zip',
									'size'       => 22222,
									'created_on' => '2026-07-02T10:00:00+00:00',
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
									'name'   => 'v1.3.0-beta.1',
									'target' => array(
										'hash' => self::COMMIT,
										'date' => '2026-07-01T09:55:00+00:00',
									),
								),
								array(
									'name'   => 'v1.2.0',
									'target' => array(
										'hash' => self::COMMIT,
										'date' => '2026-06-18T15:50:00+00:00',
									),
								),
								array(
									'name'   => 'v1.1.0',
									'target' => array(
										'hash' => self::COMMIT,
										'date' => '2026-05-01T00:00:00+00:00',
									),
								),
								array(
									'name'   => 'not-semver',
									'target' => array(
										'hash' => self::COMMIT,
										'date' => '2026-05-01T00:00:00+00:00',
									),
								),
							),
						)
					)
				),
			)
		);

		$result = $this->releases()->list_releases(
			new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null ),
			array(),
			true
		);

		self::assertFalse( $result['not_modified'] ?? null );
		self::assertFalse( $result['search_exhausted'] ?? null );
		self::assertCount( 2, $result['candidates'] );

		self::assertSame( 'v1.3.0-beta.1', $result['candidates'][0]['release_identity'] );
		self::assertTrue( $result['candidates'][0]['prerelease'] );
		self::assertFalse( $result['candidates'][0]['publication_immutable'] );
		self::assertSame( '2026-07-01T10:00:00Z', $result['candidates'][0]['published_at'] );
		self::assertSame( 'my-plugin-v1.3.0-beta.1.zip@65432:2026-07-01T10:00:00Z', $result['candidates'][0]['artifact_identity'] ?? null );
		self::assertArrayHasKey( 'artifact_sha256', $result['candidates'][0] );
		self::assertNull( $result['candidates'][0]['artifact_sha256'] ?? null );

		self::assertSame( 'v1.2.0', $result['candidates'][1]['release_identity'] );
		self::assertFalse( $result['candidates'][1]['prerelease'] );
		self::assertFalse( $result['candidates'][1]['publication_immutable'] );
		self::assertSame( '2026-06-18T15:58:37Z', $result['candidates'][1]['published_at'] );
		self::assertSame( 'https://bitbucket.org/acme/my-plugin/src/v1.2.0', $result['candidates'][1]['details_url'] );
		self::assertSame( array( 'my-plugin-1.2.0.zip' ), $result['candidates'][1]['expected_asset_names'] ?? null );
		self::assertSame( 'my-plugin-1.2.0.zip@54321:2026-06-18T15:58:37.55Z', $result['candidates'][1]['artifact_identity'] ?? null );
		self::assertArrayHasKey( 'artifact_sha256', $result['candidates'][1] );
		self::assertNull( $result['candidates'][1]['artifact_sha256'] ?? null );
	}

	public function test_http_402_html_on_downloads_maps_to_plan_feature_unavailable_without_json_decoding(): void {
		$this->queue(
			array(
				$this->response( 402, '<html><body><h1>Payment Required</h1><p>Downloads require a Standard or Premium plan.</p></body></html>' ),
			)
		);

		try {
			$this->releases()->list_releases(
				new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null )
			);
			self::fail( 'Expected HTTP 402 on /downloads to throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'plan_feature_unavailable', $exception->failure->reason );
			self::assertSame( 402, $exception->failure->http_status );
		}

		// Only 1 request (/downloads) was made; /refs/tags was skipped.
		self::assertCount( 1, $this->requests() );
	}

	public function test_resolve_release_verifies_uuid_emits_honest_assurance_and_hop1_basic_authorizer(): void {
		$this->queue(
			array(
				$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'name'       => 'my-plugin-2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00.123456+00:00',
								),
							),
						)
					)
				),
			)
		);

		$repository = new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, true, 'profile' );
		$resolved   = $this->releases( $this->secrets() )->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );

		self::assertSame( self::REPOSITORY_UUID, $resolved['repository_identity'] );
		self::assertSame( 'v2.0.0', $resolved['release_identity'] );
		self::assertSame( 'v2.0.0', $resolved['tag'] );
		self::assertFalse( $resolved['draft'] ?? null );
		self::assertFalse( $resolved['prerelease'] );
		self::assertSame( 'https://bitbucket.org/acme/my-plugin/src/v2.0.0', $resolved['details_url'] );
		self::assertSame( self::COMMIT, $resolved['commit_identity'] );
		self::assertSame( 'my-plugin-2.0.0.zip', $resolved['artifact_filename'] );
		self::assertSame( 'my-plugin-2.0.0.zip@102400:2026-08-10T12:30:00.123456Z', $resolved['artifact_identity'] );
		self::assertSame( 102400, $resolved['artifact_size'] );
		self::assertNull( $resolved['artifact_sha256'] );
		self::assertSame(
			array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => false,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => false,
				'publication_immutable'         => false,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => false,
			),
			$resolved['assurance_facts']
		);
		self::assertSame(
			'https://api.bitbucket.org/2.0/repositories/acme/my-plugin/downloads/my-plugin-2.0.0.zip',
			$resolved['download']['url']
		);
		/** @var array<string, mixed> $download */
		$download = $resolved['download'];
		self::assertSame( array( 'https://api.bitbucket.org' ), $download['allowed_origins'] ?? null );
		self::assertSame(
			array( 'https://api.bitbucket.org', 'https://bbuseruploads.s3.amazonaws.com' ),
			$download['redirect_origins'] ?? null
		);
		self::assertSame( 1, $download['max_redirects'] ?? null );
		self::assertIsCallable( $download['authorize'] ?? null );

		$auth_headers = ( $download['authorize'] )( (string) ( $download['url'] ?? '' ) );
		self::assertSame(
			array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Assert the HTTP Basic wire value required by Bitbucket.
				'Authorization' => 'Basic ' . base64_encode( self::EMAIL . ':' . self::TOKEN ),
			),
			$auth_headers
		);

		$policy_path = \ran_booster_bitbucket_certified_core_root() . '/vendor/rocketsarenostalgic/wp-release-updater/src/Provider/HttpTransferPolicy.php';
		self::assertFileIsReadable( $policy_path );
		require_once $policy_path;
		$resolve_redirect = array( 'RAN\\WPReleaseUpdater\\V1\\Provider\\HttpTransferPolicy', 'resolve_redirect' );
		self::assertTrue( is_callable( $resolve_redirect ) );

		$s3_target   = 'https://bbuseruploads.s3.amazonaws.com/workspace-uuid/downloads/asset-uuid/my-plugin-2.0.0.zip?Signature=test&Expires=' . ( time() + 3600 );
		$s3_redirect = $resolve_redirect(
			$download['url'],
			$s3_target,
			$download['redirect_origins'],
			$download['allowed_origins']
		);
		self::assertIsArray( $s3_redirect );
		self::assertSame( $s3_target, $s3_redirect['url'] ?? null );
		self::assertSame( 'https://bbuseruploads.s3.amazonaws.com', $s3_redirect['origin'] ?? null );
		self::assertTrue( $s3_redirect['strip_auth'] ?? null );

		self::assertNull(
			$resolve_redirect(
				$download['url'],
				'https://evil.test/my-plugin-2.0.0.zip',
				$download['redirect_origins'],
				$download['allowed_origins']
			)
		);
	}

	public function test_in_place_download_overwrite_changes_artifact_identity(): void {
		$repository = new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null );

		$this->queue(
			array(
				$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'name'       => 'my-plugin-2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00.123456+00:00',
								),
							),
						)
					)
				),
				$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'name'       => 'my-plugin-2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00.987654+00:00',
								),
							),
						)
					)
				),
			)
		);

		$releases = $this->releases();
		$first    = $releases->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );
		$second   = $releases->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );

		self::assertSame( 'my-plugin-2.0.0.zip@102400:2026-08-10T12:30:00.123456Z', $first['artifact_identity'] );
		self::assertSame( 'my-plugin-2.0.0.zip@102400:2026-08-10T12:30:00.987654Z', $second['artifact_identity'] );
		self::assertNotSame( $first['artifact_identity'], $second['artifact_identity'] );

		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'name'       => 'my-plugin-2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00.123456+00:00',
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
									'name' => 'v2.0.0',
								),
							),
						)
					)
				),
			)
		);
		$listed = $releases->list_releases( $repository, array(), true );
		self::assertSame( '2026-08-10T12:30:00Z', $listed['candidates'][0]['published_at'] ?? null );
		self::assertSame( 'my-plugin-2.0.0.zip@102400:2026-08-10T12:30:00.123456Z', $listed['candidates'][0]['artifact_identity'] ?? null );
	}

	public function test_resolve_release_rejects_unversioned_slug_zip_and_ambiguous_duplicates(): void {
		$repository = new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null );

		$this->queue(
			array(
				$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'name'       => 'my-plugin.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00+00:00',
								),
							),
						)
					)
				),
			)
		);

		try {
			$this->releases()->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected unversioned slug ZIP to be rejected as ambiguous.' );
		} catch ( RepositoryReleaseRejected $exception ) {
			self::assertSame( 'package_asset_ambiguous', $exception->primary_reason() );
		}

		$this->queue(
			array(
				$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'name'       => 'my-plugin-2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00+00:00',
								),
								array(
									'name'       => 'my-plugin-v2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00+00:00',
								),
							),
						)
					)
				),
			)
		);

		try {
			$this->releases()->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected duplicate matching ZIPs to be rejected as ambiguous.' );
		} catch ( RepositoryReleaseRejected $exception ) {
			self::assertSame( 'package_asset_ambiguous', $exception->primary_reason() );
		}

		$this->queue(
			array(
				$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
				$this->response( 200, $this->json( array( 'values' => array() ) ) ),
			)
		);

		try {
			$this->releases()->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected missing ZIP to be rejected as package_asset_missing.' );
		} catch ( RepositoryReleaseRejected $exception ) {
			self::assertSame( 'package_asset_missing', $exception->primary_reason() );
		}
	}

	public function test_resolve_release_detects_uuid_change_missing_tag_and_operation_guard(): void {
		$repository = new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null );

		// UUID mismatch.
		$this->queue(
			array(
				$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', '{different-uuid}' ) ),
			)
		);
		try {
			$this->releases()->resolve_release( $repository, 'v2.0.0' );
			self::fail( 'Expected repository UUID mismatch to fail.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'repository_identity_changed', $exception->failure->reason );
		}

		// Missing tag after confirming repository exists.
		$this->queue(
			array(
				$this->response( 404, '{"type":"error"}' ),
				$this->response(
					200,
					$this->json(
						array(
							'uuid'      => self::REPOSITORY_UUID,
							'full_name' => 'acme/my-plugin',
						)
					)
				),
			)
		);
		try {
			$this->releases()->resolve_release( $repository, 'v9.9.9' );
			self::fail( 'Expected missing tag to fail with ref_not_found.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'ref_not_found', $exception->failure->reason );
			self::assertSame( 404, $exception->failure->http_status );
		}

		// Missing repository UUID on reference fails closed.
		$missing_uuid_rejected = false;
		try {
			$this->releases()->resolve_release( new RepositoryReference( 'acme/my-plugin', null, false, null ), 'v2.0.0' );
		} catch ( InvalidArgumentException ) {
			$missing_uuid_rejected = true;
		}
		self::assertTrue( $missing_uuid_rejected );

		// Operation guard refusal.
		$guarded = new BitbucketReleases(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $this->secrets() ) ),
			new BitbucketApiClient(),
			static fn (): bool => false
		);
		$this->expectException( OperationRefused::class );
		$guarded->list_releases( $repository );
	}

	public function test_list_releases_paginates_skips_impossible_calendar_dates_and_marks_search_exhausted(): void {
		$repository = new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null );
		$responses  = array(
			// Downloads page 1: impossible calendar date is skipped; next points to page 2.
			$this->response(
				200,
				$this->json(
					array(
						'values' => array(
							array(
								'name'       => 'my-plugin-1.9.0.zip',
								'size'       => 1024,
								'created_on' => '2026-02-30T12:00:00Z',
							),
						),
						'next'   => 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin/downloads?page=2',
					)
				)
			),
			// Downloads page 2: valid archive.
			$this->response(
				200,
				$this->json(
					array(
						'values' => array(
							array(
								'name'       => 'my-plugin-2.0.0.zip',
								'size'       => 2048,
								'created_on' => '2026-04-12T10:00:00Z',
							),
						),
					)
				)
			),
		);
		// Five tag pages with trailing next URL trigger bounded search_exhausted.
		for ( $page = 1; $page <= 5; $page++ ) {
			$responses[] = $this->response(
				200,
				$this->json(
					array(
						'values' => 1 === $page
							? array(
								array( 'name' => 'v1.9.0' ),
								array( 'name' => 'v2.0.0' ),
							)
							: array(),
						'next'   => 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin/refs/tags?page=' . ( $page + 1 ),
					)
				)
			);
		}
		$this->queue( $responses );

		$result = $this->releases()->list_releases( $repository, array(), true );

		self::assertTrue( $result['search_exhausted'] ?? null );
		self::assertCount( 1, $result['candidates'] );
		self::assertSame( 'v2.0.0', $result['candidates'][0]['tag'] );
		self::assertSame( 'my-plugin-2.0.0.zip@2048:2026-04-12T10:00:00Z', $result['candidates'][0]['artifact_identity'] ?? null );

		// Off-path next cursor fails closed as response_invalid.
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(),
							'next'   => 'https://api.bitbucket.org/2.0/repositories/other/repo/downloads?page=2',
						)
					)
				),
			)
		);
		try {
			$this->releases()->list_releases( $repository );
			self::fail( 'Expected off-path next cursor to fail closed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'response_invalid', $exception->failure->reason );
		}

		// Off-origin next cursor with matching path also fails closed as response_invalid (not transport_other).
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(),
							'next'   => 'https://evil.test/2.0/repositories/acme/my-plugin/downloads?page=2',
						)
					)
				),
			)
		);
		try {
			$this->releases()->list_releases( $repository );
			self::fail( 'Expected off-origin next cursor to fail closed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'response_invalid', $exception->failure->reason );
		}
	}

	public function test_two_part_wordpress_tags_normalize_and_reject_uppercase_v_prefix(): void {
		$repository = new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null );
		$this->queue(
			array(
				$this->response(
					200,
					$this->json(
						array(
							'values' => array(
								array(
									'name'       => 'my-plugin-1.2.zip',
									'size'       => 1234,
									'created_on' => '2026-04-12T10:00:00Z',
								),
								array(
									'name'       => 'my-plugin-1.3.0.zip',
									'size'       => 2345,
									'created_on' => '2026-04-13T10:00:00Z',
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
								array( 'name' => 'v1.2' ),
								array( 'name' => 'V1.3.0' ),
							),
						)
					)
				),
			)
		);

		$result = $this->releases()->list_releases( $repository, array(), true );

		self::assertCount( 1, $result['candidates'] );
		self::assertSame( 'v1.2', $result['candidates'][0]['tag'] );
		self::assertSame( '1.2.0', $result['candidates'][0]['version'] ?? null );
		self::assertSame( 'my-plugin-1.2.zip@1234:2026-04-12T10:00:00Z', $result['candidates'][0]['artifact_identity'] ?? null );

		// Uppercase V tag is rejected fail-closed by resolve_release without HTTP calls.
		$this->queue( array() );
		try {
			$this->releases()->resolve_release( $repository, 'V1.3.0' );
			self::fail( 'Expected uppercase V tag to be rejected as release_invalid.' );
		} catch ( RepositoryReleaseRejected $exception ) {
			self::assertSame( 'release_invalid', $exception->primary_reason() );
		}
		self::assertSame( array(), $this->requests() );
	}

	public function test_blocked_by_site_and_credential_faults_fail_closed_with_closed_reasons(): void {
		$public_repository = new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null );

		// Site-blocked transport maps to blocked_by_site in list_releases() and resolve_release().
		$this->queue( array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ) ) );
		try {
			$this->releases()->list_releases( $public_repository );
			self::fail( 'Expected blocked_by_site on list_releases().' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'blocked_by_site', $exception->failure->reason );
		}

		$this->queue( array( new BitbucketCredentialValidationTransportError( 'http_request_not_executed' ) ) );
		try {
			$this->releases()->resolve_release( $public_repository, 'v2.0.0' );
			self::fail( 'Expected blocked_by_site on resolve_release().' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'blocked_by_site', $exception->failure->reason );
		}

		// Private repository without credential ID fails closed with credential_missing before HTTP.
		$this->queue( array() );
		try {
			$this->releases()->list_releases( new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, true, null ) );
			self::fail( 'Expected credential_missing when private repository has no credential ID.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'credential_missing', $exception->failure->reason );
		}
		self::assertSame( array(), $this->requests() );

		// Missing stored credential profile fails closed with credential_missing before HTTP.
		$this->queue( array() );
		try {
			$this->releases()->resolve_release( new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, true, 'missing-profile' ), 'v2.0.0' );
			self::fail( 'Expected credential_missing when credential profile is absent.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'credential_missing', $exception->failure->reason );
		}
		self::assertSame( array(), $this->requests() );

		// Workspace mismatch on a private repository fails closed with permission_denied before HTTP.
		$this->queue( array() );
		try {
			$this->releases()->list_releases( new RepositoryReference( 'other-workspace/my-plugin', self::REPOSITORY_UUID, true, 'profile' ) );
			self::fail( 'Expected permission_denied when private repository workspace does not match credential.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
		}
		self::assertSame( array(), $this->requests() );
	}

	public function test_resolve_release_handles_truncated_download_listings_without_blocking_matched_releases(): void {
		$repository = new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, false, null );

		// 1 matching ZIP on page 1 + trailing next cursor after page 5 still resolves cleanly.
		$single_match_truncated = array(
			$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
		);
		for ( $page = 1; $page <= 5; $page++ ) {
			$single_match_truncated[] = $this->response(
				200,
				$this->json(
					array(
						'values' => 1 === $page
							? array(
								array(
									'name'       => 'my-plugin-2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00Z',
								),
							)
							: array(),
						'next'   => 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin/downloads?page=' . ( $page + 1 ),
					)
				)
			);
		}
		$this->queue( $single_match_truncated );
		$resolved = $this->releases()->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );
		self::assertSame( 'my-plugin-2.0.0.zip', $resolved['artifact_filename'] );

		// 0 matches across 5 truncated pages fails closed with response_too_large (not package_asset_missing).
		$zero_match_truncated = array(
			$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
		);
		for ( $page = 1; $page <= 5; $page++ ) {
			$zero_match_truncated[] = $this->response(
				200,
				$this->json(
					array(
						'values' => array(),
						'next'   => 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin/downloads?page=' . ( $page + 1 ),
					)
				)
			);
		}
		$this->queue( $zero_match_truncated );
		try {
			$this->releases()->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected truncated download list with 0 matches to fail closed with response_too_large.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'response_too_large', $exception->failure->reason );
		}

		// 2 matching ZIPs already observed before truncation still reject as package_asset_ambiguous.
		$ambiguous_truncated = array(
			$this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ),
		);
		for ( $page = 1; $page <= 5; $page++ ) {
			$ambiguous_truncated[] = $this->response(
				200,
				$this->json(
					array(
						'values' => 1 === $page
							? array(
								array(
									'name'       => 'my-plugin-2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00Z',
								),
								array(
									'name'       => 'my-plugin-v2.0.0.zip',
									'size'       => 102400,
									'created_on' => '2026-08-10T12:30:00Z',
								),
							)
							: array(),
						'next'   => 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin/downloads?page=' . ( $page + 1 ),
					)
				)
			);
		}
		$this->queue( $ambiguous_truncated );
		try {
			$this->releases()->resolve_release( $repository, 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected duplicate matches on truncated list to reject as package_asset_ambiguous.' );
		} catch ( RepositoryReleaseRejected $exception ) {
			self::assertSame( 'package_asset_ambiguous', $exception->primary_reason() );
		}
	}

	public function test_access_tokens_authenticate_releases_with_bearer_enforce_scope_and_strip_on_s3_redirect(): void {
		$token    = 'ATCTT3' . str_repeat( '0a1b', 8 );
		$secrets  = new BitbucketRepositoryBrowserSecretsStub(
			array(
				'repo'    => $this->access_token( 'repository-access-token', $token, 'repository', 'my-plugin' ),
				'project' => $this->access_token( 'project-access-token', $token, 'project', 'PROJ' ),
			)
		);
		$releases = $this->releases( $secrets );

		// Wrong repository slug fails closed before HTTP even on public reference.
		$this->queue( array() );
		try {
			$releases->list_releases( new RepositoryReference( 'acme/other-plugin', self::REPOSITORY_UUID, false, 'repo' ) );
			self::fail( 'Expected repository-access-token scope mismatch to fail before HTTP.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
			self::assertSame( array(), $this->requests() );
		}

		// Valid repository-access-token emits Bearer on API + lazy download authorizer and strips on S3 redirect.
		$this->queue( array( $this->response( 200, $this->tag_body( 'v2.0.0', self::COMMIT, 'acme/my-plugin', self::REPOSITORY_UUID ) ), $this->response( 200, '{"values":[{"name":"my-plugin-2.0.0.zip","size":102400,"created_on":"2026-08-10T12:30:00Z"}]}' ) ) );
		$resolved = $releases->resolve_release( new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, true, 'repo' ), 'v2.0.0', 'v2.0.0' );
		self::assertSame( 'Bearer ' . $token, $this->requests()[0]['arguments']['headers']['Authorization'] );
		/** @var array<string, mixed> $download */
		$download = $resolved['download'];
		self::assertIsCallable( $download['authorize'] ?? null );
		self::assertSame( array( 'Authorization' => 'Bearer ' . $token ), ( $download['authorize'] )( (string) ( $download['url'] ?? '' ) ) );

		$policy_path = \ran_booster_bitbucket_certified_core_root() . '/vendor/rocketsarenostalgic/wp-release-updater/src/Provider/HttpTransferPolicy.php';
		require_once $policy_path;
		$resolve_redirect = array( 'RAN\\WPReleaseUpdater\\V1\\Provider\\HttpTransferPolicy', 'resolve_redirect' );
		self::assertTrue( is_callable( $resolve_redirect ) );
		$redirect = $resolve_redirect( $download['url'], 'https://bbuseruploads.s3.amazonaws.com/signed/my-plugin-2.0.0.zip', $download['redirect_origins'], $download['allowed_origins'] );
		self::assertIsArray( $redirect );
		self::assertTrue( $redirect['strip_auth'] ?? null );

		// Project access token fails closed on list_releases() before /downloads or /refs/tags when repository belongs to another project.
		$this->queue( array( $this->response( 200, '{"uuid":"' . self::REPOSITORY_UUID . '","full_name":"acme/my-plugin","project":{"key":"OTHER"}}' ) ) );
		try {
			$releases->list_releases( new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, true, 'project' ) );
			self::fail( 'Expected project-access-token list_releases() mismatch to fail.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
			self::assertCount( 1, $this->requests() );
			self::assertSame( 'https://api.bitbucket.org/2.0/repositories/acme/my-plugin?fields=uuid%2Cfull_name%2Cproject.key', $this->requests()[0]['url'] );
		}

		// Project access token fails closed when tag repository belongs to another project.
		$this->queue( array( $this->response( 200, '{"name":"v2.0.0","target":{"hash":"' . self::COMMIT . '","repository":{"full_name":"acme/my-plugin","uuid":"' . self::REPOSITORY_UUID . '","project":{"key":"OTHER"}}}}' ) ) );
		try {
			$releases->resolve_release( new RepositoryReference( 'acme/my-plugin', self::REPOSITORY_UUID, true, 'project' ), 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected project-access-token mismatch to fail.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
		}
	}

	/** @return array<string, mixed> */
	private function access_token( string $kind, string $token, string $scope_key, string $scope_value ): array {
		return array(
			'provider'      => 'bb',
			'kind'          => $kind,
			'configuration' => array(
				'workspace' => 'acme',
				$scope_key  => $scope_value,
			),
			'secret'        => $token,
		);
	}

	private function releases( ?BitbucketRepositoryBrowserSecretsStub $secrets = null ): BitbucketReleases {
		return new BitbucketReleases(
			new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( $secrets ?? $this->secrets() ) ),
			new BitbucketApiClient()
		);
	}

	private function secrets(): BitbucketRepositoryBrowserSecretsStub {
		return new BitbucketRepositoryBrowserSecretsStub(
			array(
				'profile' => array(
					'provider'      => 'bb',
					'kind'          => 'api-token',
					'configuration' => array(
						'workspace' => 'acme',
						'email'     => self::EMAIL,
					),
					'secret'        => self::TOKEN,
				),
			)
		);
	}

	private function tag_body( string $name, string $hash, string $full_name, string $uuid ): string {
		return $this->json(
			array(
				'name'   => $name,
				'target' => array(
					'hash'       => $hash,
					'repository' => array(
						'uuid'      => $uuid,
						'full_name' => $full_name,
					),
				),
			)
		);
	}

	/** @param array<string, mixed> $value */
	private function json( array $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Deterministic JSON fixture encoding outside WordPress runtime.
		return json_encode( $value, JSON_THROW_ON_ERROR );
	}

	/** @return array<string, mixed> */
	private function response( int $status, string $body ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => $body,
		);
	}

	/** @param list<mixed> $responses */
	private function queue( array $responses ): void {
		\RAN\Booster\Bitbucket\bitbucket_repository_http_queue( $responses );
	}

	/**
	 * Read the HTTP requests recorded so far; each release operation can add more.
	 *
	 * @return list<array{url: string, arguments: array<string, mixed>}>
	 * @phpstan-impure
	 */
	private function requests(): array {
		return \RAN\Booster\Bitbucket\bitbucket_credential_validation_http_requests();
	}
}
