<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\Support\BoundedHttpClient;

/**
 * Bounded Bitbucket Cloud API HTTP response with parsed typed rate-limit and auth-challenge metadata.
 */
final readonly class BitbucketApiResponse {

	public function __construct(
		private int $status,
		private string $body,
		private ?int $retry_after = null,
		private ?int $rate_limit_reset_at = null,
		private ?int $rate_limit_remaining = null,
		private bool $credential_expired = false
	) {
	}

	public function get_status(): int {
		return $this->status;
	}

	public function get_body(): string {
		return $this->body;
	}

	public function get_retry_after(): ?int {
		return $this->retry_after;
	}

	public function get_rate_limit_reset_at(): ?int {
		return $this->rate_limit_reset_at;
	}

	public function get_rate_limit_remaining(): ?int {
		return $this->rate_limit_remaining;
	}

	public function is_rate_limited(): bool {
		return 429 === $this->status
			|| ( 403 === $this->status && ( 0 === $this->rate_limit_remaining || null !== $this->retry_after ) );
	}

	/**
	 * Map a non-2xx Bitbucket HTTP status to Core's closed ProviderFailure vocabulary via BoundedHttpClient.
	 */
	public function to_provider_failure(
		string $not_found_reason = 'repository_not_found_or_no_access',
		string $gone_reason = 'http_4xx_other'
	): ?ProviderFailure {
		if ( 401 === $this->status && $this->credential_expired ) {
			return new ProviderFailure( 'credential_expired', 401 );
		}

		if ( $this->is_rate_limited() ) {
			$secondary = ( 429 === $this->status && null !== $this->rate_limit_remaining && $this->rate_limit_remaining > 0 && null !== $this->retry_after )
				|| ( 403 === $this->status && 0 !== $this->rate_limit_remaining );

			return new ProviderFailure(
				$secondary ? 'rate_limited_secondary' : 'rate_limited',
				$this->status,
				$this->retry_after,
				$this->rate_limit_reset_at
			);
		}

		return BoundedHttpClient::classify_http_failure(
			$this->status,
			null,
			$not_found_reason,
			gone_reason: $gone_reason
		);
	}
}
