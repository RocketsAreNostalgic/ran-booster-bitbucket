<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.

declare(strict_types=1);

$fixture_mode = $argv[1] ?? '';

if ( ! in_array( $fixture_mode, array( 'provider-sixteen-addon-eighteen', 'provider-sixteen-addon-eighteen-addon-first', 'provider-fifteen-addon-eighteen', 'provider-fifteen-addon-eighteen-addon-first', 'absent', 'absent-unprivileged', 'provider-eighteen-addon-eighteen-unprivileged', 'provider-eighteen-addon-eighteen-no-options', 'provider-eighteen-addon-seventeen', 'provider-thirteen-addon-eighteen', 'provider-thirteen-addon-eighteen-addon-first', 'provider-fourteen-addon-eighteen', 'provider-fourteen-addon-eighteen-addon-first', 'provider-seventeen-addon-seventeen', 'provider-seventeen-addon-seventeen-addon-first', 'provider-sixteen-addon-seventeen', 'provider-sixteen-addon-seventeen-addon-first', 'provider-eighteen-addon-eighteen', 'provider-eighteen-addon-eighteen-addon-first', 'provider-seventeen-addon-nineteen', 'provider-seventeen-addon-nineteen-addon-first', 'compatible', 'compatible-core-first', 'compatible-addon-first', 'unsupported-multisite', 'inactive' ), true ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI reports diagnostics to its standard stream without WordPress.
	fwrite( STDERR, "A valid lifecycle mode is required.\n" );
	exit( 2 );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- This fixture exercises the exact foreign WordPress/Core contract name.
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['ran_booster_bitbucket_fixture_actions'] = array();
$GLOBALS['ran_booster_bitbucket_fixture_filters'] = array();
// Observe every implementation autoload attempt, including unsuccessful requests.
$implementation_load_attempts = 0;
spl_autoload_register(
	static function ( string $class_name ) use ( &$implementation_load_attempts ): void {
		if ( str_starts_with( $class_name, 'RAN\\Booster\\Bitbucket\\' ) && 'RAN\\Booster\\Bitbucket\\Plugin' !== $class_name ) {
			++$implementation_load_attempts;
		}
	},
	true,
	true
);
$add_on_loaded                      = false;
$markers_defined_when_add_on_loaded = null;
$compatible_modes                   = array( 'compatible', 'compatible-core-first', 'compatible-addon-first', 'unsupported-multisite' );
$incompatible_modes                 = array( 'provider-sixteen-addon-eighteen', 'provider-sixteen-addon-eighteen-addon-first', 'provider-fifteen-addon-eighteen', 'provider-fifteen-addon-eighteen-addon-first', 'provider-eighteen-addon-eighteen', 'provider-eighteen-addon-eighteen-addon-first', 'provider-eighteen-addon-eighteen-unprivileged', 'provider-eighteen-addon-eighteen-no-options', 'provider-eighteen-addon-seventeen', 'provider-seventeen-addon-nineteen', 'provider-seventeen-addon-nineteen-addon-first', 'provider-thirteen-addon-eighteen', 'provider-thirteen-addon-eighteen-addon-first', 'provider-fourteen-addon-eighteen', 'provider-fourteen-addon-eighteen-addon-first', 'provider-seventeen-addon-seventeen', 'provider-seventeen-addon-seventeen-addon-first', 'provider-sixteen-addon-seventeen', 'provider-sixteen-addon-seventeen-addon-first' );
$add_on_first_modes                 = array( 'provider-sixteen-addon-eighteen-addon-first', 'provider-fifteen-addon-eighteen-addon-first', 'provider-eighteen-addon-eighteen-addon-first', 'provider-seventeen-addon-nineteen-addon-first', 'compatible-addon-first', 'provider-thirteen-addon-eighteen-addon-first', 'provider-fourteen-addon-eighteen-addon-first', 'provider-seventeen-addon-seventeen-addon-first', 'provider-sixteen-addon-seventeen-addon-first' );
$core_backed_modes                  = array_merge( $compatible_modes, $incompatible_modes );
$load_add_on                        = static function () use ( &$add_on_loaded, &$markers_defined_when_add_on_loaded ): void {
	$markers_defined_when_add_on_loaded = defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' )
		&& defined( 'RAN_BOOSTER_ADDON_API_VERSION' )
		&& defined( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' );
	require dirname( __DIR__, 2 ) . '/ran-booster-bitbucket.php';
	$add_on_loaded = true;
};

/** @param callable $callback */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	unset( $priority, $accepted_args );
	$GLOBALS['ran_booster_bitbucket_fixture_actions'][ $hook ][] = $callback;
}

/** @param callable $callback */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	unset( $priority, $accepted_args );
	$GLOBALS['ran_booster_bitbucket_fixture_filters'][ $hook ][] = $callback;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function esc_html__( string $text ): string {
	return $text;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function __( string $text ): string {
	return $text;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function esc_html_e( string $text ): void {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixture implements the foreign escaping function itself; return its controlled stand-in output.
	echo $text;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function esc_attr_e( string $text ): void {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixture implements the foreign escaping function itself; return its controlled stand-in output.
	echo htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function esc_url( string $url ): string {
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}

/**
 * @param array<string, array<string, mixed>> $allowed_html Allowed HTML tags.
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function wp_kses( string $content, array $allowed_html ): string {
	$tags = implode( '', array_map( static fn ( string $tag ): string => '<' . $tag . '>', array_keys( $allowed_html ) ) );

	return strip_tags( $content, $tags );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function admin_url( string $path ): string {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function current_user_can( string $capability ): bool {
	$mode = $GLOBALS['ran_booster_bitbucket_fixture_mode'] ?? '';
	if ( 'activate_plugins' === $capability ) {
		return ! in_array( $mode, array( 'absent-unprivileged', 'provider-eighteen-addon-eighteen-unprivileged' ), true );
	}
	if ( 'manage_options' === $capability ) {
		return ! in_array( $mode, array( 'absent-unprivileged', 'provider-eighteen-addon-eighteen-unprivileged', 'provider-eighteen-addon-eighteen-no-options' ), true );
	}

	return false;
}

/** @return array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|false */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function wp_parse_url( string $url ): array|false {
	return parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WordPress fixture stand-in.
}

/**
 * @param array<string, mixed> $arguments HTTP options supplied by the provider.
 * @return array{response: array{code: int}, body: string}
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function wp_remote_get( string $url, array $arguments ): array {
	unset( $url, $arguments );
	++$GLOBALS['ran_booster_bitbucket_fixture_remote_calls'];

	return array(
		'response' => array( 'code' => 200 ),
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone fixture produces machine-readable JSON without WordPress.
		'body'     => json_encode(
			array(
				'uuid'       => '{controlled-repository}',
				'full_name'  => 'example/reference-plugin',
				'is_private' => false,
				'mainbranch' => array( 'name' => 'main' ),
			),
			JSON_THROW_ON_ERROR
		),
	);
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function is_wp_error( mixed $value ): bool {
	unset( $value );

	return false;
}

/** @param array{response: array{code: int}, body: string} $response Controlled fixture HTTP response. */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function wp_remote_retrieve_response_code( array $response ): int {
	return (int) $response['response']['code'];
}

/** @param array{response: array{code: int}, body: string} $response Controlled fixture HTTP response. */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function wp_remote_retrieve_body( array $response ): string {
	return (string) $response['body'];
}

/** @param array{response: array{code: int}, body: string} $response Controlled fixture HTTP response. */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- This fixture exercises the exact foreign WordPress/Core contract name.
function wp_remote_retrieve_header( array $response, string $header ): string {
	unset( $response, $header );

	return '';
}

$GLOBALS['ran_booster_bitbucket_fixture_mode']         = $fixture_mode;
$GLOBALS['ran_booster_bitbucket_fixture_remote_calls'] = 0;

if ( in_array( $fixture_mode, $core_backed_modes, true ) ) {
	$core_root     = getenv( 'RAN_BOOSTER_CORE_PATH' );
	$core_root     = false === $core_root || '' === $core_root
		? dirname( __DIR__, 3 ) . '/ran-booster'
		: rtrim( $core_root, '/\\' );
	$core_autoload = $core_root . '/autoload.php';

	if ( ! is_file( $core_autoload ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI reports diagnostics to its standard stream without WordPress.
		fwrite( STDERR, "The exact certified RAN Booster production source is required.\n" );
		exit( 3 );
	}

	if ( in_array( $fixture_mode, $add_on_first_modes, true ) ) {
		$load_add_on();
	}

	$core_vendor_autoload = getenv( 'RAN_BOOSTER_CORE_VENDOR_AUTOLOAD' );
	if ( false !== $core_vendor_autoload && '' !== $core_vendor_autoload ) {
		require $core_vendor_autoload;
	}
	require $core_autoload;
	$api_versions = match ( $fixture_mode ) {
		'provider-eighteen-addon-eighteen', 'provider-eighteen-addon-eighteen-addon-first', 'provider-eighteen-addon-eighteen-unprivileged', 'provider-eighteen-addon-eighteen-no-options' => array( 18, 18 ),
		'provider-eighteen-addon-seventeen' => array( 18, 17 ),
		'provider-sixteen-addon-eighteen', 'provider-sixteen-addon-eighteen-addon-first' => array( 16, 18 ),
		'provider-fifteen-addon-eighteen', 'provider-fifteen-addon-eighteen-addon-first' => array( 15, 18 ),
		'provider-seventeen-addon-nineteen', 'provider-seventeen-addon-nineteen-addon-first' => array( 17, 19 ),
		'provider-fourteen-addon-eighteen', 'provider-fourteen-addon-eighteen-addon-first' => array( 14, 18 ),
		'provider-seventeen-addon-seventeen', 'provider-seventeen-addon-seventeen-addon-first' => array( 17, 17 ),
		'provider-sixteen-addon-seventeen', 'provider-sixteen-addon-seventeen-addon-first' => array( 16, 17 ),
		'provider-thirteen-addon-eighteen', 'provider-thirteen-addon-eighteen-addon-first' => array( 13, 18 ),
		default => array( 17, 18 ),
	};
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- This fixture exercises the exact foreign WordPress/Core contract name.
	define( 'RAN_BOOSTER_PROVIDER_API_VERSION', $api_versions[0] );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- This fixture exercises the exact foreign WordPress/Core contract name.
	define( 'RAN_BOOSTER_ADDON_API_VERSION', $api_versions[1] );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- This fixture exercises the exact foreign WordPress/Core contract name.
	define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );
}

if ( 'unsupported-multisite' === $fixture_mode ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- This fixture exercises the exact foreign WordPress/Core contract name.
	define( 'RAN_BOOSTER_RUNTIME_MODE', 'multisite_unsupported' );
}

if ( 'inactive' !== $fixture_mode && ! $add_on_loaded ) {
	$load_add_on();
}

$callbacks                   = $GLOBALS['ran_booster_bitbucket_fixture_actions']['ran_booster_register_providers'] ?? array();
$documentation_filters       = $GLOBALS['ran_booster_bitbucket_fixture_filters']['ran_booster_documentation_sections_after_provider_bb'] ?? array();
$admin_interaction_callbacks = $GLOBALS['ran_booster_bitbucket_fixture_actions']['ran_booster_admin_interaction_ready'] ?? array();
$notice_callbacks            = $GLOBALS['ran_booster_bitbucket_fixture_actions']['admin_notices'] ?? array();
$documentation_sections      = array();
$documentation               = '';
$notice                      = '';
if ( array() !== $documentation_filters ) {
	$documentation_sections = $documentation_filters[0]( array(), 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation', 'site' );
	if ( array() !== $documentation_sections ) {
		ob_start();
		$documentation_sections[0]['content']();
		$documentation = (string) ob_get_clean();
	}
}

if ( array() !== $notice_callbacks ) {
	ob_start();
	$notice_callbacks[0]();
	$notice = (string) ob_get_clean();
}
$result = array(
	'provider_callbacks'                 => count( $callbacks ),
	'documentation_filters'              => count( $documentation_filters ),
	'documentation_sections'             => count( $documentation_sections ),
	'documentation'                      => $documentation,
	'compatibility_notice'               => $notice,
	'admin_interaction_callbacks'        => count( $admin_interaction_callbacks ),
	'admin_interaction_api_version'      => defined( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' )
		? RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION
		: null,
	'markers_defined_when_loaded'        => $markers_defined_when_add_on_loaded,
	'provider_loaded'                    => class_exists( 'RAN\\Booster\\Bitbucket\\BitbucketProvider', false ),
	'registered'                         => false,
	'provider_code'                      => '',
	'credential_store_was_scoped'        => false,
	'delivery_evidence_was_scoped'       => false,
	'owner_requires_managed_target'      => false,
	'navigation_slot'                    => 0,
	'credential_store_reads'             => 0,
	'implements_release_capabilities'    => array(),
	'implements_webhook_lifecycle'       => false,
	'credential_fields_host_determining' => array(),
	'credential_kind_short_labels'       => array(),
	'releases_documentation_url'         => null,
	'extension_version'                  => null,
	'extension_homepage_url'             => null,
	'extension_support_url'              => null,
	'extension_icon_view_box'            => null,
	'extension_primary_color'            => null,
	'extension_secondary_color'          => null,
	'extension_icon_paths_is_null'       => false,
	'extension_icon_path_count'          => 0,
	'remote_calls'                       => 0,
	'operation_locator'                  => '',
);

if ( in_array( $fixture_mode, $core_backed_modes, true ) ) {
	$store    = new class() implements \RAN\RepositoryProvider\ProviderCredentialStore {
		public int $reads = 0;

		public function credential_profiles(): array {
			++$this->reads;

			return array();
		}

		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Preserve the ProviderCredentialStore foreign credential_material parameter signature in this inert test double.
		public function credential_material( ?string $id = null ): ?array {
			++$this->reads;

			return null;
		}
	};
	$registry = new \RAN\RepositoryProvider\ProviderRegistry(
		array(),
		new \RAN\RepositoryProvider\ProviderSecretPolicyCatalog(),
		static function ( \RAN\RepositoryProvider\ProviderCode $code ) use ( $store, &$result ): \RAN\RepositoryProvider\ProviderCredentialStore {
			$result['credential_store_was_scoped'] = 'bb' === $code->value;

			return $store;
		},
		static function ( \RAN\RepositoryProvider\ProviderCode $code ) use ( &$result ): \RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader {
			$result['delivery_evidence_was_scoped'] = 'bb' === $code->value;

			return new class() implements \RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader {
				public function latest_authenticated_delivery(): ?\RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence {
					return null;
				}

				public function has_webhook_profile(): bool {
					return false;
				}
			};
		},
		new \RAN\RepositoryProvider\ProviderRegistrationContext( static fn (): int => 52_428_800 )
	);

	$callbacks[0]( $registry );
	$result['registered'] = array_key_exists( 'bb', $registry->all() );
	if ( $result['registered'] ) {
		$provider                                  = $registry->get( 'bb' );
		$metadata                                  = $provider->get_metadata();
		$result['provider_code']                   = $metadata->code->value;
		$result['owner_requires_managed_target']   = $metadata->admin?->get_webhook_scope( 'owner' )->requires_managed_target ?? false;
		$result['navigation_slot']                 = $metadata->admin?->navigation->slot ?? 0;
		$result['implements_release_capabilities'] = array(
			$provider instanceof \RAN\RepositoryProvider\RepositoryReleaseSupport,
		);
		$result['implements_webhook_lifecycle']    = $provider instanceof \RAN\RepositoryProvider\RepositoryWebhookLifecycle;
		$host_determining                          = array();
		$kind_short_labels                         = array();
		foreach ( $metadata->admin->credential_kinds ?? array() as $kind ) {
			$kind_short_labels[ $kind->code ] = $kind->short_label;
			foreach ( $kind->fields as $field ) {
				$host_determining[ $field->key ] = $field->host_determining;
			}
		}
		$result['credential_fields_host_determining'] = $host_determining;
		$result['credential_kind_short_labels']       = $kind_short_labels;
		$result['releases_documentation_url']         = $metadata->admin?->setup?->releases_documentation_url;
		$result['extension_version']                  = $metadata->extension?->version;
		$result['extension_homepage_url']             = $metadata->extension?->homepage_url;
		$result['extension_support_url']              = $metadata->extension?->support_url;
		$result['extension_icon_view_box']            = $metadata->extension?->icon_view_box;
		$result['extension_primary_color']            = $metadata->extension?->primary_color;
		$result['extension_secondary_color']          = $metadata->extension?->secondary_color;
		$result['extension_icon_paths_is_null']       = null === $metadata->extension?->icon_paths;
		$result['extension_icon_path_count']          = is_array( $metadata->extension?->icon_paths )
			? count( $metadata->extension->icon_paths )
			: 0;
		$repository                                   = $provider->resolve_repository(
			new \RAN\RepositoryProvider\RepositoryLookupRequest( 'example/reference-plugin', null, true )
		);
		$result['operation_locator']                  = $repository->locator;
	}
	$result['credential_store_reads'] = $store->reads;
} elseif ( array() !== $callbacks ) {
	$callbacks[0]( new stdClass() );
}

$result['provider_loaded']              = class_exists( 'RAN\\Booster\\Bitbucket\\BitbucketProvider', false );
$result['implementation_load_attempts'] = $implementation_load_attempts;
$result['remote_calls']                 = $GLOBALS['ran_booster_bitbucket_fixture_remote_calls'];

// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone fixture produces machine-readable JSON without WordPress.
echo json_encode( $result, JSON_THROW_ON_ERROR );
