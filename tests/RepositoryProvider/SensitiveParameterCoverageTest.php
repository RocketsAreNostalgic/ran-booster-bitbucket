<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketApiException;
use RAN\Booster\Bitbucket\BitbucketArchivePreparer;
use RAN\Booster\Bitbucket\BitbucketCredential;
use RAN\Booster\Bitbucket\BitbucketCredentialException;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialPolicy;
use RAN\Booster\Bitbucket\BitbucketProvider;
use RAN\Booster\Bitbucket\BitbucketReleases;
use RAN\Booster\Bitbucket\BitbucketRepositoryBrowser;
use RAN\Booster\Bitbucket\BitbucketWebhookLifecycle;
use RAN\Booster\Bitbucket\BitbucketWebhookPolicy;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use SplFileInfo;

final class SensitiveParameterCoverageTest extends TestCase {

	private const SENSITIVE_NAME_PATTERN = '/(?:^|_)(?:token|secret|password|passwd|email|auth|authorization|bearer|jwt|sig|signature|api_?key)(?:$|_)/i';

	/**
	 * Parameters with generic names that carry raw secrets, emails, or credential constants.
	 *
	 * @var array<class-string, array<string, list<string>>>
	 */
	private const EXPLICIT_SENSITIVE_PARAMETERS = array(
		BitbucketApiClient::class         => array(
			'get'                            => array( 'url', 'credential' ),
			'request'                        => array( 'url', 'credential', 'body' ),
			'parse_retry_after'              => array( 'response' ),
			'parse_rate_limit_reset_at'      => array( 'response' ),
			'parse_rate_limit_remaining'     => array( 'response' ),
			'parse_www_authenticate_expired' => array( 'response' ),
			'assert_allowed_url'             => array( 'url' ),
			'is_allowed_method_target'       => array( 'query' ),
			'has_allowed_query'              => array( 'query' ),
		),
		BitbucketArchivePreparer::class   => array(
			'resolved_named_ref'         => array( 'credential' ),
			'request_json'               => array( 'url', 'credential' ),
			'assert_repository_identity' => array( 'credential' ),
			'repository_fields'          => array( 'credential' ),
		),
		BitbucketCredential::class        => array(
			'__construct'   => array( 'email', 'token' ),
			'from_material' => array( 'email', 'token' ),
			'authorize'     => array( 'arguments' ),
			'__unserialize' => array( 'data' ),
		),
		BitbucketCredentialPolicy::class  => array(
			'normalize_credential'          => array( 'metadata', 'secret' ),
			'credential_from_constants'     => array( 'constants' ),
			'validate_submitted_credential' => array( 'metadata', 'secret' ),
		),
		BitbucketProvider::class          => array(
			'upsert' => array( 'signing_secret' ),
		),
		BitbucketReleases::class          => array(
			'validate_tag_record'        => array( 'credential' ),
			'assert_repository_identity' => array( 'credential' ),
			'request_raw'                => array( 'url', 'credential' ),
			'assert_collection_url'      => array( 'url' ),
		),
		BitbucketRepositoryBrowser::class => array(
			'browse_single_repository'   => array( 'credential' ),
			'request'                    => array( 'url', 'credential' ),
			'request_path_response'      => array( 'url', 'credential' ),
			'assert_collection_page_url' => array( 'url' ),
			'assert_commit_identity'     => array( 'credential' ),
		),
		BitbucketWebhookLifecycle::class  => array(
			'upsert'                 => array( 'signing_secret' ),
			'send_expecting'         => array( 'url', 'credential', 'body' ),
			'send'                   => array( 'url', 'credential', 'body' ),
			'is_valid_next_page_url' => array( 'next_url' ),
			'encode_payload'         => array( 'signing_secret' ),
		),
		BitbucketWebhookPolicy::class     => array(
			'normalize_webhook' => array( 'secret' ),
		),
	);

	public function test_every_secret_carrying_parameter_in_src_has_sensitive_parameter_attribute(): void {
		$src_root = dirname( __DIR__, 2 ) . '/src/Bitbucket';
		$classes  = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $src_root, FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $entry ) {
			if ( ! $entry instanceof SplFileInfo || ! $entry->isFile() || 'php' !== $entry->getExtension() ) {
				continue;
			}

			$relative   = substr( $entry->getPathname(), strlen( $src_root ) + 1, -4 );
			$class_name = 'RAN\\Booster\\Bitbucket\\' . str_replace( '/', '\\', $relative );
			self::assertTrue( class_exists( $class_name ), 'Expected autoloadable product class: ' . $class_name );
			$classes[] = $class_name;
		}

