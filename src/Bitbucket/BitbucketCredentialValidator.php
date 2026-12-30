<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderFailure;
use RuntimeException;

/**
 * Validates saved Bitbucket Cloud API tokens and resource-scoped access tokens against their configured scope endpoint.
 */
final readonly class BitbucketCredentialValidator implements CredentialValidator {

	private const API_BASE          = 'https://api.bitbucket.org/2.0/repositories/';
	private const REPOSITORY_FIELDS = 'uuid,full_name';

	public function __construct(
		private BitbucketCredentialLoader $credentials,
		private BitbucketApiClient $api
	) {
	}

	/** Return the validated credential kind for diagnostics without exposing secret material. */
	public function describe_credential_kind( string $credential_id ): ?string {
		try {
			return $this->credentials->load( $credential_id )->get_kind();
		} catch ( BitbucketCredentialException ) {
			return null;
		}
	}

	public function validate_credential( string $credential_id, float|int $timeout = 15, int $response_size = 262144 ): CredentialValidationResult {
		try {
			$credential = $this->credentials->load( $credential_id );
		} catch ( BitbucketCredentialException ) {
			return CredentialValidationResult::unavailable();
		}

		$repository = $credential->get_repository();
		$project    = $credential->get_project();
		$workspace  = rawurlencode( $credential->get_workspace() );
		if ( null !== $repository ) {
			$url = self::API_BASE . $workspace . '/' . rawurlencode( $repository ) . '?' . http_build_query( array( 'fields' => self::REPOSITORY_FIELDS ), '', '&', PHP_QUERY_RFC3986 );
		} elseif ( null !== $project ) {
			$url = self::API_BASE . $workspace . '?' . http_build_query(
				array(
					'pagelen' => 1,
					'q'       => 'project.key="' . $project . '"',
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			);
		} else {
			$url = self::API_BASE . $workspace . '?pagelen=1';
		}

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

		if ( null !== $repository ) {
			$expected_full_name = $credential->get_workspace() . '/' . $repository;
			if ( ! is_object( $body )
				|| ! is_string( $body->uuid ?? null )
				|| '' === trim( $body->uuid )
				|| ! is_string( $body->full_name ?? null )
				|| 0 !== strcasecmp( $expected_full_name, trim( $body->full_name ) )
			) {
				return CredentialValidationResult::invalid_response();
			}

			return CredentialValidationResult::valid();
		}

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
