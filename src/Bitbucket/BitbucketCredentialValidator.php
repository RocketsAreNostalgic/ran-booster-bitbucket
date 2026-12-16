<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderFailure;
use RuntimeException;

/**
 * Validates saved Bitbucket Cloud API tokens against their configured workspace endpoint.
 */
final readonly class BitbucketCredentialValidator implements CredentialValidator {

	private const API_BASE = 'https://api.bitbucket.org/2.0/repositories/';

	public function __construct(
		private BitbucketCredentialLoader $credentials,
		private BitbucketApiClient $api
	) {
	}

	public function validate_credential( string $credential_id, float|int $timeout = 15, int $response_size = 262144 ): CredentialValidationResult {
		try {
			$credential = $this->credentials->load( $credential_id );
		} catch ( BitbucketCredentialException ) {
			return CredentialValidationResult::unavailable();
		}

		$url = self::API_BASE . rawurlencode( $credential->get_workspace() ) . '?pagelen=1';

		try {
			$response = $this->api->get( $url, $credential, $timeout, $response_size );
		} catch ( BitbucketApiException $exception ) {
			if ( BitbucketApiException::INVALID_URL === $exception->get_reason() ) {
				throw new RuntimeException( 'The Bitbucket API request URL is not allowed.', 500 );
			}

			if ( BitbucketApiException::BLOCKED_BY_SITE === $exception->get_reason() ) {
				return CredentialValidationResult::unavailable( new ProviderFailure( 'blocked_by_site' ) );
			}

			if ( BitbucketApiException::TRANSPORT_ERROR === $exception->get_reason() ) {
				return CredentialValidationResult::unavailable( new ProviderFailure( 'transport_other' ) );
			}

			return CredentialValidationResult::invalid_response();
		}

		$status = $response->get_status();

		if ( 401 === $status ) {
			return CredentialValidationResult::invalid( new ProviderFailure( 'credential_rejected', 401 ) );
		}

		if ( 403 === $status ) {
			return CredentialValidationResult::invalid( new ProviderFailure( 'permission_denied', 403 ) );
		}

		if ( 404 === $status ) {
			return CredentialValidationResult::invalid(
				new ProviderFailure( 'http_4xx_other', 404, source_code: 'bitbucket.workspace_not_found' )
			);
		}

		if ( 429 === $status ) {
			return CredentialValidationResult::rate_limited(
				new ProviderFailure(
					'rate_limited',
					429,
					$response->get_retry_after(),
					$response->get_rate_limit_reset_at()
				)
			);
		}

		if ( $status < 200 || $status >= 300 ) {
			$reason = match ( true ) {
				$status >= 300 && $status < 400 => 'redirect_blocked',
				$status >= 400 && $status < 500 => 'http_4xx_other',
				$status >= 500 && $status <= 599 => 'http_5xx',
				default => 'response_invalid',
			};

			return CredentialValidationResult::unavailable(
				new ProviderFailure( $reason, $status >= 100 && $status <= 599 ? $status : null )
			);
		}

		$body = json_decode( $response->get_body() );

		if ( ! is_object( $body )
			|| ! isset( $body->values )
			|| ! is_array( $body->values )
			|| ! array_is_list( $body->values )
		) {
			return CredentialValidationResult::invalid_response();
		}

		return CredentialValidationResult::valid();
	}
}