		sort( $classes, SORT_STRING );
		self::assertGreaterThanOrEqual( 17, count( $classes ) );

		$missing = array();
		$checked = array();

		foreach ( $classes as $class_name ) {
			$reflection = new ReflectionClass( $class_name );

			foreach ( $reflection->getMethods() as $method ) {
				if ( $method->getDeclaringClass()->getName() !== $class_name ) {
					continue;
				}

				foreach ( $method->getParameters() as $parameter ) {
					if ( ! $this->is_sensitive_parameter( $parameter ) ) {
						continue;
					}

					$label     = $class_name . '::' . $method->getName() . '( $' . $parameter->getName() . ' )';
					$checked[] = $label;

					if ( array() === $parameter->getAttributes( SensitiveParameter::class ) ) {
						$missing[] = $label;
					}
				}
			}
		}

		foreach ( self::EXPLICIT_SENSITIVE_PARAMETERS as $class_name => $methods ) {
			$reflection = new ReflectionClass( $class_name );

			foreach ( $methods as $method_name => $parameter_names ) {
				self::assertTrue( $reflection->hasMethod( $method_name ), 'Missing expected method: ' . $class_name . '::' . $method_name );
				$method     = $reflection->getMethod( $method_name );
				$parameters = array();
				foreach ( $method->getParameters() as $parameter ) {
					$parameters[ $parameter->getName() ] = $parameter;
				}

				foreach ( $parameter_names as $parameter_name ) {
					$label = $class_name . '::' . $method_name . '( $' . $parameter_name . ' )';
					self::assertArrayHasKey( $parameter_name, $parameters, 'Missing expected parameter: ' . $label );
					$checked[] = $label;

					if ( array() === $parameters[ $parameter_name ]->getAttributes( SensitiveParameter::class ) ) {
						$missing[] = $label;
					}
				}
			}
		}

