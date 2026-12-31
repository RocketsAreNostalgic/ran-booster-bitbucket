<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\Plugin;

use PHPUnit\Framework\TestCase;

final class PluginCompatibilityTest extends TestCase {

	public function test_plugin_header_declares_booster_as_its_native_dependency(): void {
		$plugin = file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster-bitbucket.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local release metadata contract.

		self::assertIsString( $plugin );
		self::assertStringContainsString( 'Requires Plugins: ran-booster', $plugin );
		self::assertStringContainsString( 'Update URI: https://github.com/RocketsAreNostalgic/ran-booster-bitbucket', $plugin );
	}

	public function test_extension_record_matches_the_plugin_identity_and_exact_api_tuple(): void {
		$root       = dirname( __DIR__, 2 );
		$composer   = json_decode(
			(string) file_get_contents( $root . '/composer.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local extension record contract.
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$entrypoint = file_get_contents( $root . '/ran-booster-bitbucket.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local extension record contract.
		$plugin     = file_get_contents( $root . '/src/Bitbucket/Plugin.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local extension record contract.

		self::assertIsArray( $composer );
		self::assertIsString( $entrypoint );
		self::assertIsString( $plugin );
		self::assertSame(
			array(
				'schema'             => 1,
				'id'                 => 'ran-booster-bitbucket',
				'name'               => 'RAN Booster for Bitbucket Cloud',
				'plugin-basename'    => 'ran-booster-bitbucket/ran-booster-bitbucket.php',
				'repository'         => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket',
				'update-uri'         => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket',
				'availability'       => 'free',
				'requires-wordpress' => '7.0',
				'requires-php'       => '8.3',
				'booster-apis'       => array(
					'required' => array(
						'provider' => 17,
						'addon'    => 18,
					),
					'optional' => array(),
				),
				'maturity'           => 'beta',
				'documentation-uri'  => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket#readme',
				'support-uri'        => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues',
				'security-uri'       => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/security/policy',
				'readiness'          => 'public-release-required',
			),
			$composer['extra']['ran-booster-extension'] ?? null
		);
		self::assertStringContainsString( 'Plugin Name: RAN Booster for Bitbucket Cloud', $entrypoint );
		self::assertStringContainsString( 'Update URI: https://github.com/RocketsAreNostalgic/ran-booster-bitbucket', $entrypoint );
		self::assertStringContainsString( '17 === RAN_BOOSTER_PROVIDER_API_VERSION', $plugin );
		self::assertStringContainsString( '18 === RAN_BOOSTER_ADDON_API_VERSION', $plugin );
		$security = file_get_contents( $root . '/SECURITY.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local public-support contract.
		self::assertIsString( $security );
		self::assertStringContainsString( 'security/advisories/new', $security );
	}

	public function test_entrypoint_boots_one_final_stateless_composition_root(): void {
		$root       = dirname( __DIR__, 2 );
		$entrypoint = file_get_contents( $root . '/ran-booster-bitbucket.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local architecture contract.
		require_once $root . '/autoload.php';
		$plugin = new \ReflectionClass( \RAN\Booster\Bitbucket\Plugin::class );

		self::assertIsString( $entrypoint );
		self::assertStringContainsString( '\\RAN\\Booster\\Bitbucket\\Plugin::boot();', $entrypoint );
		self::assertTrue( $plugin->isFinal() );
		self::assertSame( array(), $plugin->getProperties() );
	}

	public function test_release_please_owns_every_plugin_version_source(): void {
		$root     = dirname( __DIR__, 2 );
		$plugin   = file_get_contents( $root . '/ran-booster-bitbucket.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local release metadata contract.
		$readme   = file_get_contents( $root . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local release metadata contract.
		$composer = json_decode(
			(string) file_get_contents( $root . '/composer.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local release metadata contract.
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$manifest = json_decode(
			(string) file_get_contents( $root . '/.release-please-manifest.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local release metadata contract.
			true,
			512,
			JSON_THROW_ON_ERROR
		);

		self::assertIsString( $plugin );
		self::assertIsString( $readme );
		self::assertIsArray( $composer );
		self::assertIsArray( $manifest );
		self::assertMatchesRegularExpression(
			'/x-release-please-start-version\\R \\* Version: ([^\\s]+)\\R \\* x-release-please-end/',
			$plugin
		);
		self::assertMatchesRegularExpression(
			"/\\/\\* x-release-please-start-version \\*\\/\\R\\tdefine\\( 'RAN_BOOSTER_BITBUCKET_VERSION', '([^']+)' \\);\\R\\t\\/\\* x-release-please-end \\*\\//",
			$plugin
		);
		self::assertMatchesRegularExpression(
			'/<!-- x-release-please-start-version -->\\RStable tag: ([^\\s]+)\\R<!-- x-release-please-end -->/',
			$readme
		);

		preg_match( '/\\* Version: ([^\\s]+)/', $plugin, $plugin_version );
		preg_match( "/define\\( 'RAN_BOOSTER_BITBUCKET_VERSION', '([^']+)' \\);/", $plugin, $constant_version );
		preg_match( '/Stable tag: ([^\\s]+)/', $readme, $readme_version );

		self::assertSame( $manifest['.'], $plugin_version[1] ?? null );
		self::assertSame( $manifest['.'], $constant_version[1] ?? null );
		self::assertSame( $manifest['.'], $readme_version[1] ?? null );
		self::assertArrayNotHasKey( 'version', $composer );
	}

	public function test_it_fails_closed_without_booster(): void {
		$result = $this->run_fixture( 'absent' );

		self::assertSame( 1, $result['provider_callbacks'] );
		self::assertSame( 1, $result['documentation_filters'] );
		self::assertSame( 0, $result['documentation_sections'] );
		self::assertSame( '', $result['documentation'] );
		self::assertFalse( $result['provider_loaded'] );
		self::assertFalse( $result['registered'] );
		self::assertIsString( $result['compatibility_notice'] );
		self::assertStringContainsString( "RAN Booster isn't running.", $result['compatibility_notice'] );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/plugins.php?s=RAN%20Booster">Open Plugins</a>',
			$result['compatibility_notice']
		);
		self::assertStringNotContainsString( 'ran-booster-extensions', $result['compatibility_notice'] );
		self::assertStringNotContainsString( 'ran-booster-fix-addon-paused', $result['compatibility_notice'] );
		self::assertStringNotContainsString( 'tab=documentation', $result['compatibility_notice'] );
		self::assertSame( 0, $result['remote_calls'] );
	}

	public function test_compatibility_notice_requires_plugin_activation_capability(): void {
		foreach ( array( 'absent-unprivileged', 'provider-eighteen-addon-eighteen-unprivileged' ) as $mode ) {
			$result = $this->run_fixture( $mode );

			self::assertSame( '', $result['compatibility_notice'], $mode );
			self::assertFalse( $result['registered'], $mode );
			self::assertSame( 0, $result['remote_calls'], $mode );
		}
	}

	public function test_compatibility_notice_omits_booster_help_link_without_manage_options(): void {
		$result = $this->run_fixture( 'provider-eighteen-addon-eighteen-no-options' );

		self::assertFalse( $result['registered'] );
		self::assertIsString( $result['compatibility_notice'] );
		self::assertStringContainsString(
			'RAN Booster for Bitbucket Cloud needs an update to match this version of RAN Booster (requires Provider API 17, RAN Booster provides 18).',
			$result['compatibility_notice']
		);
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/plugins.php?s=RAN%20Booster%20for%20Bitbucket%20Cloud">Open Plugins</a>',
			$result['compatibility_notice']
		);
		self::assertStringNotContainsString( 'ran-booster-fix-addon-paused', $result['compatibility_notice'] );
		self::assertStringNotContainsString( 'tab=documentation', $result['compatibility_notice'] );
		self::assertStringNotContainsString( ' · </p>', $result['compatibility_notice'] );
	}

	public function test_it_fails_closed_with_provider_api_sixteen_and_current_add_on_api(): void {
		$this->assert_tuple_fails_closed_in_both_load_orders(
			'provider-sixteen-addon-eighteen',
			'RAN Booster needs an update for RAN Booster for Bitbucket Cloud (requires Provider API 17, RAN Booster provides 16).',
			'plugins.php?s=RAN%20Booster'
		);
	}

	public function test_it_fails_closed_with_provider_api_fifteen_and_current_add_on_api(): void {
		$this->assert_tuple_fails_closed_in_both_load_orders(
			'provider-fifteen-addon-eighteen',
			'RAN Booster needs an update for RAN Booster for Bitbucket Cloud (requires Provider API 17, RAN Booster provides 15).',
			'plugins.php?s=RAN%20Booster'
		);
	}

	public function test_it_fails_closed_with_provider_api_fourteen_and_current_add_on_api(): void {
		$this->assert_tuple_fails_closed_in_both_load_orders(
			'provider-fourteen-addon-eighteen',
			'RAN Booster needs an update for RAN Booster for Bitbucket Cloud (requires Provider API 17, RAN Booster provides 14).',
			'plugins.php?s=RAN%20Booster'
		);
	}

	public function test_it_fails_closed_with_provider_api_thirteen_and_current_add_on_api(): void {
		$this->assert_tuple_fails_closed_in_both_load_orders(
			'provider-thirteen-addon-eighteen',
			'RAN Booster needs an update for RAN Booster for Bitbucket Cloud (requires Provider API 17, RAN Booster provides 13).',
			'plugins.php?s=RAN%20Booster'
		);
	}

	public function test_it_fails_closed_with_current_provider_and_immediate_old_add_on_api(): void {
		$this->assert_tuple_fails_closed_in_both_load_orders(
			'provider-seventeen-addon-seventeen',
			'RAN Booster needs an update for RAN Booster for Bitbucket Cloud (requires Add-on API 18, RAN Booster provides 17).',
			'plugins.php?s=RAN%20Booster'
		);
	}

	public function test_it_fails_closed_with_the_immediate_old_provider_and_add_on_tuple(): void {
		$this->assert_tuple_fails_closed_in_both_load_orders(
			'provider-sixteen-addon-seventeen',
			'RAN Booster needs an update for RAN Booster for Bitbucket Cloud (requires Provider API 17, RAN Booster provides 16; requires Add-on API 18, RAN Booster provides 17).',
			'plugins.php?s=RAN%20Booster'
		);
	}

	public function test_it_fails_closed_with_newer_provider_api(): void {
		$this->assert_tuple_fails_closed_in_both_load_orders(
			'provider-eighteen-addon-eighteen',
			'RAN Booster for Bitbucket Cloud needs an update to match this version of RAN Booster (requires Provider API 17, RAN Booster provides 18).',
			'plugins.php?s=RAN%20Booster%20for%20Bitbucket%20Cloud'
		);
	}

	public function test_it_fails_closed_with_newer_add_on_api(): void {
		$this->assert_tuple_fails_closed_in_both_load_orders(
			'provider-seventeen-addon-nineteen',
			'RAN Booster for Bitbucket Cloud needs an update to match this version of RAN Booster (requires Add-on API 18, RAN Booster provides 19).',
			'plugins.php?s=RAN%20Booster%20for%20Bitbucket%20Cloud'
		);
	}

	public function test_mixed_api_mismatch_uses_generic_fallback_with_actionable_links(): void {
		$result = $this->run_fixture( 'provider-eighteen-addon-seventeen' );

		self::assertFalse( $result['registered'] );
		self::assertSame( 0, $result['implementation_load_attempts'] );
		self::assertIsString( $result['compatibility_notice'] );
		self::assertStringContainsString(
			'RAN Booster for Bitbucket Cloud is not compatible with this version of RAN Booster (requires Provider API 17 and Add-on API 18).',
			$result['compatibility_notice']
		);
		self::assertStringNotContainsString( 'ran-booster-extensions', $result['compatibility_notice'] );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/plugins.php?s=RAN%20Booster">Open Plugins</a>',
			$result['compatibility_notice']
		);
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=documentation#ran-booster-fix-addon-paused">How to fix a paused add-on</a>',
			$result['compatibility_notice']
		);
	}

	public function test_it_registers_only_against_provider_api_sixteen_without_claiming_optional_capabilities(): void {
		$result = $this->run_fixture( 'compatible-core-first' );

		self::assertSame( 1, $result['provider_callbacks'] );
		self::assertSame( 1, $result['documentation_sections'] );
		self::assertSame( 3, $result['admin_interaction_api_version'] );
		self::assertSame( 0, $result['admin_interaction_callbacks'] );
		self::assertTrue( $result['markers_defined_when_loaded'] );
		self::assertTrue( $result['registered'] );
		self::assertTrue( $result['provider_loaded'] );
		self::assertGreaterThan( 0, $result['implementation_load_attempts'] );
		self::assertSame( 'bb', $result['provider_code'] );
		self::assertTrue( $result['credential_store_was_scoped'] );
		self::assertTrue( $result['delivery_evidence_was_scoped'] );
		self::assertTrue( $result['owner_requires_managed_target'] );
		self::assertSame( 200, $result['navigation_slot'] );
		self::assertSame( 0, $result['credential_store_reads'] );
		self::assertSame( array( true ), $result['implements_release_capabilities'] );
		self::assertTrue( $result['implements_webhook_lifecycle'] );
		self::assertSame(
			array(
				'workspace'  => false,
				'email'      => false,
				'project'    => false,
				'repository' => false,
			),
			$result['credential_fields_host_determining']
		);
		self::assertSame(
			array(
				'api-token'               => 'API token',
				'workspace-access-token'  => 'Workspace access token',
				'project-access-token'    => 'Project access token',
				'repository-access-token' => 'Repository access token',
			),
			$result['credential_kind_short_labels']
		);
		self::assertSame(
			'https://support.atlassian.com/bitbucket-cloud/docs/deploy-build-artifacts-to-bitbucket-downloads/',
			$result['releases_documentation_url']
		);
		self::assertSame( $this->manifest_version(), $result['extension_version'] );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket', $result['extension_homepage_url'] );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues', $result['extension_support_url'] );
		self::assertSame( '0 0 24 24', $result['extension_icon_view_box'] );
		self::assertSame( '#1868db', $result['extension_primary_color'] );
		self::assertSame( '#10364e', $result['extension_secondary_color'] );
		self::assertTrue( $result['extension_icon_paths_is_null'] );
		self::assertSame( 0, $result['extension_icon_path_count'] );
		self::assertSame( 1, $result['remote_calls'] );
		self::assertSame( 'example/reference-plugin', $result['operation_locator'] );
		self::assertSame( '', $result['compatibility_notice'] );
	}

	public function test_it_registers_when_the_add_on_loads_before_compatible_core_markers(): void {
		$result = $this->run_fixture( 'compatible-addon-first' );

		self::assertSame( 1, $result['provider_callbacks'] );
		self::assertSame( 1, $result['documentation_sections'] );
		self::assertSame( 3, $result['admin_interaction_api_version'] );
		self::assertSame( 0, $result['admin_interaction_callbacks'] );
		self::assertFalse( $result['markers_defined_when_loaded'] );
		self::assertTrue( $result['registered'] );
		self::assertTrue( $result['provider_loaded'] );
		self::assertGreaterThan( 0, $result['implementation_load_attempts'] );
		self::assertSame( 'bb', $result['provider_code'] );
		self::assertTrue( $result['credential_store_was_scoped'] );
		self::assertTrue( $result['delivery_evidence_was_scoped'] );
		self::assertTrue( $result['owner_requires_managed_target'] );
		self::assertSame( 200, $result['navigation_slot'] );
		self::assertSame( 0, $result['credential_store_reads'] );
		self::assertSame( array( true ), $result['implements_release_capabilities'] );
		self::assertTrue( $result['implements_webhook_lifecycle'] );
		self::assertSame(
			array(
				'workspace'  => false,
				'email'      => false,
				'project'    => false,
				'repository' => false,
			),
			$result['credential_fields_host_determining']
		);
		self::assertSame(
			array(
				'api-token'               => 'API token',
				'workspace-access-token'  => 'Workspace access token',
				'project-access-token'    => 'Project access token',
				'repository-access-token' => 'Repository access token',
			),
			$result['credential_kind_short_labels']
		);
		self::assertSame(
			'https://support.atlassian.com/bitbucket-cloud/docs/deploy-build-artifacts-to-bitbucket-downloads/',
			$result['releases_documentation_url']
		);
		self::assertSame( $this->manifest_version(), $result['extension_version'] );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket', $result['extension_homepage_url'] );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues', $result['extension_support_url'] );
		self::assertSame( '0 0 24 24', $result['extension_icon_view_box'] );
		self::assertSame( '#1868db', $result['extension_primary_color'] );
		self::assertSame( '#10364e', $result['extension_secondary_color'] );
		self::assertTrue( $result['extension_icon_paths_is_null'] );
		self::assertSame( 0, $result['extension_icon_path_count'] );
		self::assertSame( 1, $result['remote_calls'] );
		self::assertSame( 'example/reference-plugin', $result['operation_locator'] );
		self::assertSame( '', $result['compatibility_notice'] );
	}

	public function test_unsupported_multisite_callbacks_stay_inert_despite_compatible_apis(): void {
		$result = $this->run_fixture( 'unsupported-multisite' );

		self::assertSame( 1, $result['provider_callbacks'] );
		self::assertSame( 0, $result['documentation_sections'] );
		self::assertSame( '', $result['documentation'] );
		self::assertFalse( $result['provider_loaded'] );
		self::assertFalse( $result['registered'] );
		self::assertFalse( $result['credential_store_was_scoped'] );
		self::assertSame( 0, $result['remote_calls'] );
		self::assertIsString( $result['compatibility_notice'] );
		self::assertStringContainsString(
			"RAN Booster isn't running in a supported runtime mode (single-site WordPress required).",
			$result['compatibility_notice']
		);
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/plugins.php?s=RAN%20Booster">Open Plugins</a>',
			$result['compatibility_notice']
		);
		self::assertStringNotContainsString( 'ran-booster-extensions', $result['compatibility_notice'] );
		self::assertStringNotContainsString( 'ran-booster-fix-addon-paused', $result['compatibility_notice'] );
		self::assertStringNotContainsString( 'tab=documentation', $result['compatibility_notice'] );
	}

	public function test_compatible_generation_renders_one_complete_non_interactive_guide(): void {
		$result = $this->run_fixture( 'compatible' );
		$guide  = $result['documentation'];

		self::assertIsString( $guide );
		self::assertStringNotContainsString( '<details', $guide );
		self::assertStringNotContainsString( 'class="button"', $guide );
		self::assertStringNotContainsString( '<h3', $guide );
		self::assertStringContainsString( '<h4>Create the narrowest token</h4>', $guide );
		self::assertStringContainsString( '<h4>Publish releases with Bitbucket Pipelines</h4>', $guide );
		self::assertStringContainsString( 'Repositories: Read (read:repository:bitbucket)', $guide );
		self::assertStringContainsString( 'Repository, Project, or Workspace Access Token', $guide );
		self::assertStringContainsString( 'repository-access-token', $guide );
		self::assertStringContainsString( 'trusted credential-bearing provider code', $guide );
		self::assertStringContainsString( 'may request individual Bitbucket credentials from that namespace more than once', $guide );
		self::assertStringContainsString( 'cannot enumerate or read another provider’s credentials', $guide );
		self::assertStringContainsString( 'not confidentiality from hostile PHP', $guide );
		self::assertStringContainsString( 'Connect a package', $guide );
		self::assertStringContainsString( 'Publish releases with Bitbucket Pipelines', $guide );
		self::assertStringContainsString( 'BITBUCKET_ACCESS_TOKEN', $guide );
		self::assertStringContainsString( 'bitbucket-pipelines.yml', $guide );
		self::assertStringContainsString( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/blob/main/docs/publishing-releases.md', $guide );
		self::assertStringContainsString( '<pre tabindex="0" role="region" aria-label="Code example: tag and push a Bitbucket release"><code>git tag v1.0.0 &amp;&amp; git push origin v1.0.0</code></pre>', $guide );
		self::assertStringContainsString( 'Set up Push-to-Deploy', $guide );
		self::assertStringContainsString( 'dedicated credential with Bitbucket Cloud Webhooks permissions', $guide );
		self::assertStringContainsString( 'Move or recover a package with Transporter', $guide );
		self::assertStringContainsString( 'import the copied material, use a saved Bitbucket credential on that site, or leave its packages unchanged', $guide );
		self::assertStringContainsString( 'There is no credential or anonymous fallback', $guide );
		self::assertStringContainsString( 'does not assess token permissions', $guide );
		self::assertStringContainsString( 'does not remove, revoke or rotate the source API token', $guide );
		self::assertStringContainsString( 'Deactivation, deletion and provider cleanup', $guide );
		self::assertStringContainsString( 'Releases and support', $guide );
		self::assertStringNotContainsString( '<form', $guide );
		self::assertStringNotContainsString( '<input', $guide );
		self::assertStringNotContainsString( '<button', $guide );
		self::assertStringNotContainsString( 'wp_nonce', $guide );
		self::assertStringNotContainsString( 'admin_post_', $guide );
	}

	public function test_deactivated_add_on_does_not_contribute_a_provider_hook(): void {
		$result = $this->run_fixture( 'inactive' );

		self::assertSame( 0, $result['provider_callbacks'] );
		self::assertSame( 0, $result['documentation_filters'] );
		self::assertSame( 0, $result['documentation_sections'] );
		self::assertSame( '', $result['documentation'] );
		self::assertFalse( $result['registered'] );
	}

	private function assert_tuple_fails_closed_in_both_load_orders(
		string $mode,
		string $expected_notice_text,
		string $expected_plugins_path
	): void {
		foreach (
			array(
				$mode                  => true,
				$mode . '-addon-first' => false,
			) as $fixture_mode => $markers_defined_when_loaded
		) {
			$result = $this->run_fixture( $fixture_mode );

			self::assertSame( 1, $result['provider_callbacks'], $fixture_mode );
			self::assertSame( 0, $result['documentation_sections'], $fixture_mode );
			self::assertSame( '', $result['documentation'], $fixture_mode );
			self::assertSame( $markers_defined_when_loaded, $result['markers_defined_when_loaded'], $fixture_mode );
			self::assertFalse( $result['provider_loaded'], $fixture_mode );
			self::assertSame( 0, $result['implementation_load_attempts'], $fixture_mode );
			self::assertFalse( $result['credential_store_was_scoped'], $fixture_mode );
			self::assertFalse( $result['delivery_evidence_was_scoped'], $fixture_mode );
			self::assertFalse( $result['registered'], $fixture_mode );
			self::assertIsString( $result['compatibility_notice'] );
			self::assertStringContainsString( $expected_notice_text, $result['compatibility_notice'], $fixture_mode );
			self::assertStringNotContainsString( 'ran-booster-extensions', $result['compatibility_notice'], $fixture_mode );
			self::assertStringContainsString(
				'<a href="https://example.test/wp-admin/' . $expected_plugins_path . '">Open Plugins</a>',
				$result['compatibility_notice'],
				$fixture_mode
			);
			self::assertStringContainsString(
				'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=documentation#ran-booster-fix-addon-paused">How to fix a paused add-on</a>',
				$result['compatibility_notice'],
				$fixture_mode
			);
			self::assertSame( 0, $result['credential_store_reads'], $fixture_mode );
			self::assertSame( 0, $result['remote_calls'], $fixture_mode );
		}
	}

	/** @return array<string, bool|int|string|null|list<bool>|array<string, bool|string>> */
	private function run_fixture( string $mode ): array {
		$fixture = dirname( __DIR__ ) . '/fixtures/plugin-lifecycle.php';
		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture ) . ' ' . escapeshellarg( $mode );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- Isolated CLI contract executes repository tooling in a disposable subprocess, outside WordPress runtime.
		$output = shell_exec( $command );

		self::assertIsString( $output );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_decode_json_decode -- Fixture output is local, structured test data.
		$result = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $result );

		return $result;
	}

	private function manifest_version(): string {
		$manifest = json_decode(
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/.release-please-manifest.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local release metadata contract.
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		self::assertIsArray( $manifest );
		self::assertIsString( $manifest['.'] ?? null );

		return $manifest['.'];
	}
}
