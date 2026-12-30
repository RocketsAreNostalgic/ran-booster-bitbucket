<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.

// Executed by WP-CLI inside an explicitly marked disposable WordPress installation.

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'The installed Bitbucket proof is restricted to WP-CLI.' );
}

$expected_order = getenv( 'RAN_BOOSTER_BITBUCKET_LOAD_ORDER' );
if ( ! in_array( $expected_order, array( 'addon-first', 'core-first' ), true ) ) {
	throw new RuntimeException( 'A supported installed load order is required.' );
}

$expected_version = getenv( 'RAN_BOOSTER_BITBUCKET_VERSION' );
if ( false === $expected_version || '' === $expected_version ) {
	throw new RuntimeException( 'The expected installed Bitbucket version is required.' );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
$plugin_file = WP_PLUGIN_DIR . '/ran-booster-bitbucket/ran-booster-bitbucket.php';
/** @var array<string, string> $plugin_data Installed headers are verified at the external WordPress boundary. */
$plugin_data = get_plugin_data( $plugin_file, false, false );
$expected    = array(
	'Name'            => 'RAN Booster for Bitbucket Cloud',
	'Version'         => $expected_version,
	'UpdateURI'       => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket',
	'RequiresPlugins' => 'ran-booster',
	'RequiresWP'      => '7.0',
	'RequiresPHP'     => '8.3',
);
foreach ( $expected as $key => $value ) {
	if ( ( $plugin_data[ $key ] ?? null ) !== $value ) {
		throw new RuntimeException( 'Unexpected installed Bitbucket header: ' . $key );
	}
}

$active = array_values( get_option( 'active_plugins', array() ) );
$addon  = array_search( 'ran-booster-bitbucket/ran-booster-bitbucket.php', $active, true );
$core   = array_search( 'ran-booster/ran-booster.php', $active, true );
if ( false === $addon || false === $core
	|| ( 'addon-first' === $expected_order && $addon >= $core )
	|| ( 'core-first' === $expected_order && $core >= $addon )
) {
	throw new RuntimeException( 'The installed plugins did not load in the requested order.' );
}

if ( ! defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) || 17 !== RAN_BOOSTER_PROVIDER_API_VERSION
	|| ! defined( 'RAN_BOOSTER_ADDON_API_VERSION' ) || 18 !== RAN_BOOSTER_ADDON_API_VERSION
	|| ! interface_exists( RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader::class )
	|| ! class_exists( RAN\RepositoryProvider\ProviderRegistrationContext::class )
	|| ! class_exists( RAN\Extension\ExtensionMetadata::class )
) {
	throw new RuntimeException( 'The required Core provider contract is unavailable.' );
}

$registration_hook      = $GLOBALS['wp_filter']['ran_booster_register_providers'] ?? null;
$registration_callbacks = array();
foreach ( is_object( $registration_hook ) && is_array( $registration_hook->callbacks ?? null ) ? $registration_hook->callbacks : array() as $callbacks ) {
	foreach ( is_array( $callbacks ) ? $callbacks : array() as $registered ) {
		$callback = is_array( $registered ) ? ( $registered['function'] ?? null ) : null;
		if ( is_array( $callback )
			&& ( $callback[0] ?? null ) instanceof RAN\Booster\Bitbucket\Plugin
			&& 'register_provider' === ( $callback[1] ?? null )
		) {
			$registration_callbacks[] = $callback;
		}
	}
}
if ( 1 !== count( $registration_callbacks ) ) {
	throw new RuntimeException( 'The installed Bitbucket provider callback did not register exactly once.' );
}

