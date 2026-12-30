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

		$failure = $response->to_provider_failure( 'http_4xx_other' );
		if ( null !== $failure ) {
			if ( in_array( $failure->reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
				return CredentialValidationResult::rate_limited( $failure );
			}

			return match ( $response->get_status() ) {
				401, 403, 404 => CredentialValidationResult::invalid( $failure ),
				default => CredentialValidationResult::unavailable( $failure ),
			};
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
