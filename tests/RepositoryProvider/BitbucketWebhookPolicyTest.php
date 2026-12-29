<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketWebhookPolicy;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\WebhookRequest;
use RuntimeException;

final class BitbucketWebhookPolicyTest extends TestCase {

	private const SECRET = 'bitbucket-webhook-policy-secret-0001';

	public function test_named_arguments_preserve_repository_authority_and_locator_boundaries(): void {
		$policy       = new BitbucketWebhookPolicy();
		$verification = new SignedWebhookVerification(
			ProviderCode::parse( 'bb' ),
			array(
				array(
					'id'           => 'test-profile',
					'scope'        => 'repository',
					'target'       => 'workspace/repository',
					'authority_id' => 'stable-repository-id',
				),
			)
		);

		self::assertTrue( $policy->authorize_webhook( verification: $verification, repository_authority_id: 'stable-repository-id', repository: 'workspace/repository' ) );
		self::assertFalse( $policy->authorize_webhook( verification: $verification, repository_authority_id: 'other-repository-id', repository: 'workspace/repository' ) );
		self::assertTrue( $policy->repository_target_matches( target: '/WORKSPACE/Repository/', repository_locator: 'workspace/repository' ) );
		self::assertFalse( $policy->repository_target_matches( target: 'workspace/repository', repository_locator: 'workspace/other' ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function invalid_targets(): iterable {
		yield 'owner' => array(
			'owner',
			'invalid workspace',
		);
		yield 'repository' => array(
			'repository',
			'workspace/repository/extra',
		);
		yield 'repository with embedded newline in workspace' => array(
			'repository',
			"workspace\n/repository",
		);
		yield 'repository current directory segment' => array(
			'repository',
			'workspace/.',
		);
		yield 'repository parent directory segment' => array(
			'repository',
			'workspace/..',
		);
		yield 'workspace current directory segment' => array(
			'repository',
			'./repository',
		);
		yield 'workspace parent directory segment' => array(
			'repository',
			'../repository',
		);
	}

	#[DataProvider( 'invalid_targets' )]
	public function test_invalid_targets_are_rejected_with_typed_invalid_webhook_input( string $scope, string $target ): void {
		$policy = new BitbucketWebhookPolicy();

		try {
			$policy->normalize_webhook(
				array(
					'label'        => 'Test',
					'scope'        => $scope,
					'target'       => $target,
					'authority_id' => '',
				),
				self::SECRET
			);
			self::fail( 'Expected invalid webhook target to throw InvalidWebhookInput.' );
		} catch ( InvalidWebhookInput $exception ) {
			self::assertSame( InvalidWebhookInput::INVALID_TARGET, $exception->reason );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function unsupported_scopes(): iterable {
		yield 'removed global scope' => array( 'global' );
		yield 'provider label is not a logical scope' => array( 'workspace' );
	}

	#[DataProvider( 'unsupported_scopes' )]
	public function test_only_universal_logical_scopes_are_accepted( string $scope ): void {
		$policy = new BitbucketWebhookPolicy();

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Webhook secret scope is not supported by this provider.' );

		$policy->normalize_webhook(
			array(
				'label'        => 'Test',
				'scope'        => $scope,
				'target'       => 'workspace',
				'authority_id' => '',
			),
			self::SECRET
		);
	}

	public function test_repository_webhook_settings_url_targets_bitbucket_admin_webhooks(): void {
		$policy = new BitbucketWebhookPolicy();

		self::assertSame(
			'https://bitbucket.org/RocketsAreNostalgic/ran.booster/admin/webhooks',
			$policy->repository_webhook_settings_url( 'RocketsAreNostalgic/ran.booster' )
		);
	}

	public function test_retained_headers_exclude_sensitive_auth_headers_and_drop_inbound_authorization(): void {
		$policy   = new BitbucketWebhookPolicy();
		$retained = $policy->get_retained_headers();

		self::assertSame( array( 'x-event-key', 'x-request-uuid', 'x-hub-signature' ), $retained );
		foreach ( array( 'authorization', 'proxy-authorization', 'private-token', 'cookie', 'set-cookie' ) as $forbidden ) {
			self::assertNotContains( $forbidden, $retained );
		}

		$request = new WebhookRequest(
			ProviderCode::parse( 'bb' ),
			'{}',
			array(
				'X-Event-Key'         => 'repo:push',
				'Authorization'       => 'Basic dXNlcjpzZWNyZXQ=',
				'Proxy-Authorization' => 'Bearer proxy-secret',
				'Cookie'              => 'session=secret',
			),
			$retained
		);

		self::assertSame( 'repo:push', $request->get_header( 'x-event-key' ) );
		self::assertNull( $request->get_header( 'authorization' ) );
		self::assertNull( $request->get_header( 'proxy-authorization' ) );
		self::assertNull( $request->get_header( 'cookie' ) );
		self::assertSame( array(), $request->get_raw_header_values( 'authorization' ) );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_settings_locators(): iterable {
		yield 'missing slash' => array( 'workspace' );
		yield 'extra segment' => array( 'workspace/repository/extra' );
		yield 'parent traversal' => array( 'workspace/..' );
		yield 'current directory' => array( 'workspace/.' );
		yield 'embedded newline' => array( "workspace\n/repository" );
	}

	#[DataProvider( 'invalid_settings_locators' )]
	public function test_repository_webhook_settings_url_rejects_invalid_locators( string $locator ): void {
		$policy = new BitbucketWebhookPolicy();

		$this->expectException( InvalidArgumentException::class );

		$policy->repository_webhook_settings_url( $locator );
	}
}
