<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;

/**
 * Stateless composition root for registering the Bitbucket Cloud provider with RAN Booster.
 */
final class Plugin {

	private const SUPPORTED_PROVIDER_API = 16;
	private const SUPPORTED_ADDON_API    = 18;

	public static function boot(): void {
		$plugin = new self();

		add_action( 'ran_booster_register_providers', array( $plugin, 'register_provider' ) );
		add_filter( 'ran_booster_documentation_sections_after_provider_bb', array( $plugin, 'documentation_sections' ), 10, 3 );
		add_action( 'admin_notices', array( $plugin, 'render_compatibility_notice' ) );
	}

	public function register_provider( object $registry ): void {
		if ( ! self::has_compatible_core() || ! $registry instanceof ProviderRegistry ) {
			return;
		}

		$registry->register_with_credential_store(
			'bb',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				ProviderRegistrationContext $registration_context
			): RepositoryProvider {
				unset( $registration_context );
				$api      = new BitbucketApiClient();
				$loader   = new BitbucketCredentialLoader( $credentials );
				$browser  = new BitbucketRepositoryBrowser( $loader, $api );
				$archives = new BitbucketArchivePreparer( $loader, $api );
				$webhooks = new BitbucketWebhookNormalizer( $delivery_evidence );

				return new BitbucketProvider(
					new BitbucketCredentialValidator( $loader, $api ),
					$browser,
					$archives,
					$webhooks
				);
			}
		);
	}

	/**
	 * @param array<int, array{id: string, summary: string, content: callable}> $sections
	 * @return array<int, array{id: string, summary: string, content: callable}>
	 */
	public function documentation_sections( array $sections, string $documentation_url, string $scope ): array {
		if ( ! self::has_compatible_core() ) {
			return $sections;
		}

		unset( $documentation_url, $scope );
		$sections[] = array(
			'id'      => 'ran-booster-documentation-bitbucket-cloud',
			'summary' => __( 'Bitbucket Cloud add-on', 'ran-booster-bitbucket' ),
			'content' => static function (): void {
				require dirname( __DIR__, 2 ) . '/views/documentation.php';
			},
		);

		return $sections;
	}

	public function render_compatibility_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) || self::has_compatible_core() ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>'
			. wp_kses(
				self::compatibility_notice_html(),
				array(
					'a' => array(
						'href' => array(),
					),
				)
			)
			. '</p></div>';
	}

	private static function compatibility_notice_html(): string {
		$plugins_booster_link = self::notice_link(
			'plugins.php?s=' . rawurlencode( 'RAN Booster' ),
			__( 'Open Plugins', 'ran-booster-bitbucket' )
		);

		if ( defined( 'RAN_BOOSTER_RUNTIME_MODE' ) && 'single_site_supported' !== constant( 'RAN_BOOSTER_RUNTIME_MODE' ) ) {
			return sprintf(
				/* translators: %s: link to the Plugins screen filtered to RAN Booster. */
				__( "RAN Booster Bitbucket Cloud is paused because RAN Booster isn't running in a supported runtime mode (single-site WordPress required). %s", 'ran-booster-bitbucket' ),
				$plugins_booster_link
			);
		}

		$has_provider_api = defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' );
		$has_addon_api    = defined( 'RAN_BOOSTER_ADDON_API_VERSION' );

		if ( ! $has_provider_api && ! $has_addon_api ) {
			return sprintf(
				/* translators: %s: link to the Plugins screen filtered to RAN Booster. */
				__( "RAN Booster Bitbucket Cloud is paused because RAN Booster isn't running. %s", 'ran-booster-bitbucket' ),
				$plugins_booster_link
			);
		}

		$provider_api = $has_provider_api ? constant( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) : null;
		$addon_api    = $has_addon_api ? constant( 'RAN_BOOSTER_ADDON_API_VERSION' ) : null;
		$gates        = self::mismatched_api_gates( $provider_api, $addon_api );
		$gate_summary = implode( '; ', $gates );

		$extensions_link = self::notice_link(
			'admin.php?page=ran-booster-extensions',
			__( 'Open Extensions', 'ran-booster-bitbucket' )
		);

		$has_newer_core  = ( is_int( $provider_api ) && self::SUPPORTED_PROVIDER_API < $provider_api )
			|| ( is_int( $addon_api ) && self::SUPPORTED_ADDON_API < $addon_api );
		$has_older_core  = ( is_int( $provider_api ) && self::SUPPORTED_PROVIDER_API > $provider_api )
			|| ( is_int( $addon_api ) && self::SUPPORTED_ADDON_API > $addon_api );
		$has_missing_api = ! is_int( $provider_api ) || ! is_int( $addon_api );

		if ( $has_newer_core && ! $has_older_core && ! $has_missing_api ) {
			$plugins_addon_link = self::notice_link(
				'plugins.php?s=' . rawurlencode( 'RAN Booster Bitbucket Cloud' ),
				__( 'Open Plugins', 'ran-booster-bitbucket' )
			);

			return sprintf(
				/* translators: 1: mismatched API requirement summary, 2: link to RAN Booster Extensions, 3: link to Plugins filtered to RAN Booster Bitbucket Cloud. */
				__( 'RAN Booster Bitbucket Cloud needs an update to match this version of RAN Booster (%1$s). %2$s · %3$s', 'ran-booster-bitbucket' ),
				esc_html( $gate_summary ),
				$extensions_link,
				$plugins_addon_link
			);
		}

		if ( $has_older_core && ! $has_newer_core && ! $has_missing_api ) {
			return sprintf(
				/* translators: 1: mismatched API requirement summary, 2: link to RAN Booster Extensions, 3: link to Plugins filtered to RAN Booster. */
				__( 'RAN Booster needs an update for RAN Booster Bitbucket Cloud (%1$s). %2$s · %3$s', 'ran-booster-bitbucket' ),
				esc_html( $gate_summary ),
				$extensions_link,
				$plugins_booster_link
			);
		}

		return sprintf(
			/* translators: 1: mismatched API requirement summary, 2: link to RAN Booster Extensions, 3: link to Plugins filtered to RAN Booster. */
			__( 'RAN Booster Bitbucket Cloud is not compatible with this version of RAN Booster (%1$s). %2$s · %3$s', 'ran-booster-bitbucket' ),
			esc_html( $gate_summary ),
			$extensions_link,
			$plugins_booster_link
		);
	}

	/** @return list<string> */
	private static function mismatched_api_gates( mixed $provider_api, mixed $addon_api ): array {
		$gates = array();

		if ( self::SUPPORTED_PROVIDER_API !== $provider_api ) {
			$gates[] = is_int( $provider_api )
				? sprintf(
					/* translators: 1: required Provider API version, 2: installed RAN Booster Provider API version. */
					__( 'requires Provider API %1$d, RAN Booster provides %2$d', 'ran-booster-bitbucket' ),
					self::SUPPORTED_PROVIDER_API,
					$provider_api
				)
				: sprintf(
					/* translators: %d: required Provider API version. */
					__( 'requires Provider API %d', 'ran-booster-bitbucket' ),
					self::SUPPORTED_PROVIDER_API
				);
		}

		if ( self::SUPPORTED_ADDON_API !== $addon_api ) {
			$gates[] = is_int( $addon_api )
				? sprintf(
					/* translators: 1: required Add-on API version, 2: installed RAN Booster Add-on API version. */
					__( 'requires Add-on API %1$d, RAN Booster provides %2$d', 'ran-booster-bitbucket' ),
					self::SUPPORTED_ADDON_API,
					$addon_api
				)
				: sprintf(
					/* translators: %d: required Add-on API version. */
					__( 'requires Add-on API %d', 'ran-booster-bitbucket' ),
					self::SUPPORTED_ADDON_API
				);
		}

		return $gates;
	}

	private static function notice_link( string $path, string $label ): string {
		return '<a href="' . esc_url( admin_url( $path ) ) . '">' . esc_html( $label ) . '</a>';
	}

	private static function has_compatible_core(): bool {
		return ( ! defined( 'RAN_BOOSTER_RUNTIME_MODE' ) || 'single_site_supported' === RAN_BOOSTER_RUNTIME_MODE )
			&& defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' )
			&& 16 === RAN_BOOSTER_PROVIDER_API_VERSION
			&& defined( 'RAN_BOOSTER_ADDON_API_VERSION' )
			&& 18 === RAN_BOOSTER_ADDON_API_VERSION;
	}
}
