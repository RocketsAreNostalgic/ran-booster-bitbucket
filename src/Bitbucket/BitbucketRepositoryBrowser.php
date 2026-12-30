<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBrowseMode;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\Support\OperationRefused;
use RAN\RepositoryProvider\Support\PaginatedBrowser;
use RAN\UpdaterSupport\V1\RepositoryRelativePath;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Bitbucket Cloud repository browser, exact lookup, and immutable-commit path inspection backed by Core's PaginatedBrowser.
 */
final readonly class BitbucketRepositoryBrowser {

	private const API_BASE            = 'https://api.bitbucket.org/2.0/repositories/';
	private const PER_PAGE            = 100;
	private const LIST_FIELDS         = 'values.uuid,values.full_name,values.is_private,values.mainbranch.name,next';
	private const PROJECT_LIST_FIELDS = 'values.uuid,values.full_name,values.is_private,values.mainbranch.name,values.project.key,next';
	private const LOOKUP_FIELDS       = 'uuid,full_name,is_private,mainbranch.name';
	private const PATH_META_FIELDS    = 'type,path,commit.hash,commit.repository.uuid,commit.repository.full_name';
	private const COMMIT_PROBE_FIELDS = 'hash,repository.uuid,repository.full_name';

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;
	private PaginatedBrowser $paginator;

	/** @param (callable(): bool)|null $operation_allowed Optional fresh host authorization check run around pagination and path inspection. */
	public function __construct(
		private BitbucketCredentialLoader $credentials,
		private BitbucketApiClient $api,
		?callable $operation_allowed = null
	) {
		$this->operation_allowed = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
		$this->paginator         = new PaginatedBrowser( $operation_allowed );
	}

	public function browse( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		if ( RepositoryBrowseMode::PUBLIC_OWNER === $request->get_mode() ) {
			$workspace  = $this->validate_workspace( (string) $request->get_owner() );
			$credential = null;

			if ( null !== $request->get_credential_id() ) {
				$credential = $this->load_credential( $request->get_credential_id() );
				if ( $credential->is_access_token() && 0 !== strcasecmp( $workspace, $credential->get_workspace() ) ) {
					throw new RuntimeException( 'The selected Bitbucket credential belongs to another workspace.', 400 );
				}
				if ( null !== $credential->get_repository() ) {
					return $this->browse_single_repository( $credential, null, true, $request );
				}
			}

			return $this->list_repositories(
				$workspace,
				$credential,
				null,
				true,
				$request
			);
		}

		$credential_id = (string) $request->get_credential_id();
		$credential    = $this->load_credential( $credential_id );

		if ( null !== $credential->get_repository() ) {
			return $this->browse_single_repository( $credential, $credential_id, false, $request );
		}

		return $this->list_repositories(
			$credential->get_workspace(),
			$credential,
			$credential_id,
			false,
			$request
		);
	}

	public function repository(
		string $full_name,
		?string $credential_id = null,
		float|int $timeout = 15,
		int $response_size = 262144,
		bool $public_only = false
	): RepositoryDescriptor {
		try {
			$coordinates = BitbucketRepositoryCoordinates::from_full_name( $full_name );
		} catch ( InvalidArgumentException ) {
			throw new RuntimeException( 'Enter a valid Bitbucket repository in workspace/repository form.', 400 );
		}

		$workspace              = $coordinates->get_workspace();
		$repository_slug        = $coordinates->get_repository_slug();
		$credential             = null;
		$resolved_credential_id = null;

		if ( null !== $credential_id ) {
			$credential = $this->load_credential( $credential_id );

			if ( ( ! $public_only || $credential->is_access_token() ) && ! $credential->allows_repository( $workspace, $repository_slug ) ) {
				$message = 0 !== strcasecmp( $workspace, $credential->get_workspace() )
					? 'The selected Bitbucket credential belongs to another workspace.'
					: 'The selected Bitbucket credential belongs to another repository.';
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe scope error message.
				throw new RuntimeException( $message, 400 );
			}

			$resolved_credential_id = trim( $credential_id );
		}

		$fields = null !== $credential?->get_project() ? self::LOOKUP_FIELDS . ',project.key' : self::LOOKUP_FIELDS;
		$url    = self::API_BASE . rawurlencode( $workspace ) . '/' . rawurlencode( $repository_slug ) . '?' . http_build_query( array( 'fields' => $fields ), '', '&', PHP_QUERY_RFC3986 );

		$response = $this->request( $url, $credential, 'repository_not_found_or_no_access', $timeout, $response_size );
		$item     = json_decode( $response->get_body(), true, 512, JSON_BIGINT_AS_STRING );

		if ( null !== $credential?->get_project() ) {
			$project_key = is_array( $item ) && is_array( $item['project'] ?? null ) ? ( $item['project']['key'] ?? null ) : null;
			if ( ! is_string( $project_key ) || '' === trim( $project_key ) ) {
				throw new RuntimeException( 'Bitbucket returned an invalid repository response.', 502 );
			}
			if ( ! $credential->allows_project( $project_key ) ) {
				throw new RuntimeException( 'The selected Bitbucket credential belongs to another project.', 400 );
			}
		}

		$repository = $this->descriptor_from_item( $item, $resolved_credential_id, $workspace, true, $coordinates->get_full_name(), $credential?->get_project() );

		if ( null === $repository || ! $coordinates->matches_full_name( $repository->locator ) ) {
			throw new RuntimeException( 'Bitbucket returned an invalid repository response.', 502 );
		}

		if ( $public_only && $repository->private ) {
			throw new RuntimeException( 'The selected Bitbucket repository is not public.', 400 );
		}

		return $repository;
	}

	/** Check whether one normalized repository-relative directory exists at an immutable 40-char commit SHA. */
	public function path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
		$this->assert_operation_allowed();
		try {
			$coordinates     = BitbucketRepositoryCoordinates::from_full_name( $repository->locator );
			$normalized_path = RepositoryRelativePath::normalize( $path );
		} catch ( InvalidArgumentException $exception ) {
			throw new RuntimeException( 'The Bitbucket repository path check is invalid.', 400, $exception );
		}
		if ( 1 !== preg_match( '/\A[0-9a-f]{40}\z/iD', $ref ) ) {
			throw new RuntimeException( 'The Bitbucket repository path check is invalid.', 400 );
		}

		$commit          = strtolower( $ref );
		$credential      = $this->path_credential( $repository, $coordinates->get_workspace(), $coordinates->get_repository_slug() );
		$include_project = null !== $credential?->get_project();
		$meta_fields     = $include_project ? self::PATH_META_FIELDS . ',commit.repository.project.key' : self::PATH_META_FIELDS;
		$probe_fields    = $include_project ? self::COMMIT_PROBE_FIELDS . ',repository.project.key' : self::COMMIT_PROBE_FIELDS;
		$repo_base       = self::API_BASE . rawurlencode( $coordinates->get_workspace() ) . '/' . rawurlencode( $coordinates->get_repository_slug() );
		$meta_url        = $repo_base . '/src/' . $commit . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $normalized_path ) ) )
			. '?format=meta&fields=' . rawurlencode( $meta_fields );
		$response        = $this->request_path_response( $meta_url, $credential );
		if ( 404 === $response->get_status() ) {
			$probe = $this->decode_path_json( $this->request_path_response( $repo_base . '/commit/' . $commit . '?fields=' . rawurlencode( $probe_fields ), $credential ) );
			$this->assert_commit_identity( $probe, $commit, $coordinates->get_full_name(), $repository->provider_repository_id, $credential );
			return false;
		}

		$data = $this->decode_path_json( $response );
		$type = $data['type'] ?? null;
		if ( ( 'commit_directory' !== $type && 'commit_file' !== $type ) || ! is_string( $data['path'] ?? null ) || ! hash_equals( $normalized_path, $data['path'] ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}
		$this->assert_commit_identity( $data['commit'] ?? null, $commit, $coordinates->get_full_name(), $repository->provider_repository_id, $credential );

		return 'commit_directory' === $type;
	}

	private function browse_single_repository(
		#[SensitiveParameter] BitbucketCredential $credential,
		?string $credential_id,
		bool $public_only,
		RepositoryBrowseRequest $browse_request
	): RepositoryBrowseResult {
		$this->assert_operation_allowed();
		$workspace       = $credential->get_workspace();
		$repository_slug = (string) $credential->get_repository();
		$url             = self::API_BASE . rawurlencode( $workspace ) . '/' . rawurlencode( $repository_slug ) . '?' . http_build_query( array( 'fields' => self::LOOKUP_FIELDS ), '', '&', PHP_QUERY_RFC3986 );
		$response        = $this->request( $url, $credential, 'repository_not_found_or_no_access', $browse_request->claim_remote_call(), $browse_request->get_response_size_limit(), 504, 422 );
		$browse_request->accept_response_body( $response->get_body() );

		$item = json_decode( $response->get_body(), true, 512, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $item ) || array_is_list( $item ) ) {
			throw new RuntimeException( 'Bitbucket returned an invalid repository list.', 422 );
		}
		if ( $public_only && $this->is_private_item_in_workspace( $item, $workspace ) ) {
			return new RepositoryBrowseResult( array() );
		}

		$repository = $this->descriptor_from_item( $item, $credential_id, $workspace, false, $workspace . '/' . $repository_slug );
		if ( null === $repository ) {
			return new RepositoryBrowseResult( array(), RepositoryBrowseResult::PROVIDER );
		}

		return new RepositoryBrowseResult( $public_only && $repository->private ? array() : array( $repository ) );
	}

	private function list_repositories(
		string $workspace,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		?string $credential_id,
		bool $public_only,
		RepositoryBrowseRequest $browse_request
	): RepositoryBrowseResult {
		$encoded_workspace = rawurlencode( $workspace );
		$collection_path   = '/2.0/repositories/' . $encoded_workspace;
		$expected_project  = $credential?->get_project();
		$query             = array(
			'pagelen' => self::PER_PAGE,
			'fields'  => null !== $expected_project ? self::PROJECT_LIST_FIELDS : self::LIST_FIELDS,
		);
		if ( null !== $expected_project ) {
			$query['q'] = 'project.key="' . $expected_project . '"';
		}
		$first_url  = self::API_BASE . $encoded_workspace . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		$seen_urls  = array();
		$seen_ids   = array();
		$seen_names = array();

		return $this->paginator->browse(
			$browse_request,
			function (
				int $page,
				#[SensitiveParameter] ?string $cursor,
				RepositoryBrowseRequest $request
			) use (
				$first_url,
				$collection_path,
				$workspace,
				$expected_project,
				$credential,
				$credential_id,
				$public_only,
				&$seen_urls,
				&$seen_ids,
				&$seen_names
			): array {
				$url = 1 === $page ? $first_url : (string) $cursor;

				if ( isset( $seen_urls[ $url ] ) ) {
					throw new RuntimeException( 'Bitbucket returned a repeated pagination URL.', 422 );
				}

				if ( 1 < $page ) {
					$this->assert_collection_page_url( $url, $collection_path, $expected_project );
				}

				$seen_urls[ $url ] = true;
				$response          = $this->request(
					$url,
					$credential,
					'owner_not_found',
					$request->claim_remote_call(),
					$request->get_response_size_limit(),
					504,
					422
				);
				$request->accept_response_body( $response->get_body() );

				$data = json_decode( $response->get_body(), true, 512, JSON_BIGINT_AS_STRING );
				if ( ! is_array( $data )
					|| ! isset( $data['values'] )
					|| ! is_array( $data['values'] )
					|| ! array_is_list( $data['values'] )
				) {
					throw new RuntimeException( 'Bitbucket returned an invalid repository list.', 422 );
				}

				$items             = array();
				$had_invalid_items = false;

				foreach ( $data['values'] as $item ) {
					if ( $public_only && $this->is_private_item_in_workspace( $item, $workspace ) ) {
						continue;
					}

					$repository = $this->descriptor_from_item( $item, $credential_id, $workspace, false, null, $expected_project );
					if ( null === $repository ) {
						$had_invalid_items = true;
						continue;
					}

					if ( $public_only && $repository->private ) {
						continue;
					}

					$id_key   = strtolower( $repository->provider_repository_id );
					$name_key = strtolower( $repository->locator );
					if ( isset( $seen_ids[ $id_key ] ) || isset( $seen_names[ $name_key ] ) ) {
						$had_invalid_items = true;
						continue;
					}

					$seen_ids[ $id_key ]     = true;
					$seen_names[ $name_key ] = true;
					$items[]                 = $repository;
				}

				if ( ! array_key_exists( 'next', $data ) || null === $data['next'] ) {
					return array(
						'items'             => $items,
						'has_more'          => false,
						'had_invalid_items' => $had_invalid_items,
					);
				}

				if ( ! is_string( $data['next'] ) || '' === $data['next'] ) {
					return array(
						'items'             => $items,
						'has_more'          => false,
						'had_invalid_items' => true,
					);
				}

				return array(
					'items'             => $items,
					'has_more'          => true,
					'next_cursor'       => $data['next'],
					'had_invalid_items' => $had_invalid_items,
				);
			},
			$public_only
		);
	}

	private function load_credential( string $credential_id ): BitbucketCredential {
		try {
			return $this->credentials->load( $credential_id );
		} catch ( BitbucketCredentialException $exception ) {
			if ( $exception->is_store_unavailable() ) {
				throw new RuntimeException( 'The Bitbucket credential store is unavailable.', 503 );
			}

			throw new RuntimeException( 'The selected Bitbucket credential is unavailable or invalid.', 400 );
		}
	}

	private function request(
		#[SensitiveParameter] string $url,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		string $not_found_reason,
		float|int $timeout = 15,
		int $response_size = 262144,
		int $transport_status = 502,
		int $invalid_status = 502
	): BitbucketApiResponse {
		try {
			$response = $this->api->get( $url, $credential, $timeout, $response_size );
		} catch ( BitbucketApiException $exception ) {
			if ( BitbucketApiException::INVALID_URL === $exception->get_reason() ) {
				throw new RuntimeException( 'The Bitbucket API request URL is not allowed.', 500 );
			}

			if ( BitbucketApiException::BLOCKED_BY_SITE === $exception->get_reason() ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'blocked_by_site' ) );
			}

			if ( BitbucketApiException::TRANSPORT_ERROR === $exception->get_reason() ) {
				throw new RuntimeException( 'Bitbucket could not be reached. Please try again.', $transport_status );
			}

			throw new RuntimeException( 'Bitbucket returned an invalid API response.', $invalid_status );
		}

		$failure = $response->to_provider_failure( $not_found_reason );
		if ( null !== $failure ) {
			throw new ProviderRequestFailed( $failure );
		}

		return $response;
	}

	private function assert_collection_page_url( #[SensitiveParameter] string $url, string $collection_path, ?string $expected_project = null ): void {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ( $parts['path'] ?? null ) !== $collection_path ) {
			throw new RuntimeException( 'Bitbucket returned an invalid repository pagination response.', 422 );
		}
		if ( null === $expected_project ) {
			return;
		}
		$expected = 'project.key="' . $expected_project . '"';
		foreach ( explode( '&', is_string( $parts['query'] ?? null ) ? $parts['query'] : '' ) as $field ) {
			$pair = explode( '=', $field, 2 );
			if ( 'q' === $pair[0] && isset( $pair[1] ) && 0 === strcasecmp( $expected, rawurldecode( $pair[1] ) ) ) {
				return;
			}
		}
		throw new RuntimeException( 'Bitbucket returned an invalid repository pagination response.', 422 );
	}

	private function is_private_item_in_workspace( mixed $item, string $expected_workspace ): bool {
		if ( ! is_array( $item )
			|| true !== ( $item['is_private'] ?? null )
			|| ! is_string( $item['uuid'] ?? null )
			|| '' === trim( $item['uuid'] )
			|| ! is_string( $item['full_name'] ?? null )
		) {
			return false;
		}

		try {
			$coordinates = BitbucketRepositoryCoordinates::from_full_name( trim( $item['full_name'] ) );
		} catch ( InvalidArgumentException ) {
			return false;
		}

		return 0 === strcasecmp( $expected_workspace, $coordinates->get_workspace() );
	}

	private function descriptor_from_item(
		mixed $item,
		?string $credential_id,
		string $expected_workspace,
		bool $require_default_branch = false,
		?string $expected_full_name = null,
		?string $expected_project = null
	): ?RepositoryDescriptor {
		if ( ! is_array( $item )
			|| ! is_string( $item['uuid'] ?? null )
			|| '' === trim( $item['uuid'] )
			|| ! is_string( $item['full_name'] ?? null )
			|| ! is_bool( $item['is_private'] ?? null )
		) {
			return null;
		}

		$full_name = trim( $item['full_name'] );

		try {
			$coordinates = BitbucketRepositoryCoordinates::from_full_name( $full_name );
			$workspace   = $coordinates->get_workspace();
		} catch ( InvalidArgumentException ) {
			return null;
		}

		if ( 0 !== strcasecmp( $expected_workspace, $workspace ) ) {
			return null;
		}

		if ( null !== $expected_full_name && 0 !== strcasecmp( $expected_full_name, $full_name ) ) {
			return null;
		}

		if ( null !== $expected_project ) {
			$project_key = is_array( $item['project'] ?? null ) ? ( $item['project']['key'] ?? null ) : null;
			if ( ! is_string( $project_key ) || '' === trim( $project_key ) || 0 !== strcasecmp( $expected_project, trim( $project_key ) ) ) {
				return null;
			}
		}

		if ( ! is_array( $item['mainbranch'] ?? null )
			|| ! is_string( $item['mainbranch']['name'] ?? null )
			|| '' === trim( $item['mainbranch']['name'] )
		) {
			if ( $require_default_branch ) {
				throw new RuntimeException( 'That Bitbucket repository has no default branch to deploy.', 422 );
			}

			return null;
		}

		try {
			return new RepositoryDescriptor(
				ProviderCode::parse( 'bb' ),
				$full_name,
				$coordinates->get_repository_slug(),
				trim( $item['uuid'] ),
				$item['is_private'],
				trim( $item['mainbranch']['name'] ),
				$credential_id
			);
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}

	private function validate_workspace( string $workspace ): string {
		$workspace = trim( $workspace );

		if ( ! BitbucketRepositoryCoordinates::is_workspace( $workspace ) ) {
			throw new RuntimeException( 'Enter a valid Bitbucket workspace.', 400 );
		}

		return $workspace;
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
			throw new OperationRefused( 'The Bitbucket repository operation is unavailable.' );
		}
	}

	private function path_credential( RepositoryReference $repository, string $workspace, string $repository_slug ): ?BitbucketCredential {
		if ( null === $repository->credential_id ) {
			if ( $repository->private ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_missing' ) );
			}
			return null;
		}
		try {
			$credential = $this->credentials->load( $repository->credential_id );
		} catch ( BitbucketCredentialException $exception ) {
			throw new ProviderRequestFailed( new ProviderFailure( $exception->is_store_unavailable() ? 'credential_store_unavailable' : 'credential_missing' ) );
		}
		if ( ( $repository->private || $credential->is_access_token() ) && ! $credential->allows_repository( $workspace, $repository_slug ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied' ) );
		}
		return $credential;
	}

	private function request_path_response( #[SensitiveParameter] string $url, #[SensitiveParameter] ?BitbucketCredential $credential ): BitbucketApiResponse {
		$this->assert_operation_allowed();
		try {
			return $this->api->get( $url, $credential );
		} catch ( BitbucketApiException $exception ) {
			$reason = match ( $exception->get_reason() ) {
				BitbucketApiException::BLOCKED_BY_SITE => 'blocked_by_site',
				BitbucketApiException::INVALID_RESPONSE, BitbucketApiException::INVALID_URL => 'response_invalid',
				default => 'transport_other',
			};
			throw new ProviderRequestFailed( new ProviderFailure( $reason ) );
		}
	}

	/** @return array<string, mixed> */
	private function decode_path_json( BitbucketApiResponse $response ): array {
		$failure = $response->to_provider_failure();
		if ( null !== $failure ) {
			throw new ProviderRequestFailed( $failure );
		}
		$decoded = 200 === $response->get_status()
			? json_decode( $response->get_body(), true, 512, JSON_BIGINT_AS_STRING )
			: null;
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}
		return $decoded;
	}

	private function assert_commit_identity(
		mixed $commit_record,
		string $commit,
		string $expected_full_name,
		?string $expected_repository_id,
		#[SensitiveParameter] ?BitbucketCredential $credential = null
	): void {
		$returned_hash = is_array( $commit_record ) ? ( $commit_record['hash'] ?? null ) : null;
		$repository    = is_array( $commit_record ) && is_array( $commit_record['repository'] ?? null ) ? $commit_record['repository'] : null;
		$returned_name = is_array( $repository ) ? ( $repository['full_name'] ?? null ) : null;
		$returned_uuid = is_array( $repository ) ? ( $repository['uuid'] ?? null ) : null;
		if ( ! is_string( $returned_hash ) || ! hash_equals( $commit, $returned_hash )
			|| ! is_string( $returned_name ) || 0 !== strcasecmp( $expected_full_name, $returned_name )
			|| ( null !== $expected_repository_id && ( ! is_string( $returned_uuid ) || '' === trim( $returned_uuid ) ) )
		) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}
		if ( null !== $expected_repository_id && ! hash_equals( $expected_repository_id, $returned_uuid ) ) {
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
}
