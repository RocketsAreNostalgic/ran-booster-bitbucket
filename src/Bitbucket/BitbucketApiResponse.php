<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\ProviderFailure;

/**
 * Bounded Bitbucket Cloud API HTTP response with parsed typed rate-limit metadata.
 */
final readonly class BitbucketApiResponse {

	public function __construct(
		private int $status,
		private string $body,
		private ?int $retry_after = null,
		private ?int $rate_limit_reset_at = null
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

	/**
	 * Map a non-2xx Bitbucket HTTP status to Core's closed ProviderFailure vocabulary.
	 */
	public function to_provider_failure( string $not_found_reason = 'repository_not_found_or_no_access' ): ?ProviderFailure {
		if ( $this->status >= 200 && $this->status < 300 ) {
			return null;
		}

		if ( 429 === $this->status ) {
			return new ProviderFailure(
				'rate_limited',
				429,
				$this->retry_after,
				$this->rate_limit_reset_at
			);
		}

		$reason = match ( true ) {
			401 === $this->status => 'credential_rejected',
			403 === $this->status => 'permission_denied',
			404 === $this->status => $not_found_reason,
			$this->status >= 300 && $this->status < 400 => 'redirect_blocked',
			$this->status >= 400 && $this->status < 500 => 'http_4xx_other',
			$this->status >= 500 && $this->status <= 599 => 'http_5xx',
			default => 'response_invalid',
		};

		return new ProviderFailure(
			$reason,
			$this->status >= 100 && $this->status <= 599 ? $this->status : null
		);
	}
}
