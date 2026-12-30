<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use SensitiveParameter;

require_once __DIR__ . '/BitbucketCredentialValidationTransportError.php';

function bitbucket_credential_validation_http_reset( mixed $response ): void {
	bitbucket_repository_http_queue( array( $response ) );
}

/**
 * Queue one response per Bitbucket HTTP request.
 *
 * @param array<array-key, mixed> $responses Responses returned in request order.
 */
function bitbucket_repository_http_queue( array $responses ): void {
	$GLOBALS['ran_booster_bitbucket_repository_responses']           = array_values( $responses );
	$GLOBALS['ran_booster_bitbucket_credential_validation_requests'] = array();
	$GLOBALS['ran_booster_bitbucket_parse_url_override']             = null;
}

/**
 * Override wp_parse_url() for a single test case; cleared on queue reset.
 *
 * @param (callable(string): (array<string, int|string>|false))|null $override Optional parser override.
 */
function bitbucket_credential_validation_parse_url_override( ?callable $override ): void {
	$GLOBALS['ran_booster_bitbucket_parse_url_override'] = $override;
}

/**
 * @return list<array{url: string, arguments: array<string, mixed>}>
 */
function bitbucket_credential_validation_http_requests(): array {
	return $GLOBALS['ran_booster_bitbucket_credential_validation_requests'] ?? array();
}

/**
 * @param array<string, mixed> $arguments Request arguments.
 */
function wp_remote_get( string $url, array $arguments ): mixed {
	return wp_remote_request( $url, $arguments );
}

/**
 * @param array<string, mixed> $arguments Request arguments.
 */
function wp_remote_request( string $url, array $arguments ): mixed {
	$GLOBALS['ran_booster_bitbucket_credential_validation_requests'][] = array(
		'url'       => $url,
		'arguments' => $arguments,
	);

	$responses = $GLOBALS['ran_booster_bitbucket_repository_responses'] ?? array();
	$response  = array_shift( $responses );

	$GLOBALS['ran_booster_bitbucket_repository_responses'] = $responses;

	return $response;
}

function is_wp_error( mixed $response ): bool {
	return $response instanceof BitbucketCredentialValidationTransportError;
}

/** @return array<string, int|string>|false */
function wp_parse_url( string $url ): array|false {
	$override = $GLOBALS['ran_booster_bitbucket_parse_url_override'] ?? null;
	if ( is_callable( $override ) ) {
		/** @var array<string, int|string>|false $parsed */
		$parsed = $override( $url );
		return $parsed;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Unit-test stand-in for WordPress's wp_parse_url().
	return parse_url( $url );
}

function wp_json_encode( #[SensitiveParameter] mixed $data ): string|false {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit-test stand-in for WordPress's wp_json_encode().
	return json_encode( $data );
}

/**
 * @param array<string, mixed> $response Response fixture.
 */
function wp_remote_retrieve_response_code( array $response ): int {
	return (int) ( $response['response']['code'] ?? 0 );
}

/**
 * @param array<string, mixed> $response Response fixture.
 */
function wp_remote_retrieve_body( array $response ): string {
	return isset( $response['body'] ) && is_string( $response['body'] ) ? $response['body'] : '';
}

/**
 * @param array<string, mixed> $response Response fixture.
 * @return string|list<string>
 */
function wp_remote_retrieve_header( array $response, string $header ): string|array {
	$headers = $response['headers'] ?? null;
	if ( ! is_array( $headers ) ) {
		return '';
	}

	$needle = strtolower( $header );
	foreach ( $headers as $name => $value ) {
		if ( is_string( $name ) && strtolower( $name ) === $needle ) {
			if ( is_string( $value ) ) {
				return $value;
			}
			if ( is_array( $value ) ) {
				return array_values( array_filter( $value, 'is_string' ) );
			}

			return '';
		}
	}

	return '';
}
