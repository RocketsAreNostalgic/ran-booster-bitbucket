<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketWebhookNormalizer;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;

final class BitbucketWebhookDeliveryEvidenceTest extends TestCase {
	public function test_matched_authenticated_delivery_passes_readiness(): void {
		$result = $this->normalizer(
			new AuthenticatedWebhookDeliveryEvidence(
				ProviderCode::parse( 'bb' ),
				'2026-09-15 12:00:00',
				true
			)
		)->diagnose_webhook_readiness();

		self::assertSame( ProviderDiagnosticResult::PASSED, $result->status );
		self::assertSame( 'bb.webhook.delivery_verified', $result->code );
		self::assertStringContainsString( '2026-09-15 12:00:00 UTC', $result->message );
	}

	public function test_authenticated_delivery_without_managed_package_match_remains_warning(): void {
		$result = $this->normalizer(
			new AuthenticatedWebhookDeliveryEvidence(
				ProviderCode::parse( 'bb' ),
				'2026-09-15 12:00:00',
				false
			)
		)->diagnose_webhook_readiness();

		self::assertSame( ProviderDiagnosticResult::WARNING, $result->status );
		self::assertSame( 'bb.webhook.delivery_unmatched', $result->code );
		self::assertStringContainsString( '2026-09-15 12:00:00 UTC', $result->message );
	}

	public function test_unavailable_delivery_evidence_fails_closed_without_exception_text(): void {
		$failure  = new \RuntimeException( 'private-delivery-evidence-canary', 57 );
		$evidence = new class( $failure ) implements AuthenticatedWebhookDeliveryEvidenceReader {
			public function __construct( private \RuntimeException $failure ) {}

			public function latest_authenticated_delivery(): ?AuthenticatedWebhookDeliveryEvidence {
				throw $this->failure;
			}

			public function has_webhook_profile(): bool {
				return true;
			}
		};
		$result   = ( new BitbucketWebhookNormalizer( $evidence ) )->diagnose_webhook_readiness();
		$output   = implode( ' ', $result->to_array() );

		self::assertSame( ProviderDiagnosticResult::FAILED, $result->status );
		self::assertSame( 'bb.webhook.delivery_evidence_unavailable', $result->code );
		self::assertSame( $failure, $result->failure );
		self::assertSame( \RuntimeException::class, $result->failure::class );
		self::assertSame( 57, $result->failure->getCode() );
		self::assertStringNotContainsString( 'private-delivery-evidence-canary', $output );
	}

	public function test_missing_webhook_profile_short_circuits_before_reading_delivery_evidence(): void {
		$evidence = new class() implements AuthenticatedWebhookDeliveryEvidenceReader {
			public int $delivery_reads = 0;

			public function latest_authenticated_delivery(): ?AuthenticatedWebhookDeliveryEvidence {
				++$this->delivery_reads;

				return null;
			}

			public function has_webhook_profile(): bool {
				return false;
			}
		};
		$result   = ( new BitbucketWebhookNormalizer( $evidence ) )->diagnose_webhook_readiness();

		self::assertSame( ProviderDiagnosticResult::NOT_CONFIGURED, $result->status );
		self::assertSame( 'bb.webhook.not_configured', $result->code );
		self::assertSame( 0, $evidence->delivery_reads );
	}

	private function normalizer( ?AuthenticatedWebhookDeliveryEvidence $delivery ): BitbucketWebhookNormalizer {
		$evidence = new class( $delivery ) implements AuthenticatedWebhookDeliveryEvidenceReader {
			public function __construct( private ?AuthenticatedWebhookDeliveryEvidence $delivery ) {}

			public function latest_authenticated_delivery(): ?AuthenticatedWebhookDeliveryEvidence {
				return $this->delivery;
			}

			public function has_webhook_profile(): bool {
				return true;
			}
		};

		return new BitbucketWebhookNormalizer( delivery_evidence: $evidence );
	}
}