$credential_store_scoped  = false;
$delivery_evidence_scoped = false;
$store                    = new class() implements RAN\RepositoryProvider\ProviderCredentialStore {
	public function credential_profiles(): array {
		return array();
	}

	public function credential_material( ?string $id = null ): ?array {
		if ( 'smoke-profile' !== $id ) {
			return null;
		}

		return array(
			'provider'      => 'bb',
			'kind'          => 'api-token',
			'configuration' => array(
				'workspace' => 'rocketsarenostalgic',
				'email'     => 'deploy@example.test',
			),
			'secret'        => 'bitbucket-installed-smoke-token-canary',
		);
	}
};
$registry                 = new RAN\RepositoryProvider\ProviderRegistry(
	array(),
	new RAN\RepositoryProvider\ProviderSecretPolicyCatalog(),
	static function ( RAN\RepositoryProvider\ProviderCode $code ) use ( $store, &$credential_store_scoped ): RAN\RepositoryProvider\ProviderCredentialStore {
		$credential_store_scoped = 'bb' === $code->value;

		return $store;
	},
	static function ( RAN\RepositoryProvider\ProviderCode $code ) use ( &$delivery_evidence_scoped ): RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader {
		$delivery_evidence_scoped = 'bb' === $code->value;

		return new class() implements RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader {
			/** @return RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence */
			public function latest_authenticated_delivery(): RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence {
				return new RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence(
					RAN\RepositoryProvider\ProviderCode::parse( 'bb' ),
					gmdate( 'Y-m-d H:i:s' ),
					true
				);
			}

			public function has_webhook_profile(): bool {
				return true;
			}
		};
	},
	new RAN\RepositoryProvider\ProviderRegistrationContext( static fn (): int => 52_428_800 )
);
if ( ! is_callable( $registration_callbacks[0] ) ) {
	throw new RuntimeException( 'The installed provider registration must be callable.' );
}
$registration_callbacks[0]( $registry );
$registry->seal();
if ( ! $credential_store_scoped || ! $delivery_evidence_scoped || ! $registry->is_sealed() ) {
	throw new RuntimeException( 'The installed provider registration did not receive provider-bound Core readers.' );
}

$providers = array_keys( $registry->all() );
if ( 1 !== count( array_filter( $providers, static fn( string $code ): bool => 'bb' === $code ) ) ) {
	throw new RuntimeException( 'The installed Bitbucket provider did not register exactly once.' );
}
$provider = $registry->get( 'bb' );
$metadata = $provider->get_metadata();
if ( 'bb' !== $metadata->code->value
	|| ! $provider instanceof RAN\RepositoryProvider\RepositoryPathInspector
	|| ! $provider instanceof RAN\RepositoryProvider\RepositoryReleaseSupport
	|| ! $provider instanceof RAN\RepositoryProvider\RepositoryWebhookLifecycle
) {
	throw new RuntimeException( 'The installed Bitbucket provider capability contract is invalid.' );
}
if ( ! $metadata->extension instanceof RAN\Extension\ExtensionMetadata
	|| $expected_version !== $metadata->extension->version
	|| 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket' !== $metadata->extension->homepage_url
	|| 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues' !== $metadata->extension->support_url
	|| '0 0 24 24' !== $metadata->extension->icon_view_box
	|| '#1868db' !== $metadata->extension->primary_color
	|| '#10364e' !== $metadata->extension->secondary_color
	|| null !== $metadata->extension->icon_paths
	|| 'https://support.atlassian.com/bitbucket-cloud/docs/deploy-build-artifacts-to-bitbucket-downloads/' !== $metadata->admin?->setup?->releases_documentation_url
) {
	throw new RuntimeException( 'The installed Bitbucket provider metadata contract is invalid.' );
}

$webhooks   = $registry->require_capability( 'bb', RAN\RepositoryProvider\WebhookNormalizer::class );
$diagnostic = $webhooks->diagnose_webhook_readiness();
if ( RAN\RepositoryProvider\ProviderDiagnosticResult::PASSED !== $diagnostic->status
	|| 'bb.webhook.delivery_verified' !== $diagnostic->code
) {
	throw new RuntimeException( 'The installed Bitbucket authenticated-delivery diagnostic is unavailable.' );
}

