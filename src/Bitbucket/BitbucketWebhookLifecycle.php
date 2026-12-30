<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\Support\OperationRefused;
use RAN\RepositoryProvider\Support\StatelessWebhookLifecycleRunner;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

/**
 * Stateless Bitbucket Cloud implementation of RepositoryWebhookLifecycle v4 backed by Core's StatelessWebhookLifecycleRunner.
 *
 * Maps Bitbucket's braced `{uuid}` webhook identifiers losslessly to lowercase RFC-4122 `hook_id` values without
 * storing remote hook state, and returns honest `ping_unsupported` with zero HTTP calls because Bitbucket Cloud has
 * no remote webhook ping endpoint.
 */
final readonly class BitbucketWebhookLifecycle implements RepositoryWebhookLifecycle {

	private const API_BASE                     = 'https://api.bitbucket.org/2.0/repositories/';
	private const HOOK_DESCRIPTION             = 'RAN Booster';
	private const CALL_TIMEOUT                 = 8.0;
	private const TOTAL_TIMEOUT                = 25.0;
	private const LIST_PAGE_BYTES              = 262144;
	private const READ_BYTES                   = 65536;
	private const MAX_LIST_PAGES               = 3;
	private const PAGE_SIZE                    = 100;
	private const REPOSITORY_FIELDS            = 'uuid,full_name';
	private const BRACED_UUID_PATTERN          = '/\A\{([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})\}\z/D';
	private const CANONICAL_UUID_PATTERN       = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D';
	private const AMBIGUOUS_REMEDIATION        = 'Inspect the provider state before retrying; automatic retry is disabled.';
	private const PING_UNSUPPORTED_REMEDIATION = 'Bitbucket Cloud does not support remote webhook pings. Push a commit to verify signed delivery.';

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;

	/** @var Closure(): string */
	private Closure $clock;

	/**
	 * @param (callable(): bool)|null   $operation_allowed Optional fresh host authorization check run around credential reads and HTTP calls.
	 * @param (callable(): string)|null $clock             Optional UTC timestamp supplier (`Y-m-d\TH:i:s\Z`).
	 */
	public function __construct(
		private BitbucketCredentialLoader $credentials,
		private BitbucketApiClient $api,
		?callable $operation_allowed = null,
		?callable $clock = null
	) {
		$this->operation_allowed = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
		$this->clock             = null === $clock ? static fn (): string => gmdate( 'Y-m-d\TH:i:s\Z' ) : Closure::fromCallable( $clock );
	}

	public function upsert( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id, #[SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
		$this->assert_operation_allowed();
		if ( '' === $signing_secret || 1 === preg_match( '/[\x00-\x1F\x7F]/', $signing_secret ) ) {
			return $this->failed( 'missing_webhook_secret', 'Select a valid webhook secret, then try again.' );
		}

		return $this->runner()->upsert( $repository_id, $repository, $callback_url, $credential_profile_id, $signing_secret );
	}

	public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->runner()->check( $repository_id, $repository, $callback_url, $credential_profile_id );
	}

	public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->runner()->ping( $repository_id, $repository, $callback_url, $credential_profile_id );
	}

	public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->runner()->delete( $repository_id, $repository, $callback_url, $credential_profile_id );
	}

	private function runner(): StatelessWebhookLifecycleRunner {
		$deadline          = microtime( true ) + self::TOTAL_TIMEOUT;
		$credential        = null;
		$confirmed_repo_id = null;

		$confirm_repository = function ( string $repository_id, string $repository, ?string $credential_profile_id ) use ( $deadline, &$credential, &$confirmed_repo_id ): string|RepositoryWebhookOperationResult {
			$coordinates = $this->parse_coordinates( $repository );
			$loaded      = $this->load_credential( $credential_profile_id, $coordinates );
			if ( $loaded instanceof RepositoryWebhookOperationResult ) {
				return $loaded;
			}
			$credential = $loaded;

			$fields   = null !== $credential->get_project() ? self::REPOSITORY_FIELDS . ',project.key' : self::REPOSITORY_FIELDS;
			$url      = $this->repository_url( $coordinates ) . '?' . http_build_query( array( 'fields' => $fields ), '', '&', PHP_QUERY_RFC3986 );
			$response = $this->send_expecting( 'GET', $url, $credential, null, 200, self::READ_BYTES, $deadline );
			$data     = null !== $response ? self::decode_object( $response->get_body() ) : null;
			if ( null === $data || ! is_string( $data['uuid'] ?? null ) || '' === trim( $data['uuid'] ) || ! is_string( $data['full_name'] ?? null ) || '' === trim( $data['full_name'] ) ) {
				return $this->failed( 'response_invalid', 'Bitbucket returned an invalid repository response. Nothing was changed on Bitbucket.' );
			}

			if ( null !== $credential->get_project() ) {
				$project_key = is_array( $data['project'] ?? null ) ? ( $data['project']['key'] ?? null ) : null;
				if ( ! is_string( $project_key ) || '' === trim( $project_key ) ) {
					return $this->failed( 'response_invalid', 'Bitbucket returned an invalid repository response. Nothing was changed on Bitbucket.' );
				}
				if ( ! $credential->allows_project( $project_key ) ) {
					return $this->failed( 'permission_denied', 'The selected Bitbucket credential belongs to another project. Nothing was changed on Bitbucket.' );
				}
			}

			$actual_uuid = trim( $data['uuid'] );
			if ( ! $coordinates->matches_full_name( $data['full_name'] ) || ! hash_equals( $repository_id, $actual_uuid ) ) {
				return $this->failed( 'repository_identity_mismatch', 'This credential is for a different repository. Nothing was changed.' );
			}

			$confirmed_repo_id = $actual_uuid;
			return $actual_uuid;
		};

		$list_hooks = function ( string $repository, ?string $credential_profile_id, bool $pre_mutation ) use ( $deadline, &$credential, &$confirmed_repo_id ): array|RepositoryWebhookOperationResult {
			unset( $credential_profile_id );
			$coordinates = $this->parse_coordinates( $repository );
			$base_path   = '/2.0/repositories/' . rawurlencode( $coordinates->get_workspace() ) . '/' . rawurlencode( $coordinates->get_repository_slug() ) . '/hooks';
			$url         = $this->hooks_url( $coordinates ) . '?pagelen=' . self::PAGE_SIZE;
			$seen_urls   = array();
			$records     = array();

			for ( $page = 1; $page <= self::MAX_LIST_PAGES; ++$page ) {
				$seen_urls[ $url ] = true;
				$response          = $this->send_expecting( 'GET', $url, $credential, null, 200, self::LIST_PAGE_BYTES, $deadline );
				$decoded           = null !== $response ? self::decode_hook_page( $response->get_body() ) : null;
				if ( null === $decoded ) {
					return $this->inventory_failure( 'hook_inventory_invalid', $pre_mutation );
				}
				foreach ( $decoded['hooks'] as $hook ) {
					$records[] = self::hook_record( $hook, null, $confirmed_repo_id );
				}
				$next = $decoded['next'];
				if ( null === $next ) {
					return $records;
				}
				if ( self::MAX_LIST_PAGES === $page ) {
					return $this->inventory_failure( 'hook_inventory_incomplete', $pre_mutation );
				}
				if ( ! $this->is_valid_next_page_url( $next, $base_path, $seen_urls ) ) {
					return $this->inventory_failure( 'hook_inventory_invalid', $pre_mutation );
				}
				$url = $next;
			}

			return $this->inventory_failure( 'hook_inventory_incomplete', $pre_mutation );
		};

		$create_hook = function ( string $repository, string $callback_url, ?string $credential_profile_id, #[SensitiveParameter] string $signing_secret ) use ( $deadline, &$credential ): string|RepositoryWebhookOperationResult {
			unset( $credential_profile_id );
			$body = self::encode_payload( $callback_url, $signing_secret );
			if ( null === $body ) {
				return $this->failed( 'request_encoding_failed', 'The webhook request payload could not be encoded. Nothing was changed on Bitbucket.' );
			}
			$response = $this->send_expecting( 'POST', $this->hooks_url( $this->parse_coordinates( $repository ) ), $credential, $body, 201, self::READ_BYTES, $deadline );
			$hook_id  = null !== $response ? self::extract_hook_id( self::decode_object( $response->get_body() ) ) : null;

			return null !== $hook_id ? $hook_id : $this->ambiguous( 'setup_response_invalid' );
		};

		$update_hook = function ( string $repository, string $hook_id, string $callback_url, ?string $credential_profile_id, #[SensitiveParameter] string $signing_secret ) use ( $deadline, &$credential ): bool|RepositoryWebhookOperationResult {
			unset( $credential_profile_id );
			$body = self::encode_payload( $callback_url, $signing_secret );
			if ( null === $body ) {
				return $this->failed( 'request_encoding_failed', 'The webhook request payload could not be encoded. Nothing was changed on Bitbucket.', $hook_id );
			}
			$response = $this->send_expecting( 'PUT', $this->hook_url( $this->parse_coordinates( $repository ), $hook_id ), $credential, $body, 200, self::READ_BYTES, $deadline );

			return null !== $response ? true : $this->ambiguous( 'reconfigure_failed_ambiguous', $hook_id );
		};

		$read_hook = function ( string $repository, string $hook_id, string $callback_url, ?string $credential_profile_id ) use ( $deadline, &$credential, &$confirmed_repo_id ): array|false|null {
			unset( $credential_profile_id );
			$response = $this->send( 'GET', $this->hook_url( $this->parse_coordinates( $repository ), $hook_id ), $credential, null, self::READ_BYTES, $deadline );
			if ( 404 === $response->get_status() ) {
				return false;
			}
			$hook        = 200 === $response->get_status() ? self::decode_object( $response->get_body() ) : null;
			$returned_id = self::extract_hook_id( $hook );
			if ( null === $hook || null === $returned_id || ! hash_equals( $hook_id, $returned_id ) ) {
				return null;
			}

			return self::hook_record( $hook, $callback_url, $confirmed_repo_id );
		};

		$delete_hook = function ( string $repository, string $hook_id, ?string $credential_profile_id ) use ( $deadline, &$credential ): bool|RepositoryWebhookOperationResult {
			unset( $credential_profile_id );
			$response = $this->send_expecting( 'DELETE', $this->hook_url( $this->parse_coordinates( $repository ), $hook_id ), $credential, null, 204, self::READ_BYTES, $deadline );

			return null !== $response ? true : $this->ambiguous( 'remove_failed_ambiguous', $hook_id );
		};

		return new StatelessWebhookLifecycleRunner(
			$confirm_repository,
			$list_hooks,
			$create_hook,
			$update_hook,
			$read_hook,
			$delete_hook,
			null,
			$this->operation_allowed,
			$this->clock,
			self::PING_UNSUPPORTED_REMEDIATION
		);
	}

	private function load_credential( ?string $credential_profile_id, BitbucketRepositoryCoordinates $coordinates ): BitbucketCredential|RepositoryWebhookOperationResult {
		$credential_id = null === $credential_profile_id ? '' : trim( $credential_profile_id );
		if ( '' === $credential_id ) {
			return $this->failed( 'invalid_token', 'Select one saved Bitbucket credential, then try again.' );
		}

		$this->assert_operation_allowed();
		try {
			$credential = $this->credentials->load( $credential_id );
		} catch ( BitbucketCredentialException $exception ) {
			$this->assert_operation_allowed();
			return $exception->is_store_unavailable()
				? $this->failed( 'credential_store_unavailable', 'Booster could not read the saved Bitbucket credential. Nothing was changed on Bitbucket.' )
				: $this->failed( 'credential_missing', 'The selected Bitbucket credential is unavailable. Nothing was changed on Bitbucket.' );
		}
		$this->assert_operation_allowed();

		if ( ! $credential->allows_repository( $coordinates->get_workspace(), $coordinates->get_repository_slug() ) ) {
			return $this->failed(
				'permission_denied',
				0 !== strcasecmp( $coordinates->get_workspace(), $credential->get_workspace() )
					? 'The selected Bitbucket credential belongs to another workspace. Nothing was changed on Bitbucket.'
					: 'The selected Bitbucket credential belongs to another repository. Nothing was changed on Bitbucket.'
			);
		}

		return $credential;
	}

	private function send_expecting(
		string $method,
		#[SensitiveParameter] string $url,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		#[SensitiveParameter] ?string $body,
		int $expected_status,
		int $response_size,
		float $deadline
	): ?BitbucketApiResponse {
		$response = $this->send( $method, $url, $credential, $body, $response_size, $deadline );
		if ( $expected_status === $response->get_status() ) {
			return $response;
		}
		$failure = $response->to_provider_failure();
		if ( null !== $failure ) {
			throw new ProviderRequestFailed( $failure );
		}

		return null;
	}

	private function send(
		string $method,
		#[SensitiveParameter] string $url,
		#[SensitiveParameter] ?BitbucketCredential $credential,
		#[SensitiveParameter] ?string $body,
		int $response_size,
		float $deadline
	): BitbucketApiResponse {
		if ( ! $credential instanceof BitbucketCredential ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'credential_missing' ) );
		}
		$remaining = $deadline - microtime( true );
		if ( $remaining <= 0.0 ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
		}

		try {
			return $this->api->request( $method, $url, $credential, $body, min( self::CALL_TIMEOUT, $remaining ), $response_size );
		} catch ( BitbucketApiException $exception ) {
			$reason = match ( $exception->get_reason() ) {
				BitbucketApiException::BLOCKED_BY_SITE => 'blocked_by_site',
				BitbucketApiException::INVALID_RESPONSE, BitbucketApiException::INVALID_URL => 'response_invalid',
				default => 'transport_other',
			};
			throw new ProviderRequestFailed( new ProviderFailure( $reason ) );
		}
	}

	private function parse_coordinates( string $repository ): BitbucketRepositoryCoordinates {
		try {
			return BitbucketRepositoryCoordinates::from_full_name( $repository );
		} catch ( InvalidArgumentException ) {
			throw new RuntimeException( 'The Bitbucket repository identity is invalid.', 400 );
		}
	}

	private function repository_url( BitbucketRepositoryCoordinates $coordinates ): string {
		return self::API_BASE . rawurlencode( $coordinates->get_workspace() ) . '/' . rawurlencode( $coordinates->get_repository_slug() );
	}

	private function hooks_url( BitbucketRepositoryCoordinates $coordinates ): string {
		return $this->repository_url( $coordinates ) . '/hooks';
	}

	private function hook_url( BitbucketRepositoryCoordinates $coordinates, string $hook_id ): string {
		if ( 1 !== preg_match( self::CANONICAL_UUID_PATTERN, $hook_id ) ) {
			throw new RuntimeException( 'The Bitbucket hook identity is invalid.', 400 );
		}

		return $this->hooks_url( $coordinates ) . '/' . rawurlencode( '{' . $hook_id . '}' );
	}

	/** @param array<string, true> $seen_urls */
	private function is_valid_next_page_url( #[SensitiveParameter] string $next_url, string $expected_path, array $seen_urls ): bool {
		if ( '' === $next_url || isset( $seen_urls[ $next_url ] ) || 1 === preg_match( '/[\x00-\x20\x7F]/', $next_url ) ) {
			return false;
		}
		$parts = wp_parse_url( $next_url );

		return is_array( $parts )
			&& 'https' === ( $parts['scheme'] ?? null )
			&& 'api.bitbucket.org' === ( $parts['host'] ?? null )
			&& ! isset( $parts['user'], $parts['pass'], $parts['port'], $parts['fragment'] )
			&& is_string( $parts['path'] ?? null )
			&& rawurldecode( $parts['path'] ) === rawurldecode( $expected_path );
	}

	private function inventory_failure( string $code, bool $pre_mutation ): RepositoryWebhookOperationResult {
		return $pre_mutation
			? $this->failed( $code, self::AMBIGUOUS_REMEDIATION )
			: $this->ambiguous( $code );
	}

	private function failed( string $code, string $remediation, ?string $hook_id = null ): RepositoryWebhookOperationResult {
		return RepositoryWebhookOperationResult::failed( $code, $remediation, $hook_id, observed_at: $this->now() );
	}

	private function ambiguous( string $code, ?string $hook_id = null ): RepositoryWebhookOperationResult {
		return RepositoryWebhookOperationResult::ambiguous( $code, self::AMBIGUOUS_REMEDIATION, $hook_id, observed_at: $this->now() );
	}

	/**
	 * Convert one decoded Bitbucket webhook subscription into a StatelessWebhookLifecycleRunner record.
	 *
	 * Bitbucket Cloud webhooks deliver application/json payloads unconditionally with no content-type toggle,
	 * so `content_type` is `matched`; `extra_state` verifies both `secret_set === true` and `skip_cert_verification === false`.
	 *
	 * @param array<string, mixed> $hook
	 * @return array{id:?string,url:?string,configuration:array{endpoint:string,events:string,content_type:string,active:string},extra_state:'matched'|'mismatched'|'unknown'}
	 */
	private static function hook_record( array $hook, ?string $callback_url, ?string $confirmed_repo_id ): array {
		$url          = is_string( $hook['url'] ?? null ) ? $hook['url'] : null;
		$subject_uuid = is_array( $hook['subject'] ?? null ) && is_string( $hook['subject']['uuid'] ?? null ) ? trim( $hook['subject']['uuid'] ) : null;
		if ( null !== $confirmed_repo_id && null !== $subject_uuid && '' !== $subject_uuid && ! hash_equals( $confirmed_repo_id, $subject_uuid ) ) {
			return array(
				'id'            => null,
				'url'           => $url,
				'configuration' => RepositoryWebhookOperationResult::configuration(),
				'extra_state'   => 'unknown',
			);
		}

		$events                 = is_array( $hook['events'] ?? null ) && array_is_list( $hook['events'] ) ? ( array( 'repo:push' ) === $hook['events'] ? 'matched' : 'mismatched' ) : 'unknown';
		$active                 = is_bool( $hook['active'] ?? null ) ? ( $hook['active'] ? 'matched' : 'mismatched' ) : 'unknown';
		$secret_set             = $hook['secret_set'] ?? null;
		$skip_cert_verification = $hook['skip_cert_verification'] ?? null;
		$extra_state            = ! is_bool( $secret_set ) || ! is_bool( $skip_cert_verification )
			? 'unknown'
			: ( ! $secret_set || $skip_cert_verification ? 'mismatched' : 'matched' );
		$endpoint               = null === $url ? 'unknown' : ( null === $callback_url || hash_equals( $callback_url, $url ) ? 'matched' : 'mismatched' );

		return array(
			'id'            => self::extract_hook_id( $hook ),
			'url'           => $url,
			'configuration' => RepositoryWebhookOperationResult::configuration( $endpoint, $events, 'matched', $active ),
			'extra_state'   => $extra_state,
		);
	}

	/** @return array<string, mixed>|null */
	private static function decode_object( string $body ): ?array {
		$raw = json_decode( $body, false, 32, JSON_BIGINT_AS_STRING );
		if ( ! $raw instanceof stdClass ) {
			return null;
		}
		$data = json_decode( $body, true, 32, JSON_BIGINT_AS_STRING );
		return is_array( $data ) ? $data : null;
	}

	/** @return array{hooks: list<array<string, mixed>>, next: ?string}|null */
	private static function decode_hook_page( string $body ): ?array {
		$raw  = json_decode( $body, false, 32, JSON_BIGINT_AS_STRING );
		$data = $raw instanceof stdClass && isset( $raw->values ) && is_array( $raw->values ) ? json_decode( $body, true, 32, JSON_BIGINT_AS_STRING ) : null;
		if ( ! is_array( $data ) || ! is_array( $data['values'] ?? null ) || ! array_is_list( $data['values'] ) ) {
			return null;
		}

		$hooks = array();
		foreach ( $data['values'] as $index => $hook ) {
			if ( ! ( $raw->values[ $index ] ?? null ) instanceof stdClass || ! is_array( $hook ) || null === self::extract_hook_id( $hook ) ) {
				return null;
			}
			$hooks[] = $hook;
		}

		$next = null;
		if ( array_key_exists( 'next', $data ) && null !== $data['next'] ) {
			if ( ! is_string( $data['next'] ) || '' === trim( $data['next'] ) ) {
				return null;
			}
			$next = $data['next'];
		}

		return array(
			'hooks' => $hooks,
			'next'  => $next,
		);
	}

	/**
	 * Losslessly normalize Bitbucket's braced `{uuid}` into a lowercase RFC-4122 `hook_id`.
	 *
	 * @param array<string, mixed>|null $hook
	 */
	private static function extract_hook_id( ?array $hook ): ?string {
		$uuid = is_array( $hook ) ? ( $hook['uuid'] ?? null ) : null;
		return is_string( $uuid ) && 1 === preg_match( self::BRACED_UUID_PATTERN, $uuid, $matches ) ? strtolower( $matches[1] ) : null;
	}

	private static function encode_payload( string $callback_url, #[SensitiveParameter] string $signing_secret ): ?string {
		// Fail closed on invalid UTF-8 before wp_json_encode(), whose sanity check would otherwise strip bytes from $signing_secret.
		if ( 1 !== preg_match( '//u', $callback_url ) || 1 !== preg_match( '//u', $signing_secret ) ) {
			return null;
		}

		$encoded = wp_json_encode(
			array(
				'description'            => self::HOOK_DESCRIPTION,
				'url'                    => $callback_url,
				'active'                 => true,
				'events'                 => array( 'repo:push' ),
				'secret'                 => $signing_secret,
				'skip_cert_verification' => false,
			)
		);

		return is_string( $encoded ) ? $encoded : null;
	}

	private function assert_operation_allowed(): void {
		if ( null === $this->operation_allowed ) {
			return;
		}
		try {
			$allowed = true === ( $this->operation_allowed )();
		} catch ( Throwable ) {
			$allowed = false;
		}
		if ( ! $allowed ) {
			throw new OperationRefused( 'The Bitbucket webhook operation is unavailable.' );
		}
	}

	private function now(): string {
		return ( $this->clock )();
	}
}
