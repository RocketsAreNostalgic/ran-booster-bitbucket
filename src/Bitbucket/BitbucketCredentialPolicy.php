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

	private const WORKSPACE_CONSTANT = 'RAN_BOOSTER_BITBUCKET_WORKSPACE';
	private const EMAIL_CONSTANT     = 'RAN_BOOSTER_BITBUCKET_EMAIL';
	private const TOKEN_CONSTANT     = 'RAN_BOOSTER_BITBUCKET_TOKEN';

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
			constant_names: array( self::WORKSPACE_CONSTANT, self::EMAIL_CONSTANT, self::TOKEN_CONSTANT )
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
		$workspace = $constants[ self::WORKSPACE_CONSTANT ] ?? '';
		$email     = $constants[ self::EMAIL_CONSTANT ] ?? '';
		$token     = $constants[ self::TOKEN_CONSTANT ] ?? '';
		$values    = array_filter(
			array( $workspace, $email, $token ),
			static fn ( mixed $value ): bool => is_string( $value ) && '' !== trim( $value )
		);

		if ( array() === $values ) {
			return null;
		}

		if ( 3 !== count( $values ) ) {
			throw new RuntimeException( 'Bitbucket deployment constants require workspace, email, and API token together.' );
		}

		return $this->normalize_credential(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => 'api-token',
				'configuration' => array(
					'workspace' => $workspace,
					'email'     => $email,
				),
			),
			$token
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
