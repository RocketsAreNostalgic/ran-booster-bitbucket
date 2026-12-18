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

	private StandardCredentialPolicy $policy;

	public function __construct() {
		$this->policy = new StandardCredentialPolicy(
			provider: ProviderCode::parse( 'bb' ),
			kinds: array( self::kind_metadata() ),
			host_validator: static function ( string $kind, #[SensitiveParameter] array $configuration ): array {
				unset( $kind );

				$workspace = $configuration['workspace'] ?? '';
				$email     = $configuration['email'] ?? '';

				if ( ! self::is_owner( $workspace )
					|| false === filter_var( $email, FILTER_VALIDATE_EMAIL )
					|| str_contains( $email, ':' )
				) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe closed reason and copy verified by InvalidCredentialInput.
					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_CONFIGURATION,
						'Bitbucket credentials require a valid workspace and account email.'
					);
				}

				return array(
					'workspace' => $workspace,
					'email'     => $email,
				);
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe closed reason and copy verified by InvalidCredentialInput.
			throw new InvalidCredentialInput( $exception->reason, $exception->getMessage() );
		} catch ( RuntimeException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal validation message from StandardCredentialPolicy; never rendered unescaped.
			throw new RuntimeException( $exception->getMessage(), (int) $exception->getCode() );
		}
	}

	public function get_constant_names(): array {
		return $this->policy->get_constant_names();
	}

	public function credential_from_constants( #[SensitiveParameter] array $constants ): ?array {
		if ( ! array_key_exists( self::TOKEN_CONSTANT, $constants ) ) {
			return null;
		}

		$value = $constants[ self::TOKEN_CONSTANT ];
		if ( ! is_array( $value ) || array() === $value || array_is_list( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe closed reason and copy verified by InvalidCredentialInput.
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_CONFIGURATION,
				'RAN_BOOSTER_BB_TOKEN must be an associative array containing workspace, email, and token.'
			);
		}

		if ( array() !== array_diff( array_keys( $value ), self::ALLOWED_CONSTANT_KEYS ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe closed reason and copy verified by InvalidCredentialInput.
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_CONFIGURATION,
				'RAN_BOOSTER_BB_TOKEN contains unsupported fields.'
			);
		}

		return $this->normalize_credential(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => 'api-token',
				'configuration' => array(
					'workspace' => $value['workspace'] ?? '',
					'email'     => $value['email'] ?? '',
				),
			),
			$value['token'] ?? ''
		);
	}

	public function validate_submitted_credential(
		#[SensitiveParameter] array $metadata,
		#[SensitiveParameter] string $secret
	): void {
		$this->policy->validate_submitted_credential( $metadata, $secret );
	}

	private static function is_owner( string $owner ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9](?:[A-Za-z0-9_-]{0,62}[A-Za-z0-9])?\z/D', $owner );
	}
}
