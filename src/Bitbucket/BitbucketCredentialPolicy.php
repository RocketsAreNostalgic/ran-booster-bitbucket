<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RuntimeException;
use SensitiveParameter;

/**
 * Bitbucket Cloud credential validation and constant-loading policy backed by Core's StandardCredentialPolicy.
 */
final readonly class BitbucketCredentialPolicy implements ProviderCredentialPolicy {

	public const KIND_API_TOKEN               = 'api-token';
	public const KIND_WORKSPACE_ACCESS_TOKEN  = 'workspace-access-token';
	public const KIND_PROJECT_ACCESS_TOKEN    = 'project-access-token';
	public const KIND_REPOSITORY_ACCESS_TOKEN = 'repository-access-token';
	public const ACCESS_TOKEN_KINDS           = array( self::KIND_WORKSPACE_ACCESS_TOKEN, self::KIND_PROJECT_ACCESS_TOKEN, self::KIND_REPOSITORY_ACCESS_TOKEN );
	public const CREDENTIAL_KINDS             = array( self::KIND_API_TOKEN, self::KIND_WORKSPACE_ACCESS_TOKEN, self::KIND_PROJECT_ACCESS_TOKEN, self::KIND_REPOSITORY_ACCESS_TOKEN );

	private const TOKEN_CONSTANT  = 'RAN_BOOSTER_BB_TOKEN';
	private const MIN_TOKEN_BYTES = 16;
	private const MAX_TOKEN_BYTES = 512;

	private StandardCredentialPolicy $policy;

	public function __construct() {
		$this->policy = new StandardCredentialPolicy(
			provider: ProviderCode::parse( 'bb' ),
			kinds: self::credential_kinds(),
			host_validator: static function ( string $kind, #[SensitiveParameter] array $configuration ): array {
				$workspace = $configuration['workspace'] ?? '';
				if ( ! BitbucketRepositoryCoordinates::is_workspace( $workspace ) ) {
					throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid Bitbucket workspace slug.' );
				}

				if ( self::KIND_API_TOKEN === $kind ) {
					$email = $configuration['email'] ?? '';
					if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || str_contains( $email, ':' ) ) {
						throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid Atlassian account email address.' );
					}
					return array(
						'workspace' => $workspace,
						'email'     => $email,
					);
				}

				if ( self::KIND_PROJECT_ACCESS_TOKEN === $kind ) {
					$project = $configuration['project'] ?? '';
					if ( ! BitbucketRepositoryCoordinates::is_project_key( $project ) ) {
						throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid Bitbucket project key.' );
					}
					return array(
						'workspace' => $workspace,
						'project'   => $project,
					);
				}

				if ( self::KIND_REPOSITORY_ACCESS_TOKEN === $kind ) {
					$repository = $configuration['repository'] ?? '';
					if ( ! BitbucketRepositoryCoordinates::is_repository_slug( $repository ) ) {
						throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid Bitbucket repository slug.' );
					}
					return array(
						'workspace'  => $workspace,
						'repository' => $repository,
					);
				}

				return array( 'workspace' => $workspace );
			},
			submission_validator: static function ( #[SensitiveParameter] array $metadata, #[SensitiveParameter] string $secret ): void {
				$kind = $metadata['kind'] ?? '';
				if ( ! is_string( $kind ) || ! in_array( $kind, self::CREDENTIAL_KINDS, true ) ) {
					throw new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'Bitbucket supports only Atlassian API tokens and Bitbucket access tokens.' );
				}

				$is_access_token = self::is_access_token_kind( $kind );
				if ( ! $is_access_token && str_starts_with( $secret, 'ATCTT3' ) ) {
					throw new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'This token looks like a Bitbucket access token. Choose a workspace, project or repository access token instead.' );
				}
				if ( $is_access_token && str_starts_with( $secret, 'ATATT3' ) ) {
					throw new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'This token looks like an Atlassian API token. Choose Bitbucket API token instead.' );
				}

				$token_label = $is_access_token ? 'Bitbucket Cloud access token' : 'Bitbucket Cloud API token';
				if ( 1 === preg_match( '/\A(?:gh[pousr]_|github_pat_)/', $secret ) ) {
					throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, 'This token looks like a GitHub token. Paste a ' . $token_label . ' instead.' );
				}
				if ( 1 === preg_match( '/\Agl(?:pat|dt|rt|cbt|ptt|soat)-/', $secret ) ) {
					throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, 'This token looks like a GitLab token. Paste a ' . $token_label . ' instead.' );
				}

				$length = strlen( $secret );
				if ( $length < self::MIN_TOKEN_BYTES || $length > self::MAX_TOKEN_BYTES || 1 !== preg_match( '/\A[\x21-\x7E]+\z/D', $secret ) ) {
					throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, 'Enter a ' . $token_label . ' containing 16 to 512 printable characters without spaces.' );
				}
			},
			constant_names: array( self::TOKEN_CONSTANT )
		);
	}

	/** @return list<CredentialKindMetadata> */
	public static function credential_kinds(): array {
		return array(
			new CredentialKindMetadata(
				self::KIND_API_TOKEN,
				'Bitbucket API token',
				'API token',
				'Paste the API token',
				array(
					new CredentialFieldMetadata( 'workspace', 'Workspace', 'text', true, 'workspace-slug', 'The Bitbucket workspace that the token can access.', false ),
					new CredentialFieldMetadata( 'email', 'Atlassian account email', 'email', true, 'name@example.com', 'The Atlassian account email used with the API token.', false ),
				),
				'API token'
			),
			new CredentialKindMetadata(
				self::KIND_WORKSPACE_ACCESS_TOKEN,
				'Bitbucket workspace access token',
				'Workspace access token',
				'Paste the workspace access token',
				array( new CredentialFieldMetadata( 'workspace', 'Workspace', 'text', true, 'workspace-slug', 'The Bitbucket workspace that the access token belongs to.', false ) ),
				'Workspace access token'
			),
			new CredentialKindMetadata(
				self::KIND_PROJECT_ACCESS_TOKEN,
				'Bitbucket project access token',
				'Project access token',
				'Paste the project access token',
				array(
					new CredentialFieldMetadata( 'workspace', 'Workspace', 'text', true, 'workspace-slug', 'The Bitbucket workspace that owns the project.', false ),
					new CredentialFieldMetadata( 'project', 'Project key', 'text', true, 'PROJ', 'The Bitbucket project key that the access token belongs to.', false ),
				),
				'Project access token'
			),
			new CredentialKindMetadata(
				self::KIND_REPOSITORY_ACCESS_TOKEN,
				'Bitbucket repository access token',
				'Repository access token',
				'Paste the repository access token',
				array(
					new CredentialFieldMetadata( 'workspace', 'Workspace', 'text', true, 'workspace-slug', 'The Bitbucket workspace that owns the repository.', false ),
					new CredentialFieldMetadata( 'repository', 'Repository slug', 'text', true, 'repository-slug', 'The Bitbucket repository slug that the access token belongs to.', false ),
				),
				'Repository access token'
			),
		);
	}

	public static function is_access_token_kind( string $kind ): bool {
		return in_array( $kind, self::ACCESS_TOKEN_KINDS, true );
	}

	public function get_provider(): ProviderCode {
		return $this->policy->get_provider();
	}

	public function normalize_credential( #[SensitiveParameter] array $metadata, #[SensitiveParameter] mixed $secret ): array {
		try {
			return $this->policy->normalize_credential( $metadata, $secret );
		} catch ( InvalidCredentialInput $exception ) {
			// Re-throw at this redacted boundary so Core frames carrying raw metadata cannot leak email addresses in traces.
			throw new InvalidCredentialInput( $exception->reason, $exception->getMessage() );
		} catch ( RuntimeException $exception ) {
			throw new RuntimeException( $exception->getMessage(), (int) $exception->getCode() );
		}
	}

	public function get_constant_names(): array {
		return $this->policy->get_constant_names();
	}

	public function credential_from_constants( #[SensitiveParameter] array $constants ): ?array {
		$value = $constants[ self::TOKEN_CONSTANT ] ?? null;
		if ( null === $value ) {
			return null;
		}
		if ( ! is_array( $value ) || array() === $value || array_is_list( $value ) ) {
			throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'RAN_BOOSTER_BB_TOKEN must be an associative array containing workspace, token, and required scope fields.' );
		}

		$raw_kind = $value['kind'] ?? self::KIND_API_TOKEN;
		if ( ! is_string( $raw_kind ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_kind ) ) {
			throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'RAN_BOOSTER_BB_TOKEN requires a valid credential kind string.' );
		}
		$kind = trim( $raw_kind, ' ' );
		if ( ! in_array( $kind, self::CREDENTIAL_KINDS, true ) ) {
			throw new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'Bitbucket supports only Atlassian API tokens and Bitbucket access tokens.' );
		}

		$scope_keys = match ( $kind ) {
			self::KIND_WORKSPACE_ACCESS_TOKEN  => array( 'workspace' ),
			self::KIND_PROJECT_ACCESS_TOKEN    => array( 'workspace', 'project' ),
			self::KIND_REPOSITORY_ACCESS_TOKEN => array( 'workspace', 'repository' ),
			default                            => array( 'workspace', 'email' ),
		};
		if ( array() !== array_diff( array_keys( $value ), array_merge( array( 'kind', 'token' ), $scope_keys ) ) ) {
			throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'RAN_BOOSTER_BB_TOKEN contains unsupported fields.' );
		}

		$raw_token = $value['token'] ?? null;
		if ( ! is_string( $raw_token ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_token ) ) {
			throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, 'RAN_BOOSTER_BB_TOKEN requires a single-line token string.' );
		}
		$token = trim( $raw_token, ' ' );
		if ( '' === $token ) {
			throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, 'RAN_BOOSTER_BB_TOKEN requires a non-empty token string.' );
		}

		$configuration = array();
		foreach ( $scope_keys as $key ) {
			$configuration[ $key ] = $value[ $key ] ?? '';
		}
		$normalized = $this->normalize_credential(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => $kind,
				'configuration' => $configuration,
			),
			$token
		);
		$this->validate_submitted_credential(
			array(
				'label'         => $normalized['label'],
				'kind'          => $normalized['kind'],
				'configuration' => $normalized['configuration'],
			),
			$normalized['secret']
		);

		return $normalized;
	}

	public function validate_submitted_credential( #[SensitiveParameter] array $metadata, #[SensitiveParameter] string $secret ): void {
		try {
			$this->policy->validate_submitted_credential( $metadata, $secret );
		} catch ( InvalidCredentialInput $exception ) {
			// Re-throw at this redacted boundary so Core frames carrying raw metadata cannot leak secrets or emails in traces.
			throw new InvalidCredentialInput( $exception->reason, $exception->getMessage() );
		}
	}
}
