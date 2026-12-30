<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\Support\OperationRefused;
use SensitiveParameter;
use Throwable;

/**
 * Host-protocol published releases over Bitbucket Cloud Git Tags and Repository Downloads.
 */
final readonly class BitbucketReleases implements RepositoryReleaseSupport {

	private const API_BASE                  = 'https://api.bitbucket.org/2.0/repositories/';
	private const API_ORIGIN                = 'https://api.bitbucket.org';
	private const DOWNLOAD_REDIRECT_ORIGIN  = 'https://bbuseruploads.s3.amazonaws.com';
	private const WEB_BASE                  = 'https://bitbucket.org/';
	private const PAGE_SIZE                 = 100;
	private const MAX_PAGES                 = 5;
	private const LIST_BYTES_LIMIT          = 1048576;
	private const RESPONSE_LIMIT            = 262144;
	private const MAX_OPAQUE_IDENTITY_BYTES = 191;
	private const TAG_FIELDS                = 'name,target.hash,target.repository.uuid,target.repository.full_name';
	private const TAG_LIST_FIELDS           = 'values.name,next';
	private const DOWNLOAD_LIST_FIELDS      = 'values.name,values.size,values.created_on,next';
	private const REPOSITORY_PROBE_FIELDS   = 'uuid,full_name';

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;

	/** @param (callable(): bool)|null $operation_allowed Optional fresh host authorization check run around remote reads and downloads. */
	public function __construct(
		private BitbucketCredentialLoader $credentials,
		private BitbucketApiClient $api,
		?callable $operation_allowed = null
	) {
		$this->operation_allowed = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		try {
			$coordinates = BitbucketRepositoryCoordinates::from_full_name( $repository->locator );
		} catch ( InvalidArgumentException ) {
			return '';
		}

		return self::WEB_BASE
			. rawurlencode( $coordinates->get_workspace() )
			. '/'
			. rawurlencode( $coordinates->get_repository_slug() );
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		$update_uri = $this->expected_update_uri( $repository );
		if ( '' === $update_uri
			|| 1 !== preg_match( '/\A[^\x00-\x20\x7F]{1,100}\z/D', $tag )
			|| ! GitReferenceSyntax::is_valid_named_reference( $tag )
		) {
			return '';
		}

		return $update_uri . '/src/' . implode( '/', array_map( 'rawurlencode', explode( '/', $tag ) ) );
	}

	public function list_releases(
		RepositoryReference $repository,
		array $conditional = array(),
		bool $asset_binding = false
	): array {
		unset( $conditional );
		$this->assert_operation_allowed();

		$coordinates = $this->parse_coordinates( $repository->locator );
		$workspace   = $coordinates->get_workspace();
		$repo_slug   = $coordinates->get_repository_slug();
		$credential  = $this->resolve_credential( $repository, $workspace, $repo_slug );
		$rate_limit  = self::empty_rate_limit();

		if ( null !== $credential?->get_project() ) {
			$expected_repo_id = is_string( $repository->provider_repository_id ) && '' !== trim( $repository->provider_repository_id )
				? trim( $repository->provider_repository_id )
				: null;
			$this->probe_repository_identity( $workspace, $repo_slug, $coordinates->get_full_name(), $expected_repo_id, $credential, $rate_limit );
		}

		$downloads_result = $this->fetch_downloads( $workspace, $repo_slug, $credential, $rate_limit );
		$downloads        = $downloads_result['downloads'];
		$search_exhausted = $downloads_result['exhausted'];
		$candidates       = array();

		if ( array() !== $downloads ) {
			$tags_result      = $this->fetch_tag_names( $workspace, $repo_slug, $credential, $rate_limit );
			$search_exhausted = $search_exhausted || $tags_result['exhausted'];

			foreach ( $tags_result['tags'] as $tag ) {
				$version = self::version_from_tag( $tag );
				if ( null === $version ) {
					continue;
				}

				$matched     = $this->matching_downloads( $repo_slug, $tag, $version, $downloads );
				$details_url = $this->release_details_url( $repository, $tag );
				if ( array() === $matched || '' === $details_url ) {
					continue;
				}

				$candidate = array(
					'release_identity'      => $tag,
					'tag'                   => $tag,
					'version'               => $version,
					'draft'                 => false,
					'prerelease'            => str_contains( $version, '-' ),
					'publication_immutable' => false,
					'published_at'          => $matched[0]['created_on'],
					'details_url'           => $details_url,
					'expected_asset_names'  => array_map(
						static fn ( array $item ): string => $item['name'],
						$matched
					),
				);

				if ( $asset_binding && 1 === count( $matched ) ) {
					$artifact_identity = self::build_artifact_identity(
						$matched[0]['name'],
						$matched[0]['size'],
						$matched[0]['artifact_created_on']
					);
					if ( null !== $artifact_identity ) {
						$candidate['artifact_identity'] = $artifact_identity;
						$candidate['artifact_sha256']   = null;
					}
				}

				$candidates[] = $candidate;
			}
		}

		return array(
			'candidates'       => $candidates,
			'not_modified'     => false,
			'search_exhausted' => $search_exhausted,
			'conditional'      => array(
				'etag'          => null,
				'last_modified' => null,
			),
			'rate_limit'       => $rate_limit,
		);
	}

	public function resolve_release(
		RepositoryReference $repository,
		string $provider_release_id,
		?string $expected_tag = null
	): array {
		$this->assert_operation_allowed();

		$coordinates      = $this->parse_coordinates( $repository->locator );
		$expected_repo_id = is_string( $repository->provider_repository_id ) ? trim( $repository->provider_repository_id ) : '';
		if ( '' === $expected_repo_id ) {
			throw new InvalidArgumentException( 'The Bitbucket repository configuration is invalid.' );
		}

		$tag     = $provider_release_id;
		$version = self::version_from_tag( $tag );
		if ( ! self::is_bounded_opaque_identity( $tag )
			|| ! GitReferenceSyntax::is_valid_named_reference( $tag )
			|| null === $version
		) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}

		if ( null !== $expected_tag && ! hash_equals( $expected_tag, $tag ) ) {
			throw RepositoryReleaseRejected::for_reason( 'release_changed' );
		}

		$workspace  = $coordinates->get_workspace();
		$repo_slug  = $coordinates->get_repository_slug();
		$full_name  = $coordinates->get_full_name();
		$credential = $this->resolve_credential( $repository, $workspace, $repo_slug );
		$rate_limit = self::empty_rate_limit();

		$tag_fields = null !== $credential?->get_project()
			? self::TAG_FIELDS . ',target.repository.project.key'
			: self::TAG_FIELDS;
		$tag_url    = self::API_BASE
			. rawurlencode( $workspace )
			. '/'
			. rawurlencode( $repo_slug )
			. '/refs/tags/'
			. implode( '/', array_map( 'rawurlencode', explode( '/', $tag ) ) )
			. '?'
			. http_build_query( array( 'fields' => $tag_fields ), '', '&', PHP_QUERY_RFC3986 );

		$tag_response = $this->request_raw( $tag_url, $credential, $rate_limit );
		if ( 404 === $tag_response->get_status() ) {
			$this->probe_repository_identity( $workspace, $repo_slug, $full_name, $expected_repo_id, $credential, $rate_limit );
			throw new ProviderRequestFailed( new ProviderFailure( 'ref_not_found', 404 ) );
		}

		$commit_sha       = $this->validate_tag_record( $this->decode_success_json( $tag_response ), $tag, $full_name, $expected_repo_id, $credential );
		$downloads_result = $this->fetch_downloads( $workspace, $repo_slug, $credential, $rate_limit );
		$downloads        = $downloads_result['downloads'];
		$matched          = $this->matching_downloads( $repo_slug, $tag, $version, $downloads );

		if ( count( $matched ) > 1 ) {
			throw RepositoryReleaseRejected::for_reason( 'package_asset_ambiguous' );
		}

		if ( 0 === count( $matched ) ) {
			if ( $this->has_unversioned_slug_archive( $repo_slug, $downloads ) ) {
				throw RepositoryReleaseRejected::for_reason( 'package_asset_ambiguous' );
			}

			if ( $downloads_result['exhausted'] ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'response_too_large' ) );
			}

			throw RepositoryReleaseRejected::for_reason( 'package_asset_missing' );
		}

		$asset             = $matched[0];
		$artifact_identity = self::build_artifact_identity( $asset['name'], $asset['size'], $asset['artifact_created_on'] );
		$details_url       = $this->release_details_url( $repository, $tag );
		if ( null === $artifact_identity || '' === $details_url ) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}

		$download = array(
			'url'              => self::API_BASE
				. rawurlencode( $workspace )
				. '/'
				. rawurlencode( $repo_slug )
				. '/downloads/'
				. rawurlencode( $asset['name'] ),
			'allowed_origins'  => array( self::API_ORIGIN ),
			'redirect_origins' => array( self::API_ORIGIN, self::DOWNLOAD_REDIRECT_ORIGIN ),
			'max_redirects'    => 1,
		);
		if ( null !== $credential ) {
			$download['authorize'] = function ( #[SensitiveParameter] string $url ) use ( $repository, $workspace, $repo_slug ): ?array {
				unset( $url );
				$this->assert_operation_allowed();
				$fresh = $this->resolve_credential( $repository, $workspace, $repo_slug );
				if ( null === $fresh ) {
					return null;
				}
				$authorized = $fresh->authorize( array( 'headers' => array() ) );
				$header     = is_array( $authorized['headers'] ?? null )
					? ( $authorized['headers']['Authorization'] ?? null )
					: null;
				if ( ! is_string( $header ) || '' === $header ) {
					throw BitbucketCredentialException::not_usable();
				}

				return array( 'Authorization' => $header );
			};
		}

		return array(
			'repository_identity' => $expected_repo_id,
			'release_identity'    => $tag,
			'tag'                 => $tag,
			'draft'               => false,
			'prerelease'          => str_contains( $version, '-' ),
			'details_url'         => $details_url,
			'commit_identity'     => $commit_sha,
			'artifact_filename'   => $asset['name'],
			'artifact_identity'   => $artifact_identity,
			'artifact_size'       => $asset['size'],
			'artifact_sha256'     => null,
			'assurance_facts'     => array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => false,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => false,
				'publication_immutable'         => false,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => false,
			),
			'download'            => $download,
		);
	}

	/**
	 * @param array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int} $rate_limit
	 * @return array{downloads: list<array{name: string, size: int, created_on: string, artifact_created_on: string}>, exhausted: bool}
	 */
	private function fetch_downloads(
		string $workspace,
		string $repo_slug,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		array &$rate_limit
	): array {
		$collection_path = '/2.0/repositories/' . rawurlencode( $workspace ) . '/' . rawurlencode( $repo_slug ) . '/downloads';
		$first_url       = self::API_ORIGIN . $collection_path . '?' . http_build_query(
			array(
				'pagelen' => self::PAGE_SIZE,
				'fields'  => self::DOWNLOAD_LIST_FIELDS,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		$page_result     = $this->fetch_paginated_collection( $first_url, $collection_path, $credential, $rate_limit, true );
		$downloads       = array();

		foreach ( $page_result['values'] as $item ) {
			if ( ! is_array( $item )
				|| ! is_string( $item['name'] ?? null )
				|| ! is_int( $item['size'] ?? null )
				|| $item['size'] < 1
				|| ! is_string( $item['created_on'] ?? null )
			) {
				continue;
			}
			$timestamps = self::normalize_utc_timestamps( $item['created_on'] );
			if ( null === $timestamps || ! self::is_safe_zip_filename( $item['name'] ) ) {
				continue;
			}

			$downloads[] = array(
				'name'                => $item['name'],
				'size'                => $item['size'],
				'created_on'          => $timestamps['published_at'],
				'artifact_created_on' => $timestamps['identity'],
			);
		}

		return array(
			'downloads' => $downloads,
			'exhausted' => $page_result['exhausted'],
		);
	}

	/**
	 * @param array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int} $rate_limit
	 * @return array{tags: list<string>, exhausted: bool}
	 */
	private function fetch_tag_names(
		string $workspace,
		string $repo_slug,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		array &$rate_limit
	): array {
		$collection_path = '/2.0/repositories/' . rawurlencode( $workspace ) . '/' . rawurlencode( $repo_slug ) . '/refs/tags';
		$first_url       = self::API_ORIGIN . $collection_path . '?' . http_build_query(
			array(
				'pagelen' => self::PAGE_SIZE,
				'sort'    => '-target.date',
				'fields'  => self::TAG_LIST_FIELDS,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		$page_result     = $this->fetch_paginated_collection( $first_url, $collection_path, $credential, $rate_limit, false );
		$tags            = array();
		$seen_names      = array();

		foreach ( $page_result['values'] as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['name'] ?? null ) ) {
				continue;
			}
			$name = $item['name'];
			if ( isset( $seen_names[ $name ] ) || ! self::is_bounded_opaque_identity( $name ) ) {
				continue;
			}
			$seen_names[ $name ] = true;
			$tags[]              = $name;
		}

		return array(
			'tags'      => $tags,
			'exhausted' => $page_result['exhausted'],
		);
	}

	/**
	 * @param array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int} $rate_limit
	 * @return array{values: list<mixed>, exhausted: bool}
	 */
	private function fetch_paginated_collection(
		string $first_url,
		string $collection_path,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		array &$rate_limit,
		bool $map_402_plan_limit
	): array {
		$url            = $first_url;
		$values         = array();
		$seen_urls      = array();
		$response_bytes = 0;
		$exhausted      = false;

		for ( $page = 1; $page <= self::MAX_PAGES; ++$page ) {
			if ( isset( $seen_urls[ $url ] ) ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
			}
			if ( 1 < $page ) {
				$this->assert_collection_url( $url, $collection_path );
			}
			$seen_urls[ $url ] = true;

			$remaining = self::LIST_BYTES_LIMIT - $response_bytes;
			$response  = $this->request_raw( $url, $credential, $rate_limit, min( self::RESPONSE_LIMIT, max( 1, $remaining ) ) );

			// Bitbucket Free workspaces return HTTP 402 with text/html on /downloads; never JSON-decode 402.
			if ( $map_402_plan_limit && 402 === $response->get_status() ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'plan_feature_unavailable', 402 ) );
			}

			$response_bytes += strlen( $response->get_body() );
			if ( $response_bytes > self::LIST_BYTES_LIMIT ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'response_too_large' ) );
			}

			$data = $this->decode_success_json( $response );
			if ( ! isset( $data['values'] ) || ! is_array( $data['values'] ) || ! array_is_list( $data['values'] ) ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
			}

			foreach ( $data['values'] as $item ) {
				$values[] = $item;
			}

			if ( ! array_key_exists( 'next', $data ) || null === $data['next'] ) {
				break;
			}
			if ( ! is_string( $data['next'] ) || '' === $data['next'] ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
			}
			if ( self::MAX_PAGES === $page ) {
				$exhausted = true;
				break;
			}
			$url = $data['next'];
		}

		return array(
			'values'    => $values,
			'exhausted' => $exhausted,
		);
	}

	/** @param array<string, mixed> $tag_data */
	private function validate_tag_record(
		array $tag_data,
		string $expected_tag,
		string $expected_full_name,
		string $expected_repo_id,
		#[SensitiveParameter] ?BitbucketCredential $credential = null
	): string {
		$hash = is_array( $tag_data['target'] ?? null ) ? ( $tag_data['target']['hash'] ?? null ) : null;
		$repo = is_array( $tag_data['target'] ?? null ) && is_array( $tag_data['target']['repository'] ?? null )
			? $tag_data['target']['repository']
			: null;

		if ( ! is_string( $tag_data['name'] ?? null )
			|| ! hash_equals( $expected_tag, $tag_data['name'] )
			|| ! is_string( $hash )
			|| 1 !== preg_match( '/\A[0-9a-f]{40}\z/iD', $hash )
		) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}

		$this->assert_repository_identity( $repo, $expected_full_name, $expected_repo_id, $credential );

		return strtolower( $hash );
	}

	/** @param array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int} $rate_limit */
	private function probe_repository_identity(
		string $workspace,
		string $repo_slug,
		string $expected_full_name,
		?string $expected_repo_id,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		array &$rate_limit
	): void {
		$fields   = null !== $credential?->get_project()
			? self::REPOSITORY_PROBE_FIELDS . ',project.key'
			: self::REPOSITORY_PROBE_FIELDS;
		$url      = self::API_BASE
			. rawurlencode( $workspace )
			. '/'
			. rawurlencode( $repo_slug )
			. '?'
			. http_build_query( array( 'fields' => $fields ), '', '&', PHP_QUERY_RFC3986 );
		$response = $this->request_raw( $url, $credential, $rate_limit );

		$this->assert_repository_identity( $this->decode_success_json( $response ), $expected_full_name, $expected_repo_id, $credential );
	}

	private function assert_repository_identity(
		mixed $repository,
		string $expected_full_name,
		?string $expected_repo_id,
		#[SensitiveParameter] ?BitbucketCredential $credential = null
	): void {
		$returned_full_name = is_array( $repository ) ? ( $repository['full_name'] ?? null ) : null;
		$returned_uuid      = is_array( $repository ) ? ( $repository['uuid'] ?? null ) : null;

		if ( ! is_string( $returned_full_name )
			|| 0 !== strcasecmp( $expected_full_name, $returned_full_name )
			|| ( null !== $expected_repo_id && ( ! is_string( $returned_uuid ) || '' === trim( $returned_uuid ) ) )
		) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}

		if ( null !== $expected_repo_id && ! hash_equals( $expected_repo_id, $returned_uuid ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'repository_identity_changed' ) );
		}

		if ( null !== $credential?->get_project() ) {
			$returned_project = is_array( $repository['project'] ?? null ) ? ( $repository['project']['key'] ?? null ) : null;
			if ( ! is_string( $returned_project ) || '' === trim( $returned_project ) ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
			}
			if ( ! $credential->allows_project( $returned_project ) ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied' ) );
			}
		}
	}

	/**
	 * @param list<array{name: string, size: int, created_on: string, artifact_created_on: string}> $downloads
	 * @return list<array{name: string, size: int, created_on: string, artifact_created_on: string}>
	 */
	private function matching_downloads( string $repo_slug, string $tag, string $version, array $downloads ): array {
		$stripped_tag   = str_starts_with( $tag, 'v' ) ? substr( $tag, 1 ) : $tag;
		$expected_names = array_unique(
			array(
				$repo_slug . '-' . $version . '.zip',
				$repo_slug . '-' . $tag . '.zip',
				$repo_slug . '-' . $stripped_tag . '.zip',
			)
		);
		$matches        = array();

		foreach ( $downloads as $download ) {
			if ( in_array( $download['name'], $expected_names, true ) ) {
				$matches[] = $download;
			}
		}

		return $matches;
	}

	/** @param list<array{name: string, size: int, created_on: string, artifact_created_on: string}> $downloads */
	private function has_unversioned_slug_archive( string $repo_slug, array $downloads ): bool {
		$unversioned = $repo_slug . '.zip';
		foreach ( $downloads as $download ) {
			if ( $unversioned === $download['name'] ) {
				return true;
			}
		}

		return false;
	}

	/** @param array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int} $rate_limit */
	private function request_raw(
		#[SensitiveParameter] string $url,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		array &$rate_limit,
		int $response_size = self::RESPONSE_LIMIT
	): BitbucketApiResponse {
		$this->assert_operation_allowed();
		try {
			$response = $this->api->get( $url, $credential, 15, $response_size );
		} catch ( BitbucketApiException $exception ) {
			$reason = match ( $exception->get_reason() ) {
				BitbucketApiException::BLOCKED_BY_SITE => 'blocked_by_site',
				BitbucketApiException::INVALID_RESPONSE, BitbucketApiException::INVALID_URL => 'response_invalid',
				default => 'transport_other',
			};
			throw new ProviderRequestFailed( new ProviderFailure( $reason ) );
		}

		$rate_limit = array(
			'limited'     => $response->is_rate_limited(),
			'remaining'   => $response->get_rate_limit_remaining(),
			'reset_at'    => $response->get_rate_limit_reset_at(),
			'retry_after' => $response->get_retry_after(),
		);

		return $response;
	}

	/** @return array<string, mixed> */
	private function decode_success_json( BitbucketApiResponse $response ): array {
		$failure = $response->to_provider_failure();
		if ( null !== $failure ) {
			throw new ProviderRequestFailed( $failure );
		}

		$decoded = json_decode( $response->get_body(), true, 512, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}

		return $decoded;
	}

	private function resolve_credential( RepositoryReference $repository, string $workspace, string $repo_slug ): ?BitbucketCredential {
		$credential_id = $repository->credential_id;
		if ( null === $credential_id ) {
			if ( ! $repository->private ) {
				return null;
			}

			throw new ProviderRequestFailed( new ProviderFailure( 'credential_missing' ) );
		}

		try {
			$credential = $this->credentials->load( $credential_id );
		} catch ( BitbucketCredentialException $exception ) {
			$reason = $exception->is_store_unavailable() ? 'credential_store_unavailable' : 'credential_missing';
			throw new ProviderRequestFailed( new ProviderFailure( $reason ) );
		}

		if ( ( $repository->private || $credential->is_access_token() ) && ! $credential->allows_repository( $workspace, $repo_slug ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied' ) );
		}

		return $credential;
	}

	private function parse_coordinates( string $locator ): BitbucketRepositoryCoordinates {
		try {
			return BitbucketRepositoryCoordinates::from_full_name( $locator );
		} catch ( InvalidArgumentException ) {
			throw new InvalidArgumentException( 'The Bitbucket repository locator is invalid.' );
		}
	}

	private function assert_collection_url( #[SensitiveParameter] string $url, string $expected_path ): void {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ( $parts['path'] ?? null ) !== $expected_path ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}
	}

	private function assert_operation_allowed(): void {
		if ( null === $this->operation_allowed ) {
			return;
		}
		try {
			$allowed = true === ( $this->operation_allowed )();
		} catch ( Throwable ) {
			$allowed = false;
		}
		if ( ! $allowed ) {
			throw new OperationRefused( 'The Bitbucket release operation is unavailable.' );
		}
	}

	/** @return array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int} */
	private static function empty_rate_limit(): array {
		return array(
			'limited'     => false,
			'remaining'   => null,
			'reset_at'    => null,
			'retry_after' => null,
		);
	}

	private static function version_from_tag( string $tag ): ?string {
		$trimmed = trim( $tag );
		if ( '' === $trimmed || $trimmed !== $tag || strlen( $tag ) > 101 || str_contains( $trimmed, '+' ) ) {
			return null;
		}
		$candidate = str_starts_with( $trimmed, 'v' )
			? substr( $trimmed, 1 )
			: $trimmed;
		if ( strlen( $candidate ) > 100 ) {
			return null;
		}
		if ( 1 === preg_match( '/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\z/D', $candidate, $matches ) ) {
			$normalized = $matches[1] . '.' . $matches[2] . '.0';

			return strlen( $normalized ) <= 100 ? $normalized : null;
		}
		if ( 1 !== preg_match( '/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*)?\z/D', $candidate ) ) {
			return null;
		}

		return $candidate;
	}

	/** @return array{published_at: string, identity: string}|null */
	private static function normalize_utc_timestamps( string $raw ): ?array {
		if ( 1 !== preg_match( '/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})\z/D', $raw, $matches ) ) {
			return null;
		}
		$fraction         = $matches[2];
		$without_fraction = $matches[1] . $matches[3];
		$parsed           = DateTimeImmutable::createFromFormat( '!' . DATE_ATOM, $without_fraction );
		$errors           = DateTimeImmutable::getLastErrors();
		if ( false === $parsed || ( is_array( $errors ) && ( 0 < $errors['warning_count'] || 0 < $errors['error_count'] ) ) ) {
			return null;
		}

		$utc_whole        = $parsed->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s' );
		$trimmed_fraction = '' !== $fraction ? rtrim( $fraction, '0' ) : '';
		$identity_suffix  = '.' === $trimmed_fraction ? '' : $trimmed_fraction;

		return array(
			'published_at' => $utc_whole . 'Z',
			'identity'     => $utc_whole . $identity_suffix . 'Z',
		);
	}

	private static function build_artifact_identity( string $filename, int $size, string $created_on_utc ): ?string {
		$identity = $filename . '@' . $size . ':' . $created_on_utc;

		return self::is_bounded_opaque_identity( $identity ) ? $identity : null;
	}

	private static function is_bounded_opaque_identity( string $value ): bool {
		return '' !== $value
			&& strlen( $value ) <= self::MAX_OPAQUE_IDENTITY_BYTES
			&& 1 === preg_match( '/\A[\x21-\x7E]+\z/D', $value );
	}

	private static function is_safe_zip_filename( string $name ): bool {
		return '' !== $name
			&& strlen( $name ) <= 128
			&& str_ends_with( strtolower( $name ), '.zip' )
			&& ! str_contains( $name, '/' )
			&& ! str_contains( $name, '\\' )
			&& 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]*\.zip\z/iD', $name );
	}
}
