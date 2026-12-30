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
use RAN\UpdaterSupport\V1\FailureText;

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

	/** @return iterable<string, array{mixed, string}> */
	public static function invalid_constant_values(): iterable {
		yield 'string' => array( self::TOKEN, InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'empty string' => array( '', InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'integer' => array( 42, InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'empty array' => array( array(), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'indexed list' => array( array( 'rockets-are-nostalgic', self::EMAIL, self::TOKEN ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'unknown key' => array( self::constant_record() + array( 'extra' => 'unexpected' ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'missing token' => array(
			array(
				'workspace' => 'rockets-are-nostalgic',
				'email'     => self::EMAIL,
			),
			InvalidCredentialInput::INVALID_SECRET_SHAPE,
		);
		yield 'non-string token' => array( self::constant_record( token: 12345 ), InvalidCredentialInput::INVALID_SECRET_SHAPE );
		yield 'empty token' => array( self::constant_record( token: '   ' ), InvalidCredentialInput::INVALID_SECRET_SHAPE );
		yield 'token with control char' => array( self::constant_record( token: self::TOKEN . "\n" ), InvalidCredentialInput::INVALID_SECRET_SHAPE );
		yield 'github token constant' => array( self::constant_record( token: 'ghp_' . str_repeat( 'a', 36 ) ), InvalidCredentialInput::INVALID_SECRET_SHAPE );
		yield 'short token constant' => array( self::constant_record( token: 'short-token' ), InvalidCredentialInput::INVALID_SECRET_SHAPE );
		yield 'invalid workspace' => array( self::constant_record( workspace: 'invalid workspace' ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'invalid email with colon' => array( self::constant_record( email: self::EMAIL . ':smuggled' ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'non-string workspace' => array( self::constant_record( workspace: 123 ), InvalidCredentialInput::INVALID_CONFIGURATION );
	}

	#[DataProvider( 'invalid_constant_values' )]
	public function test_rejects_invalid_ran_booster_bb_token_shapes_fail_closed( mixed $value, string $expected_reason ): void {
		$policy = new BitbucketCredentialPolicy();

		try {
			$policy->credential_from_constants( array( 'RAN_BOOSTER_BB_TOKEN' => $value ) );
			self::fail( 'Expected InvalidCredentialInput.' );
		} catch ( InvalidCredentialInput $exception ) {
			self::assertSame( $expected_reason, $exception->reason );
			self::assertSame( $exception->getMessage(), FailureText::display( $exception->getMessage(), 255 ) );
		}
	}

	/** @return iterable<string, array{string, string, string, string, string}> */
	public static function invalid_normalize_fields(): iterable {
		yield 'missing workspace' => array( '   ', self::EMAIL, self::TOKEN, InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter all required credential settings and try again.' );
		yield 'missing email' => array( 'rockets-are-nostalgic', '', self::TOKEN, InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter all required credential settings and try again.' );
		yield 'invalid workspace slug' => array( 'invalid workspace', self::EMAIL, self::TOKEN, InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid Bitbucket workspace slug.' );
		yield 'email pasted into workspace' => array( self::EMAIL, self::EMAIL, self::TOKEN, InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid Bitbucket workspace slug.' );
		yield 'invalid email address' => array( 'rockets-are-nostalgic', 'not-an-email', self::TOKEN, InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid Atlassian account email address.' );
		yield 'email containing colon' => array( 'rockets-are-nostalgic', self::EMAIL . ':smuggled', self::TOKEN, InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid Atlassian account email address.' );
		yield 'workspace with control character' => array( "rockets\nworkspace", self::EMAIL, self::TOKEN, InvalidCredentialInput::INVALID_CONFIGURATION, 'Credential configuration fields must be single-line text without control characters.' );
		yield 'secret with control character' => array( 'rockets-are-nostalgic', self::EMAIL, self::TOKEN . "\r", InvalidCredentialInput::INVALID_SECRET_SHAPE, 'The credential secret cannot contain control characters.' );
	}

	#[DataProvider( 'invalid_normalize_fields' )]
	public function test_normalize_credential_rejects_each_invalid_field_with_typed_exception(
		string $workspace,
		string $email,
		string $secret,
		string $expected_reason,
		string $expected_message
	): void {
		$policy = new BitbucketCredentialPolicy();

		try {
			$policy->normalize_credential( self::credential_metadata( $workspace, $email ), $secret );
			self::fail( 'Expected InvalidCredentialInput.' );
		} catch ( InvalidCredentialInput $exception ) {
			self::assertSame( $expected_reason, $exception->reason );
			self::assertSame( $expected_message, $exception->getMessage() );
			self::assertSame( $exception->getMessage(), FailureText::display( $exception->getMessage(), 255 ) );
		}
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function invalid_submitted_tokens(): iterable {
		$github_message = 'This token looks like a GitHub token. Paste a Bitbucket Cloud API token instead.';
		$gitlab_message = 'This token looks like a GitLab token. Paste a Bitbucket Cloud API token instead.';
		$shape_message  = 'Enter a Bitbucket Cloud API token containing 16 to 512 printable characters without spaces.';

		yield 'unsupported credential kind' => array( 'app-password', self::TOKEN, InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'Bitbucket supports only Atlassian API tokens and Bitbucket access tokens.' );
		yield 'access token prefix on api-token' => array( 'api-token', 'ATCTT3xFfGF0' . str_repeat( 'Cd34_-', 8 ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'This token looks like a Bitbucket access token. Choose a workspace, project or repository access token instead.' );
		yield 'api token prefix on workspace access token' => array( 'workspace-access-token', 'ATATT3xFfGF0' . str_repeat( 'Ab12_-', 8 ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'This token looks like an Atlassian API token. Choose Bitbucket API token instead.' );
		yield 'api token prefix on project access token' => array( 'project-access-token', 'ATATT3xFfGF0' . str_repeat( 'Ab12_-', 8 ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'This token looks like an Atlassian API token. Choose Bitbucket API token instead.' );
		yield 'api token prefix on repository access token' => array( 'repository-access-token', 'ATATT3xFfGF0' . str_repeat( 'Ab12_-', 8 ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'This token looks like an Atlassian API token. Choose Bitbucket API token instead.' );
		yield 'github prefix on access token' => array( 'repository-access-token', 'ghp_' . str_repeat( 'a', 36 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, 'This token looks like a GitHub token. Paste a Bitbucket Cloud access token instead.' );
		yield 'gitlab prefix on access token' => array( 'project-access-token', 'glpat-' . str_repeat( 'a', 24 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, 'This token looks like a GitLab token. Paste a Bitbucket Cloud access token instead.' );
		yield 'short access token' => array( 'workspace-access-token', str_repeat( 'a', 15 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, 'Enter a Bitbucket Cloud access token containing 16 to 512 printable characters without spaces.' );
		yield 'github classic pat prefix' => array( 'api-token', 'ghp_' . str_repeat( 'a', 36 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $github_message );
		yield 'github fine-grained pat prefix' => array( 'api-token', 'github_pat_' . str_repeat( 'a', 40 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $github_message );
		yield 'github oauth prefix' => array( 'api-token', 'gho_' . str_repeat( 'a', 36 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $github_message );
		yield 'github user-to-server prefix' => array( 'api-token', 'ghu_' . str_repeat( 'a', 36 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $github_message );
		yield 'github server-to-server prefix' => array( 'api-token', 'ghs_' . str_repeat( 'a', 36 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $github_message );
		yield 'github refresh prefix' => array( 'api-token', 'ghr_' . str_repeat( 'a', 36 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $github_message );
		yield 'gitlab pat prefix' => array( 'api-token', 'glpat-' . str_repeat( 'a', 24 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $gitlab_message );
		yield 'empty token' => array( 'api-token', '', InvalidCredentialInput::INVALID_SECRET_SHAPE, $shape_message );
		yield 'whitespace-only token' => array( 'api-token', str_repeat( ' ', 24 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $shape_message );
		yield 'embedded space in token' => array( 'api-token', 'Bearer ' . str_repeat( 'a', 24 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $shape_message );
		yield 'control character in token' => array( 'api-token', self::TOKEN . "\n", InvalidCredentialInput::INVALID_SECRET_SHAPE, $shape_message );
		yield 'non-ascii bytes in token' => array( 'api-token', self::TOKEN . "\xC3\xA9", InvalidCredentialInput::INVALID_SECRET_SHAPE, $shape_message );
		yield 'too short token' => array( 'api-token', str_repeat( 'a', 15 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $shape_message );
		yield 'too long token' => array( 'api-token', str_repeat( 'a', 513 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, $shape_message );
	}

	#[DataProvider( 'invalid_submitted_tokens' )]
	public function test_validate_submitted_credential_rejects_wrong_types_and_shapes(
		string $kind,
		string $secret,
		string $expected_reason,
		string $expected_message
	): void {
		$policy = new BitbucketCredentialPolicy();

		try {
			$policy->validate_submitted_credential( self::credential_metadata( kind: $kind ), $secret );
			self::fail( 'Expected InvalidCredentialInput.' );
		} catch ( InvalidCredentialInput $exception ) {
			self::assertSame( $expected_reason, $exception->reason );
			self::assertSame( $expected_message, $exception->getMessage() );
			self::assertSame( $exception->getMessage(), FailureText::display( $exception->getMessage(), 255 ) );
		}
	}

	public function test_validate_submitted_credential_accepts_valid_bitbucket_api_token_shapes(): void {
		$policy   = new BitbucketCredentialPolicy();
		$metadata = self::credential_metadata();

		foreach ( array(
			str_repeat( 'a', 16 ),
			str_repeat( 'b', 512 ),
			'ATATT3xFfGF0' . str_repeat( 'Ab12_-', 28 ) . '=ABCD1234',
		) as $valid_secret ) {
			$policy->validate_submitted_credential( $metadata, $valid_secret );
		}

		$access_secret = 'ATCTT3xFfGF0' . str_repeat( 'Cd34_-', 28 ) . '=EFGH5678';
		foreach ( BitbucketCredentialPolicy::ACCESS_TOKEN_KINDS as $kind ) {
			$policy->validate_submitted_credential(
				array(
					'label'         => 'Access token',
					'kind'          => $kind,
					'configuration' => array( 'workspace' => 'rockets-are-nostalgic' ),
				),
				$access_secret
			);
		}

		$this->addToAssertionCount( 6 );
	}

	/** @return iterable<string, array{string, array<string, mixed>, array<string, string>}> */
	public static function access_token_constant_cases(): iterable {
		$token = 'ATCTT3xFfGF0' . str_repeat( 'Cd34_-', 8 );
		yield 'workspace' => array( 'workspace-access-token', self::access_constant( 'workspace-access-token', ' acme ', ' ' . $token . ' ' ), array( 'workspace' => 'acme' ) );
		yield 'project' => array( 'project-access-token', self::access_constant( 'project-access-token', 'acme', $token, 'project', ' PROJ_1 ' ), self::pair( 'workspace', 'acme', 'project', 'PROJ_1' ) );
		yield 'repository' => array( 'repository-access-token', self::access_constant( 'repository-access-token', 'acme', $token, 'repository', ' my.plugin ' ), self::pair( 'workspace', 'acme', 'repository', 'my.plugin' ) );
	}

	/**
	 * @param array<string, mixed>  $constant_value
	 * @param array<string, string> $expected_config
	 */
	#[DataProvider( 'access_token_constant_cases' )]
	public function test_normalizes_and_loads_access_token_constants( string $kind, array $constant_value, array $expected_config ): void {
		$policy     = new BitbucketCredentialPolicy();
		$credential = $policy->credential_from_constants( array( 'RAN_BOOSTER_BB_TOKEN' => $constant_value ) );

		self::assertSame(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => $kind,
				'configuration' => $expected_config,
				'secret'        => trim( (string) $constant_value['token'] ),
			),
			$credential
		);
	}

	/** @return iterable<string, array{array<string, mixed>, string}> */
	public static function invalid_access_token_constants(): iterable {
		$token = 'ATCTT3xFfGF0' . str_repeat( 'Cd34_-', 8 );
		yield 'unknown kind' => array( self::access_constant( 'app-password', 'acme', $token ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH );
		yield 'non-string kind' => array( self::access_constant( 123, 'acme', $token ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'email on workspace token' => array( self::access_constant( 'workspace-access-token', 'acme', $token, 'email', self::EMAIL ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'invalid project key' => array( self::access_constant( 'project-access-token', 'acme', $token, 'project', 'bad-project!' ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'invalid repository slug' => array( self::access_constant( 'repository-access-token', 'acme', $token, 'repository', '../escape' ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'api token prefix in access token constant' => array( self::access_constant( 'workspace-access-token', 'acme', 'ATATT3xFfGF0' . str_repeat( 'Ab12_-', 8 ) ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH );
	}

	/** @param array<string, mixed> $constant_value */
	#[DataProvider( 'invalid_access_token_constants' )]
	public function test_rejects_invalid_access_token_constants_fail_closed( array $constant_value, string $expected_reason ): void {
		$policy = new BitbucketCredentialPolicy();
		try {
			$policy->credential_from_constants( array( 'RAN_BOOSTER_BB_TOKEN' => $constant_value ) );
			self::fail( 'Expected InvalidCredentialInput.' );
		} catch ( InvalidCredentialInput $exception ) {
			self::assertSame( $expected_reason, $exception->reason );
			self::assertSame( $exception->getMessage(), FailureText::display( $exception->getMessage(), 255 ) );
			self::assertStringNotContainsString( 'ATCTT3', $exception->getMessage() );
			self::assertStringNotContainsString( 'ATATT3', $exception->getMessage() );
		}
	}

	/** @return array<string, mixed> */
	private static function access_constant( mixed $kind, mixed $workspace, mixed $token, ?string $scope_key = null, mixed $scope_value = null ): array {
		$entry = array(
			'kind'      => $kind,
			'workspace' => $workspace,
			'token'     => $token,
		);
		if ( null !== $scope_key ) {
			$entry[ $scope_key ] = $scope_value;
		}
		return $entry;
	}

	/** @return array<string, string> */
	private static function pair( string $first_key, string $first_value, string $second_key, string $second_value ): array {
		return array(
			$first_key  => $first_value,
			$second_key => $second_value,
		);
	}

	public function test_invalid_credential_input_never_leaks_submitted_sentinel_values(): void {
		$policy            = new BitbucketCredentialPolicy();
		$workspace_canary  = 'bad workspace sentinel 9f8e7d';
		$email_canary      = 'sentinel-email-7c6b5a@example.test:smuggled';
		$token_canary      = 'sentinel-bb-secret-4d3c2b1a';
		$github_canary     = 'ghp_sentinel_token_4d3c2b1a000000000000';
		$gitlab_canary     = 'glpat-sentinel_token_4d3c2b1a0000';
		$whitespace_canary = 'Bearer ' . $token_canary;
		$sentinels         = array( $workspace_canary, $email_canary, $token_canary, $github_canary, $gitlab_canary, $whitespace_canary );

		$cases = array(
			'normalize invalid workspace'   => static fn () => $policy->normalize_credential( self::credential_metadata( workspace: $workspace_canary ), $token_canary ),
			'normalize invalid email'       => static fn () => $policy->normalize_credential( self::credential_metadata( email: $email_canary ), $token_canary ),
			'normalize secret control char' => static fn () => $policy->normalize_credential( self::credential_metadata(), $token_canary . "\n" ),
			'submitted wrong kind'          => static fn () => $policy->validate_submitted_credential( self::credential_metadata( email: $email_canary, kind: 'app-password' ), $token_canary ),
			'submitted github token'        => static fn () => $policy->validate_submitted_credential( self::credential_metadata( email: $email_canary ), $github_canary ),
			'submitted gitlab token'        => static fn () => $policy->validate_submitted_credential( self::credential_metadata( email: $email_canary ), $gitlab_canary ),
			'submitted whitespace token'    => static fn () => $policy->validate_submitted_credential( self::credential_metadata( email: $email_canary ), $whitespace_canary ),
			'constant invalid workspace'    => static fn () => $policy->credential_from_constants( array( 'RAN_BOOSTER_BB_TOKEN' => self::constant_record( workspace: $workspace_canary, token: $token_canary ) ) ),
			'constant github token'         => static fn () => $policy->credential_from_constants( array( 'RAN_BOOSTER_BB_TOKEN' => self::constant_record( token: $github_canary ) ) ),
			'constant control-char token'   => static fn () => $policy->credential_from_constants( array( 'RAN_BOOSTER_BB_TOKEN' => self::constant_record( token: $token_canary . "\r" ) ) ),
		);

		foreach ( $cases as $context => $trigger ) {
			try {
				$trigger();
				self::fail( 'Expected InvalidCredentialInput for ' . $context );
			} catch ( InvalidCredentialInput $exception ) {
				foreach ( $sentinels as $sentinel ) {
					self::assertStringNotContainsString( $sentinel, $exception->getMessage(), $context );
					self::assertStringNotContainsString( $sentinel, $exception->reason, $context );
				}
			}
		}
	}

	public function test_core_secrets_file_lists_profiles_cleanly_when_constant_is_undefined(): void {
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'bb' ), new BitbucketCredentialPolicy(), null );
		$secrets = new SecretsFile( null, array(), $catalog );

		self::assertSame( array(), $secrets->credential_profiles( 'bb' ) );
		self::assertNull( $secrets->credential_material( 'bb', null ) );
	}

	/** @return array{label: string, kind: string, configuration: array{workspace: string, email: string}} */
	private static function credential_metadata(
		string $workspace = 'rockets-are-nostalgic',
		string $email = self::EMAIL,
		string $kind = 'api-token'
	): array {
		return array(
			'label'         => 'Bitbucket API token',
			'kind'          => $kind,
			'configuration' => array(
				'workspace' => $workspace,
				'email'     => $email,
			),
		);
	}

	/** @return array{workspace: mixed, email: mixed, token: mixed} */
	private static function constant_record(
		mixed $workspace = 'rockets-are-nostalgic',
		mixed $email = self::EMAIL,
		mixed $token = self::TOKEN
	): array {
		return array(
			'workspace' => $workspace,
			'email'     => $email,
			'token'     => $token,
		);
	}
}
