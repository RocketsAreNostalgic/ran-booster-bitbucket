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

	private const TOKEN_CONSTANT        = 'RAN_BOOSTER_BB_TOKEN';
	private const ALLOWED_CONSTANT_KEYS = array( 'workspace', 'email', 'token' );
	private const MIN_TOKEN_BYTES       = 16;
	private const MAX_TOKEN_BYTES       = 512;

	private StandardCredentialPolicy $policy;

	public function __construct() {
		$this->policy = new StandardCredentialPolicy(
			provider: ProviderCode::parse( 'bb' ),
			kinds: array( self::kind_metadata() ),
			host_validator: static function ( string $kind, #[SensitiveParameter] array $configuration ): array {
				unset( $kind );

				$workspace = $configuration['workspace'] ?? '';
				$email     = $configuration['email'] ?? '';

				if ( ! self::is_owner( $workspace ) ) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_CONFIGURATION,
						'Enter a valid Bitbucket workspace slug.'
					);
				}

				if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || str_contains( $email, ':' ) ) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_CONFIGURATION,
						'Enter a valid Atlassian account email address.'
					);
				}

				return array(
					'workspace' => $workspace,
					'email'     => $email,
				);
			},
			submission_validator: static function ( #[SensitiveParameter] array $metadata, #[SensitiveParameter] string $secret ): void {
				$kind = $metadata['kind'] ?? '';
				if ( 'api-token' !== $kind ) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH,
						'Bitbucket supports only Atlassian API tokens.'
					);
				}

				if ( 1 === preg_match( '/\A(?:gh[pousr]_|github_pat_)/', $secret ) ) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_SECRET_SHAPE,
						'This token looks like a GitHub token. Paste a Bitbucket Cloud API token instead.'
					);
				}

				if ( 1 === preg_match( '/\Agl(?:pat|dt|rt|cbt|ptt|soat)-/', $secret ) ) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_SECRET_SHAPE,
						'This token looks like a GitLab token. Paste a Bitbucket Cloud API token instead.'
					);
				}

				$length = strlen( $secret );
				if ( $length < self::MIN_TOKEN_BYTES
					|| $length > self::MAX_TOKEN_BYTES
					|| 1 !== preg_match( '/\A[\x21-\x7E]+\z/D', $secret )
				) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_SECRET_SHAPE,
						'Enter a Bitbucket Cloud API token containing 16 to 512 printable characters without spaces.'
					);
				}
			},
			constant_names: array( self::TOKEN_CONSTANT )
		);
	}

	public static function kind_metadata(): CredentialKindMetadata {
		return new CredentialKindMetadata(
			'api-token',
			'Bitbucket API token',
			'API token',
			'Paste the API token',
			array(
				new CredentialFieldMetadata(
					'workspace',
					'Workspace',
					'text',
					true,
					'workspace-slug',
					'The Bitbucket workspace that the token can access.'
				),
				new CredentialFieldMetadata(
					'email',
					'Atlassian account email',
					'email',
					true,
					'name@example.com',
					'The Atlassian account email used with the API token.'
				),
			)
		);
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
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_CONFIGURATION,
				'RAN_BOOSTER_BB_TOKEN must be an associative array containing workspace, email, and token.'
			);
		}

		if ( array() !== array_diff( array_keys( $value ), self::ALLOWED_CONSTANT_KEYS ) ) {
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_CONFIGURATION,
				'RAN_BOOSTER_BB_TOKEN contains unsupported fields.'
			);
		}

		$raw_token = $value['token'] ?? null;
		if ( ! is_string( $raw_token ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_token ) ) {
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_SECRET_SHAPE,
				'RAN_BOOSTER_BB_TOKEN requires a single-line API token string.'
			);
		}

		$token = trim( $raw_token, ' ' );
		if ( '' === $token ) {
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_SECRET_SHAPE,
				'RAN_BOOSTER_BB_TOKEN requires a non-empty API token string.'
			);
		}

		$normalized = $this->normalize_credential(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => 'api-token',
				'configuration' => array(
					'workspace' => $value['workspace'] ?? '',
					'email'     => $value['email'] ?? '',
				),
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

	public function validate_submitted_credential(
		#[SensitiveParameter] array $metadata,
		#[SensitiveParameter] string $secret
	): void {
		try {
			$this->policy->validate_submitted_credential( $metadata, $secret );
		} catch ( InvalidCredentialInput $exception ) {
			// Re-throw at this redacted boundary so Core frames carrying raw metadata cannot leak secrets or emails in traces.
			throw new InvalidCredentialInput( $exception->reason, $exception->getMessage() );
		}
	}

	private static function is_owner( string $owner ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9](?:[A-Za-z0-9_-]{0,62}[A-Za-z0-9])?\z/D', $owner );
	}
}