$webhook_lifecycle = $registry->require_capability( 'bb', RAN\RepositoryProvider\RepositoryWebhookLifecycle::class );
$ping_requests     = 0;
$ping_guard        = static function ( mixed $response, array $arguments, string $url ) use ( &$ping_requests ): mixed {
	unset( $arguments, $url );
	++$ping_requests;

	return $response;
};
add_filter( 'pre_http_request', $ping_guard, 10, 3 );
try {
	$ping_result = $webhook_lifecycle->ping(
		'{5a314489-3bbb-4914-9568-01ee989751e1}',
		'rocketsarenostalgic/ran-booster-fixture-public-plugin',
		'https://example.test/wp-json/ran-booster/v1/webhooks/bb',
		'smoke-profile'
	);
} finally {
	remove_filter( 'pre_http_request', $ping_guard, 10 );
}
if ( 0 !== $ping_requests || 'failed' !== $ping_result->state() || 'ping_unsupported' !== $ping_result->code() ) {
	throw new RuntimeException( 'The installed Bitbucket webhook lifecycle ping contract is invalid.' );
}

$allowed_hooks = array(
	'ran_booster_register_providers',
	'ran_booster_documentation_sections_after_provider_bb',
	'admin_notices',
);
$owned_hooks   = array();
foreach ( $GLOBALS['wp_filter'] as $hook_name => $hook ) {
	foreach ( is_object( $hook ) && is_array( $hook->callbacks ?? null ) ? $hook->callbacks : array() as $callbacks ) {
		foreach ( is_array( $callbacks ) ? $callbacks : array() as $registered ) {
			$callback = is_array( $registered ) ? ( $registered['function'] ?? null ) : null;
			if ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof RAN\Booster\Bitbucket\Plugin ) {
				$owned_hooks[] = (string) $hook_name;
			}
		}
	}
}
sort( $owned_hooks );
$expected_hooks = $allowed_hooks;
sort( $expected_hooks );
if ( $owned_hooks !== $expected_hooks ) {
	throw new RuntimeException( 'The installed Bitbucket add-on owns an unexpected WordPress hook.' );
}