		self::assertNotEmpty( $checked );
		self::assertSame(
			array(),
			array_values( array_unique( $missing ) ),
			'Secret-carrying parameters in src/ must declare #[\\SensitiveParameter].'
		);
	}

	public function test_exceptions_thrown_from_secret_carrying_methods_redact_trace_arguments(): void {
		$email_canary  = 'trace-email-canary@example.test';
		$token_canary  = 'trace-token-canary-0001';
		$bearer_canary = 'ATCTT3' . str_repeat( '0a1b', 8 );
		$secret_canary = 'trace-webhook-secret-canary';

		$cases = array(
			'BitbucketCredential::from_material'        => static function () use ( $email_canary, $token_canary ): void {
				BitbucketCredential::from_material( 'invalid workspace', $email_canary, $token_canary );
			},
			'BitbucketCredential::from_material bearer' => static function () use ( $bearer_canary ): void {
				BitbucketCredential::from_material( 'acme', null, $bearer_canary, 'repository-access-token', null, '../bad' );
			},
			'BitbucketCredentialPolicy::normalize_credential' => static function () use ( $email_canary, $token_canary ): void {
				( new BitbucketCredentialPolicy() )->normalize_credential(
					array(
						'label'         => 'Synthetic',
						'kind'          => 'api-token',
						'configuration' => array(
							'workspace' => 'invalid workspace',
							'email'     => $email_canary,
						),
					),
					$token_canary
				);
			},
			'BitbucketCredentialPolicy::validate_submitted_credential' => static function () use ( $email_canary, $token_canary ): void {
				( new BitbucketCredentialPolicy() )->validate_submitted_credential(
					array(
						'label'         => 'Synthetic',
						'kind'          => 'api-token',
						'configuration' => array(
							'workspace' => 'acme',
							'email'     => $email_canary,
						),
					),
					'ghp_' . $token_canary
				);
			},
			'BitbucketCredentialPolicy::validate_submitted_credential bearer' => static function () use ( $bearer_canary ): void {
				( new BitbucketCredentialPolicy() )->validate_submitted_credential(
					array(
						'label'         => 'Synthetic',
						'kind'          => 'api-token',
						'configuration' => array(
							'workspace' => 'acme',
							'email'     => 'deploy@example.test',
						),
					),
					$bearer_canary
				);
			},
			'BitbucketCredentialPolicy::credential_from_constants' => static function () use ( $email_canary, $token_canary ): void {
				( new BitbucketCredentialPolicy() )->credential_from_constants(
					array(
						'RAN_BOOSTER_BB_TOKEN' => array(
							'workspace' => '',
							'email'     => $email_canary,
							'token'     => $token_canary,
						),
					)
				);
			},
			'BitbucketCredentialPolicy::credential_from_constants bearer' => static function () use ( $bearer_canary ): void {
				( new BitbucketCredentialPolicy() )->credential_from_constants(
					array(
						'RAN_BOOSTER_BB_TOKEN' => array(
							'kind'      => 'project-access-token',
							'workspace' => 'acme',
							'project'   => 'bad-project!',
							'token'     => $bearer_canary,
						),
					)
				);
			},
			'BitbucketApiClient::get'                   => static function () use ( $token_canary ): void {
				( new BitbucketApiClient() )->get(
					'https://api.bitbucket.org/2.0/repositories/acme?token=' . $token_canary
				);
			},
			'BitbucketApiClient::request'               => static function () use ( $secret_canary ): void {
				( new BitbucketApiClient() )->request(
					'POST',
					'https://api.bitbucket.org/2.0/repositories/acme/plugin/hooks?secret=' . $secret_canary,
					null,
					'{"secret":"' . $secret_canary . '"}'
				);
			},
			'BitbucketWebhookLifecycle::upsert'         => static function () use ( $secret_canary ): void {
				$lifecycle = new BitbucketWebhookLifecycle(
					new BitbucketCredentialLoader( new BitbucketProviderCredentialStore( new BitbucketCredentialValidationSecretsStub( array() ) ) ),
					new BitbucketApiClient()
				);
				$lifecycle->upsert( '', 'acme/plugin', 'https://example.test/wp-json/ran-booster/v1/webhooks/bb', 'profile', $secret_canary );
			},
			'BitbucketWebhookPolicy::normalize_webhook' => static function () use ( $secret_canary ): void {
				( new BitbucketWebhookPolicy() )->normalize_webhook(
					array(
						'label'        => 'Synthetic',
						'scope'        => 'owner',
						'target'       => 'acme',
						'authority_id' => '',
					),
					$secret_canary
				);
			},
		);

		$canaries = array( $email_canary, $token_canary, $bearer_canary, $secret_canary );

		foreach ( $cases as $context => $trigger ) {
			try {
				$trigger();
				self::fail( 'Expected exception from ' . $context );
			} catch ( BitbucketApiException | BitbucketCredentialException | RuntimeException $exception ) {
				foreach ( $canaries as $canary ) {
					self::assertStringNotContainsString( $canary, $exception->getMessage(), $context );
				}

				$redacted_count = $this->assert_trace_contains_no_canary(
					$exception->getTrace(),
					$canaries,
					$context
				);

				if ( ! filter_var( ini_get( 'zend.exception_ignore_args' ), FILTER_VALIDATE_BOOLEAN ) ) {
					self::assertGreaterThan( 0, $redacted_count, $context );
				}
			}
		}
	}

	private function is_sensitive_parameter( ReflectionParameter $parameter ): bool {
		if ( 1 === preg_match( self::SENSITIVE_NAME_PATTERN, $parameter->getName() ) ) {
			return true;
		}

		$type  = $parameter->getType();
		$types = $type instanceof ReflectionUnionType
			? $type->getTypes()
			: ( $type instanceof ReflectionNamedType ? array( $type ) : array() );

		foreach ( $types as $named ) {
			if ( ! $named instanceof ReflectionNamedType ) {
				continue;
			}

			if ( in_array( $named->getName(), array( BitbucketCredential::class, SensitiveParameterValue::class ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int, array<string, mixed>> $trace
	 * @param list<string>                     $canaries
	 */
	private function assert_trace_contains_no_canary( array $trace, array $canaries, string $context ): int {
		$redacted_count = 0;

		foreach ( $trace as $frame ) {
			$args = $frame['args'] ?? array();
			if ( ! is_array( $args ) ) {
				continue;
			}

			foreach ( $args as $arg ) {
				$redacted_count += $this->assert_value_contains_no_canary( $arg, $canaries, $context );
			}
		}

		return $redacted_count;
	}

	/** @param list<string> $canaries */
	private function assert_value_contains_no_canary( mixed $value, array $canaries, string $context ): int {
		if ( $value instanceof SensitiveParameterValue ) {
			return 1;
		}

		if ( is_string( $value ) ) {
			foreach ( $canaries as $canary ) {
				self::assertStringNotContainsString( $canary, $value, $context );
			}
			return 0;
		}

		$redacted_count = 0;
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$redacted_count += $this->assert_value_contains_no_canary( $item, $canaries, $context );
			}
		}

		return $redacted_count;
	}
}
