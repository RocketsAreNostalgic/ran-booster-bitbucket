<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use InvalidArgumentException;
use JsonException;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\RepositoryProvider\WebhookRequest;
use Throwable;

/**
 * Bitbucket Cloud inbound webhook normalizer and site-wide readiness diagnostic.
 */
final readonly class BitbucketWebhookNormalizer implements WebhookNormalizer {

	private const MAX_HEADER_BYTES = 128;
	private const MAX_UUID_BYTES   = 191;

	private BitbucketWebhookPolicy $policy;

	public function __construct(
		private AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence
	) {
		$this->policy = new BitbucketWebhookPolicy();
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return $this->policy;
	}

	public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
		try {
			if ( ! $this->delivery_evidence->has_webhook_profile() ) {
				return new ProviderDiagnosticResult(
					ProviderDiagnosticResult::NOT_CONFIGURED,
					'bb.webhook.not_configured',
					'No Bitbucket webhook secret is configured.',
					'Save a Bitbucket webhook secret before sending a provider test delivery.'
				);
			}
		} catch ( Throwable $failure ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'bb.webhook.configuration_unavailable',
				'Bitbucket webhook configuration could not be read.',
				'Check the credential sidecar and save the Bitbucket webhook configuration again.',
				$failure
			);
		}

		try {
			$delivery = $this->delivery_evidence->latest_authenticated_delivery();
		} catch ( Throwable $failure ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'bb.webhook.delivery_evidence_unavailable',
				'Bitbucket authenticated delivery evidence could not be read.',
				'Check Booster Activity and send another Bitbucket test delivery.',
				$failure
			);
		}

		if ( null === $delivery ) {
			return $this->unverified_delivery_result();
		}

		if ( ! $delivery->matched_managed_package ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'bb.webhook.delivery_unmatched',
				sprintf(
					'Booster authenticated a Bitbucket delivery at %s UTC, but it did not match a managed package.',
					$delivery->received_at
				),
				'Confirm the repository identity and managed package configuration, then send another Bitbucket delivery.'
			);
		}

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::PASSED,
			'bb.webhook.delivery_verified',
			sprintf(
				'Booster authenticated a Bitbucket delivery at %s UTC that matched a managed package.',
				$delivery->received_at
			),
			'No remediation is required.'
		);
	}

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		if ( ! $request->get_provider()->equals( ProviderCode::parse( 'bb' ) ) ) {
			throw new WebhookRejected( 400, 'Webhook provider does not match Bitbucket.', 'invalid_request' );
		}

		$body = $request->get_body();

		$event_key = $this->event_key( $request );
		if ( 'repo:push' !== $event_key ) {
			$request->require_verification();
			return WebhookEnvelope::ignored( 'ignored_type' );
		}

		$delivery_id  = $this->delivery_id( $request );
		$verification = $request->require_verification();
		$payload      = $this->decode_push_payload( $body );
		$repository   = $this->push_repository( $payload );

		if ( ! $this->policy->authorize_webhook( $verification, $repository['id'], $repository['coordinates']->get_full_name() ) ) {
			throw new WebhookRejected( 401, 'Webhook authentication failed.', 'scope_mismatch' );
		}

		return $this->push_envelope(
			$payload['push']['changes'],
			$repository['coordinates']->get_full_name(),
			$repository['id'],
			$delivery_id
		);
	}

	private function unverified_delivery_result(): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::WARNING,
			'bb.webhook.delivery_unverified',
			'A Bitbucket webhook secret is configured, but that does not prove the remote hook or a matching delivery.',
			'Send a Bitbucket test delivery, then compare Request History with the Provider request ID in Booster Activity.'
		);
	}

	private function event_key( WebhookRequest $request ): string {
		$event_key = $this->bounded_header( $request->get_raw_header_values( 'x-event-key' ) );

		if ( null === $event_key ) {
			throw new WebhookRejected( 400, 'Bitbucket event key is required.', 'invalid_request' );
		}

		return $event_key;
	}

	private function delivery_id( WebhookRequest $request ): string {
		$delivery_id = $this->bounded_header( $request->get_raw_header_values( 'x-request-uuid' ) );

		if ( null === $delivery_id ) {
			throw new WebhookRejected( 400, 'Bitbucket request identifier is required.', 'invalid_request' );
		}

		return $delivery_id;
	}

	/** @param list<string> $values */
	private function bounded_header( array $values ): ?string {
		if ( 1 !== count( $values ) ) {
			return null;
		}

		$value = trim( $values[0] );

		return 1 === preg_match( '/\A[^\x00-\x20\x7F]{1,' . self::MAX_HEADER_BYTES . '}\z/', $value )
			? $value
			: null;
	}

	/** @return array<string, mixed> */
	private function decode_push_payload( string $body ): array {
		try {
			$payload = json_decode( $body, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw new WebhookRejected( 400, 'Bitbucket push payload must be valid JSON.', 'payload_invalid' );
		}

		if ( ! is_array( $payload ) ) {
			throw new WebhookRejected( 400, 'Bitbucket push payload must be a JSON object.', 'payload_invalid' );
		}

		return $payload;
	}

	/**
	 * @param array<string, mixed> $payload Decoded Bitbucket push payload.
	 * @return array{coordinates: BitbucketRepositoryCoordinates, id: string}
	 */
	private function push_repository( array $payload ): array {
		if ( ! is_array( $payload['repository'] ?? null )
			|| ! is_string( $payload['repository']['full_name'] ?? null )
			|| ! is_string( $payload['repository']['uuid'] ?? null )
		) {
			throw new WebhookRejected( 400, 'Bitbucket push payload is missing repository metadata.', 'payload_invalid' );
		}

		if ( ! is_array( $payload['push'] ?? null )
			|| ! is_array( $payload['push']['changes'] ?? null )
			|| ! array_is_list( $payload['push']['changes'] )
			|| array() === $payload['push']['changes']
		) {
			throw new WebhookRejected( 400, 'Bitbucket push payload is missing push changes.', 'payload_invalid' );
		}

		try {
			$coordinates = BitbucketRepositoryCoordinates::from_full_name( $payload['repository']['full_name'] );
		} catch ( InvalidArgumentException ) {
			throw new WebhookRejected( 400, 'Bitbucket push repository name is invalid.', 'payload_invalid' );
		}

		$repository_id = trim( $payload['repository']['uuid'] );
		if ( '' === $repository_id
			|| strlen( $repository_id ) > self::MAX_UUID_BYTES
			|| 1 === preg_match( '/[\x00-\x20\x7F]/', $repository_id )
		) {
			throw new WebhookRejected( 400, 'Bitbucket push repository identifier is invalid.', 'payload_invalid' );
		}

		return array(
			'coordinates' => $coordinates,
			'id'          => $repository_id,
		);
	}

	/**
	 * @param list<mixed> $changes Bitbucket reference changes.
	 */
	private function push_envelope(
		array $changes,
		string $repository,
		string $repository_id,
		string $delivery_id
	): WebhookEnvelope {
		if ( count( $changes ) > 32 ) {
			throw new WebhookRejected( 400, 'Bitbucket push payload contains too many changes.', 'event_fanout_exceeded' );
		}

		$events       = array();
		$skip_reasons = array();

		foreach ( $changes as $change ) {
			if ( ! is_array( $change )
				|| ( array_key_exists( 'closed', $change ) && ! is_bool( $change['closed'] ) )
				|| ! array_key_exists( 'new', $change )
			) {
				throw new WebhookRejected( 400, 'Bitbucket push change entry is invalid.', 'payload_invalid' );
			}

			if ( true === ( $change['closed'] ?? false ) || null === $change['new'] ) {
				$skip_reasons['ignored_deletion'] = true;
				continue;
			}

			if ( ! is_array( $change['new'] ) || ! is_string( $change['new']['type'] ?? null ) ) {
				throw new WebhookRejected( 400, 'Bitbucket push change target is invalid.', 'payload_invalid' );
			}

			if ( 'branch' !== $change['new']['type'] ) {
				$skip_reasons['ignored_ref'] = true;
				continue;
			}

			$branch = $change['new']['name'] ?? null;
			$target = $change['new']['target'] ?? null;
			$commit = is_array( $target ) ? $target['hash'] ?? null : null;

			if ( ! is_string( $branch )
				|| ! $this->is_branch( $branch )
				|| ! is_string( $commit )
				|| 1 !== preg_match( '/\A[a-f0-9]{40}\z/i', $commit )
			) {
				throw new WebhookRejected( 400, 'Bitbucket push branch or commit is invalid.', 'payload_invalid' );
			}

			if ( 1 === preg_match( '/\A0{40}\z/', $commit ) ) {
				$skip_reasons['ignored_zero_commits'] = true;
				continue;
			}

			$events[] = new PushEvent(
				ProviderCode::parse( 'bb' ),
				$repository,
				$repository_id,
				$branch,
				strtolower( $commit ),
				$delivery_id
			);
		}

		if ( array() !== $events ) {
			return WebhookEnvelope::events( ...$events );
		}

		return WebhookEnvelope::ignored(
			1 === count( $skip_reasons ) ? array_key_first( $skip_reasons ) : 'ignored'
		);
	}

	private function is_branch( string $branch ): bool {
		return GitReferenceSyntax::is_valid_named_reference( $branch );
	}
}
