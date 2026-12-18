<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\StaleDeployment;
use RAN\RepositoryProvider\Support\OperationRefused;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Resolves Bitbucket Cloud references to repository-bound immutable archive URLs.
 */
final readonly class BitbucketArchivePreparer {

	private const API_BASE                = 'https://api.bitbucket.org/2.0/repositories/';
	private const ARCHIVE_BASE            = 'https://bitbucket.org/';
	private const BRANCH_FIELDS           = 'name,target.hash,target.repository.uuid,target.repository.full_name';
	private const TAG_FIELDS              = 'name,target.hash,target.repository.uuid,target.repository.full_name';
	private const COMMIT_FIELDS           = 'hash,repository.uuid,repository.full_name';
	private const REPOSITORY_PROBE_FIELDS = 'uuid,full_name';

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;

	/** @param (callable(): bool)|null $operation_allowed Optional fresh host authorization check wired to archive preparation. */
	public function __construct(
		private BitbucketCredentialLoader $credentials,
		private BitbucketApiClient $api,
		?callable $operation_allowed = null
	) {
		$this->operation_allowed = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		$this->assert_operation_allowed();
		$repository = $request->repository;

		try {
			$coordinates = BitbucketRepositoryCoordinates::from_full_name( $repository->locator );
		} catch ( InvalidArgumentException ) {
			throw new RuntimeException( 'Enter a valid Bitbucket repository in workspace/repository form.', 400 );
		}

		$workspace       = $coordinates->get_workspace();
		$repository_slug = $coordinates->get_repository_slug();
		$full_name       = $coordinates->get_full_name();
		$credential      = $this->archive_credential( $repository, $workspace );
		$selected_commit = $request->selected_commit;

		if ( null !== $selected_commit ) {
			if ( 1 !== preg_match( '/\A[0-9a-f]{40}\z/D', $selected_commit ) ) {
				throw new RuntimeException( 'The provider does not support this selected commit identity.', 400 );
			}
			if ( null === $repository->provider_repository_id || '' === trim( $repository->provider_repository_id ) ) {
				throw new RuntimeException( 'Bitbucket selected-commit preparation requires a verified repository identity.', 400 );
			}
		}

		$request->progress?->progress( 'bb.resolving_revision' );
		if ( null !== $selected_commit ) {
			$commit = $this->verify_commit(
				$workspace,
				$repository_slug,
				$full_name,
				$repository->provider_repository_id,
				$selected_commit,
				$credential,
				true
			);
		} else {
			$commit = $this->immutable_commit(
				$workspace,
				$repository_slug,
				$full_name,
				$repository->provider_repository_id,
				$request->ref,
				$request->expected_branch,
				$credential
			);
		}
		$request->progress?->progress( 'bb.revision_verified' );
		$url = self::ARCHIVE_BASE
			. rawurlencode( $workspace )
			. '/'
			. rawurlencode( $repository_slug )
			. '/get/'
			. $commit
			. '.zip';

		$head_verifier   = null;
		$expected_branch = $request->expected_branch;
		if ( null !== $selected_commit ) {
			$head_verifier = function () use ( $workspace, $repository_slug, $full_name, $repository, $commit ): void {
				$this->assert_operation_allowed();
				$verification_credential = $this->archive_credential( $repository, $workspace );
				$verified                = $this->verify_commit(
					$workspace,
					$repository_slug,
					$full_name,
					$repository->provider_repository_id,
					$commit,
					$verification_credential,
					true
				);

				if ( ! hash_equals( $commit, $verified ) ) {
					throw new StaleDeployment( 'The provider did not resolve the selected commit exactly.', 409 );
				}
			};
		} elseif ( null !== $expected_branch ) {
			$head_verifier = function () use ( $workspace, $repository_slug, $full_name, $repository, $expected_branch, $commit ): void {
				$this->assert_operation_allowed();
				$verification_credential = $this->archive_credential( $repository, $workspace );

				$head = $this->resolve_branch(
					$workspace,
					$repository_slug,
					$full_name,
					$repository->provider_repository_id,
					$expected_branch,
					$verification_credential
				);

				if ( ! hash_equals( $commit, $head ) ) {
					throw new StaleDeployment( 'The Bitbucket deployment event is stale because the configured branch has moved.', 409 );
				}
			};
		}

		$authorizer = null === $credential
			? null
			: $credential->authorize( ... );

		return new AuthenticatedPreparedArchive( $url, $commit, $authorizer, $head_verifier, $this->operation_allowed );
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
			throw new OperationRefused( 'The Bitbucket archive operation is unavailable.' );
		}
	}

	private function archive_credential( RepositoryReference $repository, string $workspace ): ?BitbucketCredential {
		$credential_id = $repository->credential_id;
		if ( null === $credential_id ) {
			if ( ! $repository->private ) {
				return null;
			}

			throw new RuntimeException( 'A private Bitbucket repository requires an explicit credential.', 400 );
		}

		try {
			$credential = $this->credentials->load( $credential_id );
		} catch ( BitbucketCredentialException $exception ) {
			if ( $exception->is_store_unavailable() ) {
				throw new RuntimeException( 'The Bitbucket credential store is unavailable.', 503 );
			}

			throw new RuntimeException( 'The selected Bitbucket credential is unavailable or invalid.', 400 );
		}

		if ( $repository->private && 0 !== strcasecmp( $workspace, $credential->get_workspace() ) ) {
			throw new RuntimeException( 'The selected Bitbucket credential belongs to another workspace.', 400 );
		}

		return $credential;
	}

	private function immutable_commit(
		string $workspace,
		string $repository_slug,
		string $full_name,
		?string $provider_repository_id,
		string $ref,
		?string $expected_branch,
		#[SensitiveParameter] ?BitbucketCredential $credential
	): string {
		if ( null !== $expected_branch && 1 !== preg_match( '/\A[0-9a-f]{40}\z/iD', $ref ) ) {
			throw new RuntimeException( 'The Bitbucket deployment event does not contain a valid commit.', 400 );
		}

		if ( 1 === preg_match( '/\A[0-9a-f]{40}\z/iD', $ref ) ) {
			$commit = strtolower( $ref );

			if ( null !== $expected_branch ) {
				$head = $this->resolve_branch(
					$workspace,
					$repository_slug,
					$full_name,
					$provider_repository_id,
					$expected_branch,
					$credential
				);

				if ( ! hash_equals( $commit, $head ) ) {
					throw new StaleDeployment( 'The Bitbucket deployment event is stale because the configured branch has moved.', 409 );
				}

				return $commit;
			}

			return $this->verify_commit(
				$workspace,
				$repository_slug,
				$full_name,
				$provider_repository_id,
				$commit,
				$credential
			);
		}

		try {
			return $this->resolve_branch(
				$workspace,
				$repository_slug,
				$full_name,
				$provider_repository_id,
				$ref,
				$credential,
				false
			);
		} catch ( RuntimeException $exception ) {
			if ( 404 !== $exception->getCode() ) {
				throw $exception;
			}
		}

		try {
			return $this->resolve_tag(
				$workspace,
				$repository_slug,
				$full_name,
				$provider_repository_id,
				$ref,
				$credential
			);
		} catch ( RuntimeException $exception ) {
			if ( 404 !== $exception->getCode() ) {
				throw $exception;
			}

			$this->fail_missing_branch(
				$workspace,
				$repository_slug,
				$full_name,
				$provider_repository_id,
				$credential
			);
		}
	}

	private function resolve_tag(
		string $workspace,
		string $repository_slug,
		string $full_name,
		?string $provider_repository_id,
		string $ref,
		#[SensitiveParameter] ?BitbucketCredential $credential
	): string {
		$tag = $this->validate_ref( $ref );
		$url = self::API_BASE
			. rawurlencode( $workspace )
			. '/'
			. rawurlencode( $repository_slug )
			. '/refs/tags/'
			. implode( '/', array_map( 'rawurlencode', explode( '/', $tag ) ) )
			. '?'
			. http_build_query( array( 'fields' => self::TAG_FIELDS ), '', '&', PHP_QUERY_RFC3986 );

		$data = $this->request_json( $url, $credential, 'tag' );

		return $this->resolved_named_ref( $data, $tag, $full_name, $provider_repository_id, 'tag' );
	}

	private function resolve_branch(
		string $workspace,
		string $repository_slug,
		string $full_name,
		?string $provider_repository_id,
		string $ref,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		bool $probe_on_not_found = true
	): string {
		$branch = $this->validate_branch( $ref );
		$url    = self::API_BASE
			. rawurlencode( $workspace )
			. '/'
			. rawurlencode( $repository_slug )
			. '/refs/branches/'
			. implode( '/', array_map( 'rawurlencode', explode( '/', $branch ) ) )
			. '?'
			. http_build_query( array( 'fields' => self::BRANCH_FIELDS ), '', '&', PHP_QUERY_RFC3986 );

		try {
			$data = $this->request_json( $url, $credential, 'branch' );
		} catch ( RuntimeException $exception ) {
			if ( $probe_on_not_found && 404 === $exception->getCode() ) {
				$this->fail_missing_branch(
					$workspace,
					$repository_slug,
					$full_name,
					$provider_repository_id,
					$credential
				);
			}

			throw $exception;
		}

		return $this->resolved_named_ref( $data, $branch, $full_name, $provider_repository_id, 'branch' );
	}

	/** @param array<string, mixed> $data */
	private function resolved_named_ref(
		array $data,
		string $name,
		string $full_name,
		?string $provider_repository_id,
		string $kind
	): string {
		$hash                = is_array( $data['target'] ?? null )
			? $data['target']['hash'] ?? null
			: null;
		$returned_repository = is_array( $data['target'] ?? null )
			&& is_array( $data['target']['repository'] ?? null )
			? $data['target']['repository']
			: null;

		if ( ! is_string( $data['name'] ?? null )
			|| ! hash_equals( $name, $data['name'] )
			|| ! is_string( $hash )
			|| 1 !== preg_match( '/\A[0-9a-f]{40}\z/iD', $hash )
		) {
			$this->throw_invalid_response( $kind );
		}

		$this->assert_repository_identity(
			$returned_repository,
			$full_name,
			$provider_repository_id,
			$kind
		);

		return strtolower( $hash );
	}

	private function verify_commit(
		string $workspace,
		string $repository_slug,
		string $full_name,
		?string $provider_repository_id,
		string $commit,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		bool $probe_missing = false
	): string {
		$url = self::API_BASE
			. rawurlencode( $workspace )
			. '/'
			. rawurlencode( $repository_slug )
			. '/commit/'
			. $commit
			. '?'
			. http_build_query( array( 'fields' => self::COMMIT_FIELDS ), '', '&', PHP_QUERY_RFC3986 );

		try {
			$data = $this->request_json( $url, $credential, 'commit' );
		} catch ( ProviderRequestFailed $exception ) {
			if ( $probe_missing && 404 === $exception->failure->http_status ) {
				$this->fail_missing_branch(
					$workspace,
					$repository_slug,
					$full_name,
					$provider_repository_id,
					$credential
				);
			}

			throw $exception;
		}

		if ( ! is_string( $data['hash'] ?? null ) || ! hash_equals( $commit, $data['hash'] ) ) {
			throw new RuntimeException( 'Bitbucket returned an invalid commit-verification response.', 502 );
		}

		$this->assert_repository_identity(
			$data['repository'] ?? null,
			$full_name,
			$provider_repository_id,
			'commit'
		);

		return $commit;
	}

	/** @return array<string, mixed> */
	private function request_json(
		string $url,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		string $kind
	): array {
		try {
			$response = $this->api->get( $url, $credential );
		} catch ( BitbucketApiException $exception ) {
			if ( BitbucketApiException::INVALID_URL === $exception->get_reason() ) {
				throw new RuntimeException( 'The Bitbucket API request URL is not allowed.', 500 );
			}

			if ( BitbucketApiException::BLOCKED_BY_SITE === $exception->get_reason() ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'blocked_by_site' ) );
			}

			if ( BitbucketApiException::TRANSPORT_ERROR === $exception->get_reason() ) {
				throw new RuntimeException( 'Bitbucket could not resolve the requested revision.', 502 );
			}

			$this->throw_invalid_response( $kind );
		}

		$failure = $response->to_provider_failure();
		if ( null !== $failure ) {
			throw new ProviderRequestFailed( $failure );
		}

		$data = json_decode( $response->get_body(), true, 512, JSON_BIGINT_AS_STRING );

		if ( ! is_array( $data ) ) {
			$this->throw_invalid_response( $kind );
		}

		return $data;
	}

	private function fail_missing_branch(
		string $workspace,
		string $repository_slug,
		string $full_name,
		?string $provider_repository_id,
		#[SensitiveParameter] ?BitbucketCredential $credential
	): never {
		$url = self::API_BASE
			. rawurlencode( $workspace )
			. '/'
			. rawurlencode( $repository_slug )
			. '?'
			. http_build_query( array( 'fields' => self::REPOSITORY_PROBE_FIELDS ), '', '&', PHP_QUERY_RFC3986 );

		$data = $this->request_json( $url, $credential, 'repository' );
		$this->assert_repository_identity( $data, $full_name, $provider_repository_id, 'repository' );

		throw new ProviderRequestFailed( new ProviderFailure( 'ref_not_found', 404 ) );
	}

	private function assert_repository_identity(
		mixed $repository,
		string $full_name,
		?string $provider_repository_id,
		string $kind
	): void {
		$returned_full_name = is_array( $repository ) ? $repository['full_name'] ?? null : null;
		$returned_uuid      = is_array( $repository ) ? $repository['uuid'] ?? null : null;

		if ( ! is_string( $returned_full_name )
			|| 0 !== strcasecmp( $full_name, $returned_full_name )
		) {
			$this->throw_invalid_response( $kind );
		}

		if ( null !== $provider_repository_id ) {
			if ( ! is_string( $returned_uuid ) || '' === trim( $returned_uuid ) ) {
				$this->throw_invalid_response( $kind );
			}

			if ( ! hash_equals( $provider_repository_id, $returned_uuid ) ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'repository_identity_changed' ) );
			}
		}
	}

	private function throw_invalid_response( string $kind ): never {
		if ( 'commit' === $kind ) {
			throw new RuntimeException( 'Bitbucket returned an invalid commit-verification response.', 502 );
		}

		throw new RuntimeException( 'Bitbucket returned an invalid ' . $kind . '-resolution response.', 502 );
	}

	private function validate_branch( string $branch ): string {
		if ( ! GitReferenceSyntax::is_valid_named_reference( $branch ) ) {
			throw new RuntimeException( 'Enter a valid Bitbucket repository branch.', 400 );
		}

		return $branch;
	}

	private function validate_ref( string $ref ): string {
		try {
			return $this->validate_branch( $ref );
		} catch ( RuntimeException ) {
			throw new RuntimeException( 'Enter a valid Bitbucket repository branch, tag or commit.', 400 );
		}
	}
}
