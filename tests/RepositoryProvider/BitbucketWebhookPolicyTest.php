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
use RAN\UpdaterSupport\V1\FailureText;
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
			self::assertSame( $exception->getMessage(), FailureText::display( $exception->getMessage(), 255 ) );
		}
	}

	/** @return iterable<string, array{mixed}> */
	public static function invalid_secrets(): iterable {
		yield 'empty string' => array( '' );
		yield 'too short (31 bytes)' => array( str_repeat( 'a', 31 ) );
		yield 'too long (513 bytes)' => array( str_repeat( 'b', 513 ) );
		yield 'embedded newline' => array( self::SECRET . "\n" );
		yield 'embedded carriage return' => array( self::SECRET . "\r" );
		yield 'embedded null byte' => array( self::SECRET . "\0" );
		yield 'integer' => array( 12345 );
		yield 'null' => array( null );
		yield 'array' => array( array( self::SECRET ) );
	}

	#[DataProvider( 'invalid_secrets' )]
	public function test_invalid_secrets_are_rejected_with_typed_invalid_webhook_input( mixed $secret ): void {
		$policy = new BitbucketWebhookPolicy();

		try {
			$policy->normalize_webhook( self::webhook_metadata( 'owner', 'acme' ), $secret );
			self::fail( 'Expected invalid webhook secret to throw InvalidWebhookInput.' );
		} catch ( InvalidWebhookInput $exception ) {
			self::assertSame( InvalidWebhookInput::INVALID_SECRET, $exception->reason );
			self::assertSame( $exception->getMessage(), FailureText::display( $exception->getMessage(), 255 ) );
		}
	}

	public function test_valid_webhook_secret_boundaries_are_accepted(): void {
		$policy       = new BitbucketWebhookPolicy();
		$owner_record = $policy->normalize_webhook( self::webhook_metadata( 'owner', 'acme' ), str_repeat( 'a', 32 ) );
		$repo_record  = $policy->normalize_webhook( self::webhook_metadata( 'repository', 'acme/plugin', '{repo-uuid}' ), str_repeat( 'b', 512 ) );

		self::assertSame( 'acme', $owner_record['target'] );
		self::assertSame( 32, strlen( $owner_record['secret'] ) );
		self::assertSame( 'acme/plugin', $repo_record['target'] );
		self::assertSame( 512, strlen( $repo_record['secret'] ) );
	}

	public function test_invalid_webhook_input_never_leaks_submitted_sentinel_values(): void {
		$policy        = new BitbucketWebhookPolicy();
		$short_canary  = 'webhook-short-canary-9a8b';
		$long_canary   = 'webhook-long-canary-7c6d-' . str_repeat( 'x', 500 );
		$ctrl_canary   = 'webhook-ctrl-canary-5e4f-000000000' . "\n";
		$target_canary = 'bad target sentinel 3a2b/extra/path';
		$sentinels     = array( $short_canary, $long_canary, $ctrl_canary, $target_canary );

		$cases = array(
			'short secret'              => array( self::webhook_metadata( 'owner', 'acme' ), $short_canary, InvalidWebhookInput::INVALID_SECRET ),
			'oversized secret'          => array( self::webhook_metadata( 'owner', 'acme' ), $long_canary, InvalidWebhookInput::INVALID_SECRET ),
			'control-char secret'       => array( self::webhook_metadata( 'owner', 'acme' ), $ctrl_canary, InvalidWebhookInput::INVALID_SECRET ),
			'invalid owner target'      => array( self::webhook_metadata( 'owner', $target_canary ), self::SECRET, InvalidWebhookInput::INVALID_TARGET ),
			'invalid repository target' => array( self::webhook_metadata( 'repository', $target_canary, '{repo-uuid}' ), self::SECRET, InvalidWebhookInput::INVALID_TARGET ),
		);

		foreach ( $cases as $context => [ $metadata, $secret, $expected_reason ] ) {
			try {
				$policy->normalize_webhook( $metadata, $secret );
				self::fail( 'Expected InvalidWebhookInput for ' . $context );
			} catch ( InvalidWebhookInput $exception ) {
				self::assertSame( $expected_reason, $exception->reason, $context );
				foreach ( $sentinels as $sentinel ) {
					self::assertStringNotContainsString( $sentinel, $exception->getMessage(), $context );
					self::assertStringNotContainsString( $sentinel, $exception->reason, $context );
				}
			}
		}
	}

	/** @return array{label: string, scope: string, target: string, authority_id: string} */
	private static function webhook_metadata( string $scope, string $target, string $authority_id = '' ): array {
		return array(
			'label'        => 'Test',
			'scope'        => $scope,
			'target'       => $target,
			'authority_id' => $authority_id,
		);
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
