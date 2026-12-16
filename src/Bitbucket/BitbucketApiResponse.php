<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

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
}
