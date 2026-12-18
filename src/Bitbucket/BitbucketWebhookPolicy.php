<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\Support\StandardWebhookPolicy;
use SensitiveParameter;

/**
 * Bitbucket Cloud webhook secret and signature-authorization policy backed by Core's StandardWebhookPolicy.
 */
final readonly class BitbucketWebhookPolicy implements ProviderWebhookPolicy {

	private StandardWebhookPolicy $policy;

	public function __construct() {
		$this->policy = new StandardWebhookPolicy(
			provider: ProviderCode::parse( 'bb' ),
			retained_headers: array( 'x-event-key', 'x-request-uuid', 'x-hub-signature' ),
			signature_header: 'x-hub-signature',
			is_valid_repository: static fn ( string $locator ): bool => self::is_repository( $locator ),
			is_valid_owner: static fn ( string $workspace ): bool => self::is_workspace( $workspace ),
			settings_url: static fn ( string $locator ): string => self::build_settings_url( $locator )
		);
	}

	public function get_provider(): ProviderCode {
		return $this->policy->get_provider();
	}

	public function get_retained_headers(): array {
		return $this->policy->get_retained_headers();
	}

	public function get_signature_header(): string {
		return $this->policy->get_signature_header();
	}

	public function normalize_webhook( array $metadata, #[SensitiveParameter] mixed $secret ): array {
		return $this->policy->normalize_webhook( $metadata, $secret );
	}

	public function get_constant_names(): array {
		return $this->policy->get_constant_names();
	}

	public function webhook_from_constants( #[SensitiveParameter] array $constants ): ?array {
		return $this->policy->webhook_from_constants( $constants );
	}

	public function authorize_webhook(
		SignedWebhookVerification $verification,
		string $repository_authority_id,
		string $repository
	): bool {
		return $this->policy->authorize_webhook( $verification, $repository_authority_id, $repository );
	}

	public function repository_target_matches( string $target, string $repository_locator ): bool {
		return $this->policy->repository_target_matches( $target, $repository_locator );
	}

	public function repository_webhook_settings_url( string $locator ): string {
		return self::build_settings_url( $locator );
	}

	private static function build_settings_url( string $locator ): string {
		$coordinates = BitbucketRepositoryCoordinates::from_full_name( $locator );

		return 'https://bitbucket.org/'
			. rawurlencode( $coordinates->get_workspace() )
			. '/'
			. rawurlencode( $coordinates->get_repository_slug() )
			. '/admin/webhooks';
	}

	private static function is_workspace( string $workspace ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9](?:[A-Za-z0-9_-]{0,62}[A-Za-z0-9])?\z/D', $workspace );
	}

	private static function is_repository( string $repository ): bool {
		try {
			BitbucketRepositoryCoordinates::from_full_name( $repository );
			return true;
		} catch ( InvalidArgumentException ) {
			return false;
		}
	}
}
