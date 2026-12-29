<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBrowseMode;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\Support\PaginatedBrowser;
use RuntimeException;
use SensitiveParameter;

/**
 * Bitbucket Cloud repository browser and exact repository lookup backed by Core's PaginatedBrowser.
 */
final readonly class BitbucketRepositoryBrowser {

	private const API_BASE      = 'https://api.bitbucket.org/2.0/repositories/';
	private const PER_PAGE      = 100;
	private const LIST_FIELDS   = 'values.uuid,values.full_name,values.is_private,values.mainbranch.name,next';
	private const LOOKUP_FIELDS = 'uuid,full_name,is_private,mainbranch.name';

	private PaginatedBrowser $paginator;

	/** @param (callable(): bool)|null $operation_allowed Optional fresh host authorization check run around pagination. */
	public function __construct(
		private BitbucketCredentialLoader $credentials,
		private BitbucketApiClient $api,
		?callable $operation_allowed = null
	) {
		$this->paginator = new PaginatedBrowser( $operation_allowed );
	}

	public function browse( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		if ( RepositoryBrowseMode::PUBLIC_OWNER === $request->get_mode() ) {
			$workspace  = $this->validate_workspace( (string) $request->get_owner() );
			$credential = null;

			if ( null !== $request->get_credential_id() ) {
				$credential = $this->load_credential( $request->get_credential_id() );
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

			if ( ! $public_only && 0 !== strcasecmp( $workspace, $credential->get_workspace() ) ) {
				throw new RuntimeException( 'The selected Bitbucket credential belongs to another workspace.', 400 );
			}

			$resolved_credential_id = trim( $credential_id );
		}

		$url = self::API_BASE
			. rawurlencode( $workspace )
			. '/'
			. rawurlencode( $repository_slug )
			. '?'
			. http_build_query( array( 'fields' => self::LOOKUP_FIELDS ), '', '&', PHP_QUERY_RFC3986 );

		$response = $this->request(
			$url,
			$credential,
			'repository_not_found_or_no_access',
			$timeout,
			$response_size
		);
		$item     = json_decode( $response->get_body(), true, 512, JSON_BIGINT_AS_STRING );

		$repository = $this->descriptor_from_item( $item, $resolved_credential_id, $workspace, true, $coordinates->get_full_name() );

		if ( null === $repository || ! $coordinates->matches_full_name( $repository->locator ) ) {
			throw new RuntimeException( 'Bitbucket returned an invalid repository response.', 502 );
		}

		if ( $public_only && $repository->private ) {
			throw new RuntimeException( 'The selected Bitbucket repository is not public.', 400 );
		}

		return $repository;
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
		$first_url         = self::API_BASE
			. $encoded_workspace
			. '?'
			. http_build_query(
				array(
					'pagelen' => self::PER_PAGE,
					'fields'  => self::LIST_FIELDS,
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			);
		$seen_urls         = array();
		$seen_ids          = array();
		$seen_names        = array();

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
					$this->assert_collection_page_url( $url, $collection_path );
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

					$repository = $this->descriptor_from_item( $item, $credential_id, $workspace );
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

	private function assert_collection_page_url( #[SensitiveParameter] string $url, string $collection_path ): void {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ( $parts['path'] ?? null ) !== $collection_path ) {
			throw new RuntimeException( 'Bitbucket returned an invalid repository pagination response.', 422 );
		}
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
		?string $expected_full_name = null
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

		if ( 1 !== preg_match( '/\A[A-Za-z0-9](?:[A-Za-z0-9_-]{0,62}[A-Za-z0-9])?\z/D', $workspace ) ) {
			throw new RuntimeException( 'Enter a valid Bitbucket workspace.', 400 );
		}

		return $workspace;
	}
}
