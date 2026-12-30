<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use LogicException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Redacted Bitbucket Cloud credential value object supporting Basic user API tokens and Bearer resource-scoped access tokens.
 */
final readonly class BitbucketCredential {

	private function __construct(
		private string $kind,
		private string $workspace,
		#[SensitiveParameter] private ?SensitiveParameterValue $email,
		#[SensitiveParameter] private SensitiveParameterValue $token,
		private ?string $project = null,
		private ?string $repository = null
	) {
	}

	/**
	 * Build a validated Bitbucket credential from decrypted store material.
	 *
	 * @throws BitbucketCredentialException When credential material or scope fields are invalid.
	 */
	public static function from_material(
		mixed $workspace,
		#[SensitiveParameter] mixed $email,
		#[SensitiveParameter] mixed $token,
		mixed $kind = BitbucketCredentialPolicy::KIND_API_TOKEN,
		mixed $project = null,
		mixed $repository = null
	): self {
		if ( ! is_string( $kind )
			|| ! in_array( $kind, BitbucketCredentialPolicy::CREDENTIAL_KINDS, true )
			|| ! BitbucketRepositoryCoordinates::is_workspace( $workspace )
			|| ! is_string( $token )
			|| '' === trim( $token )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $token )
		) {
			throw BitbucketCredentialException::not_usable();
		}

		/** @var string $workspace */
		if ( BitbucketCredentialPolicy::KIND_API_TOKEN === $kind ) {
			if ( ! is_string( $email ) || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || 1 === preg_match( '/[:\x00-\x1F\x7F]/', $email ) || null !== $project || null !== $repository ) {
				throw BitbucketCredentialException::not_usable();
			}
			return new self( $kind, $workspace, new SensitiveParameterValue( $email ), new SensitiveParameterValue( $token ) );
		}

		$valid_scope = null === $email && 1 !== preg_match( '/[\x00-\x20\x7F]/', $token ) && match ( $kind ) {
			BitbucketCredentialPolicy::KIND_PROJECT_ACCESS_TOKEN    => BitbucketRepositoryCoordinates::is_project_key( $project ) && null === $repository,
			BitbucketCredentialPolicy::KIND_REPOSITORY_ACCESS_TOKEN => BitbucketRepositoryCoordinates::is_repository_slug( $repository ) && null === $project,
			default                                                 => null === $project && null === $repository,
		};
		if ( ! $valid_scope ) {
			throw BitbucketCredentialException::not_usable();
		}

		/** @var ?string $project */
		/** @var ?string $repository */
		return new self( $kind, $workspace, null, new SensitiveParameterValue( $token ), $project, $repository );
	}

	public function get_kind(): string {
		return $this->kind;
	}

	public function get_workspace(): string {
		return $this->workspace;
	}

	public function get_project(): ?string {
		return $this->project;
	}

	public function get_repository(): ?string {
		return $this->repository;
	}

	public function is_access_token(): bool {
		return BitbucketCredentialPolicy::is_access_token_kind( $this->kind );
	}

	public function allows_repository( string $workspace, string $repository_slug ): bool {
		return 0 === strcasecmp( $this->workspace, $workspace )
			&& ( null === $this->repository || 0 === strcasecmp( $this->repository, $repository_slug ) );
	}

	public function allows_project( ?string $project_key ): bool {
		return null === $this->project
			|| ( is_string( $project_key ) && '' !== trim( $project_key ) && 0 === strcasecmp( $this->project, trim( $project_key ) ) );
	}

	/**
	 * @param array<string, mixed> $arguments WordPress HTTP request arguments.
	 * @return array<string, mixed>
	 * @throws BitbucketCredentialException When request headers or secret material are unusable.
	 */
	public function authorize( #[SensitiveParameter] array $arguments ): array {
		$headers = $arguments['headers'] ?? array();
		$token   = $this->token->getValue();
		if ( ! is_array( $headers ) || ! is_string( $token ) ) {
			throw BitbucketCredentialException::not_usable();
		}

		if ( $this->is_access_token() ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		} else {
			$email = $this->email?->getValue();
			if ( ! is_string( $email ) ) {
				throw BitbucketCredentialException::not_usable();
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Bitbucket API tokens use HTTP Basic authentication.
			$headers['Authorization'] = 'Basic ' . base64_encode( $email . ':' . $token );
		}

		$arguments['headers'] = $headers;
		return $arguments;
	}

	/** @return array{kind: string, workspace: string, project?: string, repository?: string} */
	public function __debugInfo(): array {
		return array_filter(
			array(
				'kind'       => $this->kind,
				'workspace'  => $this->workspace,
				'project'    => $this->project,
				'repository' => $this->repository,
			),
			static fn ( ?string $value ): bool => null !== $value
		);
	}

	/** @return array<string, mixed> */
	public function __serialize(): array {
		throw new LogicException( 'Bitbucket credentials cannot be serialized.' );
	}

	/** @param array<string, mixed> $data */
	public function __unserialize( #[SensitiveParameter] array $data ): void {
		unset( $data );

		throw new LogicException( 'Bitbucket credentials cannot be unserialized.' );
	}

	public function __clone(): void {
		throw new LogicException( 'Bitbucket credentials cannot be cloned.' );
	}
}
