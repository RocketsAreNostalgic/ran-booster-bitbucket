<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketCredentialPolicy;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RuntimeException;

final class BitbucketCredentialPolicyTest extends TestCase {

	private const EMAIL = 'deploy@example.test';
	private const TOKEN = 'bitbucket-constant-token-canary';

	public function test_declares_only_standardized_ran_booster_bb_token_constant(): void {
		$policy = new BitbucketCredentialPolicy();

		self::assertSame( array( 'RAN_BOOSTER_BB_TOKEN' ), $policy->get_constant_names() );
	}

	public function test_accepts_valid_associative_array_constant_and_ignores_removed_legacy_constants(): void {
		$policy = new BitbucketCredentialPolicy();

		self::assertNull( $policy->credential_from_constants( array() ) );
		self::assertNull( $policy->credential_from_constants( array( 'RAN_BOOSTER_BB_TOKEN' => null ) ) );
		self::assertNull(
			$policy->credential_from_constants(
				array(
					'RAN_BOOSTER_BITBUCKET_WORKSPACE' => 'rockets-are-nostalgic',
					'RAN_BOOSTER_BITBUCKET_EMAIL'     => self::EMAIL,
					'RAN_BOOSTER_BITBUCKET_TOKEN'     => self::TOKEN,
				)
			)
		);

		$credential = $policy->credential_from_constants(
			array(
				'RAN_BOOSTER_BB_TOKEN' => array(
					'workspace' => ' rockets-are-nostalgic ',
					'email'     => ' ' . self::EMAIL . ' ',
					'token'     => ' ' . self::TOKEN . ' ',
				),
			)
		);

		self::assertSame(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => 'api-token',
				'configuration' => array(
					'workspace' => 'rockets-are-nostalgic',
					'email'     => self::EMAIL,
				),
				'secret'        => self::TOKEN,
			),
			$credential
		);
	}

	/** @return iterable<string, array{mixed}> */
	public static function invalid_constant_values(): iterable {
		yield 'string' => array( self::TOKEN );
		yield 'empty string' => array( '' );
		yield 'integer' => array( 42 );
		yield 'empty array' => array( array() );
		yield 'indexed list' => array( array( 'rockets-are-nostalgic', self::EMAIL, self::TOKEN ) );
		yield 'unknown key' => array(
			array(
				'workspace' => 'rockets-are-nostalgic',
				'email'     => self::EMAIL,
				'token'     => self::TOKEN,
				'extra'     => 'unexpected',
			),
		);
		yield 'missing token' => array(
			array(
				'workspace' => 'rockets-are-nostalgic',
				'email'     => self::EMAIL,
			),
		);
		yield 'empty token' => array(
			array(
				'workspace' => 'rockets-are-nostalgic',
				'email'     => self::EMAIL,
				'token'     => '   ',
			),
		);
		yield 'token with control char' => array(
			array(
				'workspace' => 'rockets-are-nostalgic',
				'email'     => self::EMAIL,
				'token'     => self::TOKEN . "\n",
			),
		);
		yield 'invalid workspace' => array(
			array(
				'workspace' => 'invalid workspace',
				'email'     => self::EMAIL,
				'token'     => self::TOKEN,
			),
		);
		yield 'invalid email with colon' => array(
			array(
				'workspace' => 'rockets-are-nostalgic',
				'email'     => self::EMAIL . ':smuggled',
				'token'     => self::TOKEN,
			),
		);
		yield 'non-string workspace' => array(
			array(
				'workspace' => 123,
				'email'     => self::EMAIL,
				'token'     => self::TOKEN,
			),
		);
	}

	#[DataProvider( 'invalid_constant_values' )]
	public function test_rejects_invalid_ran_booster_bb_token_shapes_fail_closed( mixed $value ): void {
		$policy = new BitbucketCredentialPolicy();

		$this->expectException( RuntimeException::class );
		$policy->credential_from_constants(
			array(
				'RAN_BOOSTER_BB_TOKEN' => $value,
			)
		);
	}

	public function test_invalid_workspace_and_email_throw_typed_invalid_credential_input(): void {
		$policy = new BitbucketCredentialPolicy();

		try {
			$policy->credential_from_constants(
				array(
					'RAN_BOOSTER_BB_TOKEN' => array(
						'workspace' => 'invalid workspace',
						'email'     => self::EMAIL,
						'token'     => self::TOKEN,
					),
				)
			);
			self::fail( 'Expected InvalidCredentialInput.' );
		} catch ( InvalidCredentialInput $exception ) {
			self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $exception->reason );
			self::assertStringNotContainsString( self::TOKEN, $exception->getMessage() );
			self::assertStringNotContainsString( self::EMAIL, $exception->getMessage() );
		}
	}

	public function test_core_secrets_file_lists_profiles_cleanly_when_constant_is_undefined(): void {
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'bb' ), new BitbucketCredentialPolicy(), null );
		$secrets = new SecretsFile( null, array(), $catalog );

		self::assertSame( array(), $secrets->credential_profiles( 'bb' ) );
		self::assertNull( $secrets->credential_material( 'bb', null ) );
	}
}