$requests  = 0;
$transport = static function ( mixed $response, array $arguments, string $url ) use ( &$requests ): array {
	unset( $response );
	$expected_url = 'https://api.bitbucket.org/2.0/repositories/rocketsarenostalgic/ran-booster-fixture-public-plugin?fields=uuid%2Cfull_name%2Cis_private%2Cmainbranch.name';
	if ( $url !== $expected_url
		|| 0 !== ( $arguments['redirection'] ?? null )
		|| 262145 !== ( $arguments['limit_response_size'] ?? null )
		|| true !== ( $arguments['reject_unsafe_urls'] ?? null )
		|| 'application/json' !== ( $arguments['headers']['Accept'] ?? null )
		|| 'RAN-Booster' !== ( $arguments['headers']['User-Agent'] ?? null )
		|| isset( $arguments['headers']['Authorization'] )
	) {
		throw new RuntimeException( 'The controlled operation requested an unexpected URL.' );
	}
	++$requests;

	return array(
		'headers'  => array(),
		'body'     => wp_json_encode(
			array(
				'uuid'       => '{5a314489-3bbb-4914-9568-01ee989751e1}',
				'full_name'  => 'rocketsarenostalgic/ran-booster-fixture-public-plugin',
				'is_private' => false,
				'mainbranch' => array( 'name' => 'main' ),
			)
		),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $transport, 10, 3 );
try {
	$repository = $provider->resolve_repository(
		new RAN\RepositoryProvider\RepositoryLookupRequest(
			'rocketsarenostalgic/ran-booster-fixture-public-plugin',
			null,
			true
		)
	);
} finally {
	remove_filter( 'pre_http_request', $transport, 10 );
}

if ( 1 !== $requests
	|| 'rocketsarenostalgic/ran-booster-fixture-public-plugin' !== $repository->locator
	|| '{5a314489-3bbb-4914-9568-01ee989751e1}' !== $repository->provider_repository_id
	|| $repository->private
	|| 'main' !== $repository->default_branch
) {
	throw new RuntimeException( 'The controlled installed provider operation failed.' );
}

$sections = apply_filters(
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- This fixture exercises the exact foreign WordPress/Core contract name.
	'ran_booster_documentation_sections_after_provider_bb',
	array(),
	admin_url( 'admin.php?page=ran-booster&tab=documentation' ),
	'site'
);
$section_ids = array_values(
	array_filter(
		array_map(
			static fn ( mixed $section ): ?string => is_array( $section ) && is_string( $section['id'] ?? null ) ? $section['id'] : null,
			is_array( $sections ) ? $sections : array()
		)
	)
);
sort( $section_ids );
if ( array(
	'ran-booster-documentation-bitbucket-cloud',
	'ran-booster-repository-webhook-management-guide-bb',
) !== $section_ids ) {
	throw new RuntimeException( 'The installed Bitbucket documentation contribution is unavailable.' );
}

$release_zip_temp = wp_tempnam( 'ran-booster-bitbucket-smoke.zip' );
if ( '' === $release_zip_temp ) {
	throw new RuntimeException( 'Unable to allocate temporary release smoke archive.' );
}
$release_zip = new ZipArchive();
if ( true !== $release_zip->open( $release_zip_temp, ZipArchive::OVERWRITE ) ) {
	wp_delete_file( $release_zip_temp );
	throw new RuntimeException( 'Unable to create temporary release smoke archive.' );
}
$release_zip->addFromString(
	'ran-booster-fixture-public-plugin/ran-booster-fixture-public-plugin.php',
	"<?php\n/**\n * Plugin Name: RAN Booster Fixture Public Plugin\n * Version: 1.0.0\n * Update URI: https://bitbucket.org/rocketsarenostalgic/ran-booster-fixture-public-plugin\n * Requires at least: 7.0\n * Requires PHP: 8.3\n */\n"
);
$release_zip->close();
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local temporary smoke archive bytes.
$release_payload = file_get_contents( $release_zip_temp );
wp_delete_file( $release_zip_temp );
if ( ! is_string( $release_payload ) || '' === $release_payload ) {
	throw new RuntimeException( 'Unable to read temporary release smoke archive bytes.' );
}
$release_payload_bytes = strlen( $release_payload );
$release_s3_url        = 'https://bbuseruploads.s3.amazonaws.com/5a314489-3bbb-4914-9568-01ee989751e1/downloads/asset-id/ran-booster-fixture-public-plugin-1.0.0.zip?Signature=test&Expires=' . ( time() + 3600 );
$release_hops          = array();
$release_transport     = static function ( mixed $response, array $arguments, string $url ) use ( &$release_hops, $release_payload, $release_payload_bytes, $release_s3_url ): array {
	unset( $response );
	$headers = is_array( $arguments['headers'] ?? null ) ? $arguments['headers'] : array();
	if ( 'https://api.bitbucket.org/2.0/repositories/rocketsarenostalgic/ran-booster-fixture-public-plugin/refs/tags/v1.0.0?fields=name%2Ctarget.hash%2Ctarget.repository.uuid%2Ctarget.repository.full_name' === $url ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'name'   => 'v1.0.0',
					'target' => array(
						'hash'       => '0123456789abcdef0123456789abcdef01234567',
						'repository' => array(
							'uuid'      => '{5a314489-3bbb-4914-9568-01ee989751e1}',
							'full_name' => 'rocketsarenostalgic/ran-booster-fixture-public-plugin',
						),
					),
				)
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
	if ( 'https://api.bitbucket.org/2.0/repositories/rocketsarenostalgic/ran-booster-fixture-public-plugin/downloads?pagelen=100&fields=values.name%2Cvalues.size%2Cvalues.created_on%2Cnext' === $url ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'values' => array(
						array(
							'name'       => 'ran-booster-fixture-public-plugin-1.0.0.zip',
							'size'       => $release_payload_bytes,
							'created_on' => '2026-08-10T12:30:00Z',
						),
					),
				)
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
	if ( 'https://api.bitbucket.org/2.0/repositories/rocketsarenostalgic/ran-booster-fixture-public-plugin/downloads/ran-booster-fixture-public-plugin-1.0.0.zip' === $url ) {
		$auth = is_string( $headers['Authorization'] ?? null ) ? $headers['Authorization'] : '';
		if ( ! str_starts_with( $auth, 'Basic ' ) ) {
			throw new RuntimeException( 'Expected Hop-1 Basic authorization on Bitbucket download request.' );
		}
		$release_hops[] = 'api';

		return array(
			'headers'  => array(
				'location' => $release_s3_url,
			),
			'body'     => '',
			'response' => array(
				'code'    => 302,
				'message' => 'Found',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
	if ( $release_s3_url === $url ) {
		foreach ( array_keys( $headers ) as $header_name ) {
			if ( 'authorization' === strtolower( (string) $header_name ) ) {
				throw new RuntimeException( 'Authorization header leaked onto Bitbucket S3 redirect hop.' );
			}
		}
		$target_file = is_string( $arguments['filename'] ?? null ) ? $arguments['filename'] : '';
		if ( '' === $target_file ) {
			throw new RuntimeException( 'Expected updater download stream filename on S3 redirect hop.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Populate the updater's own streamed temp target inside the controlled pre_http_request smoke double.
		file_put_contents( $target_file, $release_payload );
		$release_hops[] = 's3';

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => $target_file,
		);
	}

	throw new RuntimeException( 'Unexpected URL during Bitbucket release download smoke test: ' . $url );
};
add_filter( 'pre_http_request', $release_transport, 10, 3 );
try {
	$release_reference = new RAN\RepositoryProvider\RepositoryReference(
		'rocketsarenostalgic/ran-booster-fixture-public-plugin',
		'{5a314489-3bbb-4914-9568-01ee989751e1}',
		true,
		'smoke-profile'
	);
	$updater_bootstrap = WP_PLUGIN_DIR . '/ran-booster/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
	$updater_registrar = require $updater_bootstrap;
	if ( ! is_object( $updater_registrar ) ) {
		throw new RuntimeException( 'Core release updater registrar is unavailable.' );
	}
	$with_release_source = array( $updater_registrar, 'with_release_source' );
	if ( ! is_callable( $with_release_source ) ) {
		throw new RuntimeException( 'Core release updater does not support custom release sources.' );
	}
	$configured_updater = $with_release_source(
		'bb',
		'https://bitbucket.org',
		static fn (): array => array(
			'ok'         => true,
			'candidates' => array(),
		),
		static function ( string $release_identity, ?string $expected_tag ) use ( $provider, $release_reference ): array {
			$resolved                    = $provider->resolve_release( $release_reference, $release_identity, $expected_tag );
			$resolved['assurance_facts'] = array_intersect_key(
				$resolved['assurance_facts'],
				array(
					'publication_immutable' => true,
					'provenance_verified'   => true,
				)
			);

			return array( 'ok' => true ) + $resolved;
		},
		$provider->expected_update_uri( $release_reference )
	);
	$releases_factory   = is_object( $configured_updater ) ? array( $configured_updater, 'releases' ) : null;
	if ( ! is_callable( $releases_factory ) ) {
		throw new RuntimeException( 'Core release updater prospective releases handle is unavailable.' );
	}
	$release_handle  = $releases_factory(
		'plugin',
		$release_reference->locator,
		(string) $release_reference->provider_repository_id,
		'bb',
		'stable'
	);
	$inspect_release = is_object( $release_handle ) ? array( $release_handle, 'inspect' ) : null;
	if ( ! is_callable( $inspect_release ) ) {
		throw new RuntimeException( 'Core release updater inspect method is unavailable.' );
	}
	$inspected = $inspect_release( 'v1.0.0', 'v1.0.0' );
	if ( ! is_array( $inspected )
		|| true !== ( $inspected['ok'] ?? null )
		|| 'release_inspected' !== ( $inspected['code'] ?? null )
		|| array( 'api', 's3' ) !== $release_hops
		|| ! is_array( $inspected['value'] ?? null )
		|| '1.0.0' !== ( $inspected['value']['version'] ?? null )
	) {
		throw new RuntimeException(
			'Bitbucket release download S3 redirect or updater inspection failed: ' . wp_json_encode( $inspected )
		);
	}
} finally {
	remove_filter( 'pre_http_request', $release_transport, 10 );
}

WP_CLI::success( 'Installed Bitbucket identity, load order, provider contract, authenticated-delivery diagnostic, controlled operation and release S3 redirect passed.' );
