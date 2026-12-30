<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket\Tests\RepositoryProvider;

use PHPUnit\Framework\TestCase;
use RAN\Booster\Bitbucket\BitbucketApiClient;
use RAN\Booster\Bitbucket\BitbucketArchivePreparer;
use RAN\Booster\Bitbucket\BitbucketCredentialLoader;
use RAN\Booster\Bitbucket\BitbucketCredentialValidator;
use RAN\Booster\Bitbucket\BitbucketProvider;
use RAN\Booster\Bitbucket\BitbucketReleases;
use RAN\Booster\Bitbucket\BitbucketRepositoryBrowser;
use RAN\Booster\Bitbucket\BitbucketWebhookLifecycle;
use RAN\Booster\Bitbucket\BitbucketWebhookNormalizer;
use RAN\Extension\ExtensionMetadata;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\ProviderBoundWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use ReflectionClass;

final class BitbucketProviderMetadataTest extends TestCase {

	public function test_provider_metadata_declares_extension_branding_urls_and_branch_only_setup(): void {
		$provider = $this->provider();
		$metadata = $provider->get_metadata();

		self::assertSame( 'bb', $metadata->code->value );
		self::assertSame( 'Bitbucket', $metadata->label );
		self::assertSame( 'https://bitbucket.org/', $metadata->repository_url_base );
		self::assertSame( 2, $metadata->archive_api_version );

		self::assertInstanceOf( ExtensionMetadata::class, $metadata->extension );
		self::assertNull( $metadata->extension->version );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket', $metadata->extension->homepage_url );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues', $metadata->extension->support_url );
		self::assertSame( '0 0 24 24', $metadata->extension->icon_view_box );
		self::assertSame( '#1868db', $metadata->extension->primary_color );
		self::assertSame( '#10364e', $metadata->extension->secondary_color );
		self::assertNull( $metadata->extension->icon_paths );

		$setup = $metadata->admin?->setup;
		self::assertNotNull( $setup );
		self::assertSame(
			'https://support.atlassian.com/bitbucket-cloud/docs/deploy-build-artifacts-to-bitbucket-downloads/',
			$setup->releases_documentation_url
		);
		self::assertStringContainsString( 'Bitbucket Cloud Standard or Premium plan', $setup->credential_summary );
		self::assertStringContainsString( 'Repository, Project, or Workspace Access Token', $setup->credential_summary );
		self::assertStringNotContainsString( 'workspace, project or repository access tokens are not supported', $setup->credential_summary );
		self::assertContains(
			'https://support.atlassian.com/bitbucket-cloud/docs/access-tokens/',
			array_column( $setup->credential_links, 'url' )
		);
		self::assertSame(
			'https://support.atlassian.com/bitbucket-cloud/docs/manage-webhooks/',
			$setup->webhook_documentation_url
		);
		self::assertSame(
			'https://support.atlassian.com/bitbucket-cloud/docs/troubleshoot-webhooks/',
			$setup->delivery_documentation_url
		);
	}

	public function test_credential_fields_are_not_host_determining_and_folded_api16_policies_work(): void {
		$provider = $this->provider();
		$admin    = $provider->get_metadata()->admin;
		self::assertNotNull( $admin );

		$host_determining = array();
		$kind_codes       = array();
		foreach ( $admin->credential_kinds as $kind ) {
			$kind_codes[] = $kind->code;
			foreach ( $kind->fields as $field ) {
				$host_determining[ $field->key ] = $field->host_determining;
			}
		}

		self::assertSame(
			array( 'api-token', 'workspace-access-token', 'project-access-token', 'repository-access-token' ),
			$kind_codes
		);
		self::assertSame(
			array(
				'workspace'  => false,
				'email'      => false,
				'project'    => false,
				'repository' => false,
			),
			$host_determining
		);
		$reflection = new ReflectionClass( $provider );
		self::assertTrue( $reflection->implementsInterface( RepositoryBrowser::class ) );
		self::assertTrue( $reflection->implementsInterface( RepositoryPathInspector::class ) );
		self::assertTrue( $reflection->implementsInterface( RepositoryReleaseSupport::class ) );
		self::assertTrue( $reflection->implementsInterface( RepositoryWebhookLifecycle::class ) );
		self::assertSame(
			'https://bitbucket.org/acme/plugin/admin/webhooks',
			$provider->get_webhook_policy()->repository_webhook_settings_url( 'acme/plugin' )
		);

		$provider->get_credential_policy()->validate_submitted_credential(
			array(
				'label'         => 'Bitbucket API token',
				'kind'          => 'api-token',
				'configuration' => array(
					'workspace' => 'acme',
					'email'     => 'deploy@example.test',
				),
			),
			'synthetic-bitbucket-api-token-0001'
		);
	}

	private function provider(): BitbucketProvider {
		$store  = new BitbucketProviderCredentialStore( new BitbucketCredentialValidationSecretsStub( array() ) );
		$loader = new BitbucketCredentialLoader( $store );
		$api    = new BitbucketApiClient();

		return new BitbucketProvider(
			new BitbucketCredentialValidator( $loader, $api ),
			new BitbucketRepositoryBrowser( $loader, $api ),
			new BitbucketArchivePreparer( $loader, $api ),
			new BitbucketWebhookNormalizer(
				new ProviderBoundWebhookDeliveryEvidenceReader(
					ProviderCode::parse( 'bb' ),
					static fn (): ?AuthenticatedWebhookDeliveryEvidence => null,
					static fn (): bool => false
				)
			),
			new BitbucketReleases( $loader, $api ),
			new BitbucketWebhookLifecycle( $loader, $api )
		);
	}
}
