<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\Extension\ExtensionMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderNavigationPlacement;
use RAN\RepositoryProvider\Admin\ProviderSetupMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use SensitiveParameter;

/**
 * Bitbucket Cloud repository provider implementing Provider API 17 discovery, path inspection, archives, webhooks, webhook lifecycle, and published releases.
 */
final readonly class BitbucketProvider implements RepositoryProvider, RepositoryPathInspector, CredentialValidator, RepositoryBrowser, WebhookNormalizer, ProviderCredentialPolicySupplier, RepositoryReleaseSupport, RepositoryWebhookLifecycle {

	private const RELEASES_DOCUMENTATION_URL = 'https://support.atlassian.com/bitbucket-cloud/docs/deploy-build-artifacts-to-bitbucket-downloads/';

	private ProviderMetadata $metadata;
	private BitbucketDiagnostics $diagnostics;
	private BitbucketCredentialPolicy $credential_policy;

	public function __construct(
		private BitbucketCredentialValidator $credential_validator,
		private BitbucketRepositoryBrowser $browser,
		private BitbucketArchivePreparer $archives,
		private BitbucketWebhookNormalizer $webhooks,
		private BitbucketReleases $releases,
		private BitbucketWebhookLifecycle $webhook_lifecycle
	) {
		$this->diagnostics       = new BitbucketDiagnostics( $credential_validator, $browser );
		$this->credential_policy = new BitbucketCredentialPolicy();
		$this->metadata          = new ProviderMetadata(
			ProviderCode::parse( 'bb' ),
			'Bitbucket',
			'https://bitbucket.org/',
			'Workspace',
			new ProviderAdminMetadata(
				BitbucketCredentialPolicy::credential_kinds(),
				array(
					new WebhookScopeMetadata(
						'owner',
						'Bitbucket workspace',
						true,
						'Workspace',
						'workspace-slug',
						'Use this secret for repositories in one workspace.',
						// Owner scopes must resolve to a configured managed package target.
						true
					),
					new WebhookScopeMetadata(
						'repository',
						'Bitbucket repository',
						true,
						'Repository',
						'workspace/repository',
						'Use this secret only for one repository.'
					),
				),
				new ProviderSetupMetadata(
					'Public repositories need no token. A saved Bitbucket Cloud API token may be selected as the default identity for public repository lookup across workspaces; use a dedicated, expiring token with only Repositories: Read (read:repository:bitbucket). For private repositories, choose either an Atlassian API token (account email and workspace; supports private branch tracking and Published Releases) or a resource-scoped Repository, Project, or Workspace Access Token (narrowest Bearer scope for browsing, path checks, and Published Releases). Bitbucket Cloud does not support resource-scoped access tokens for private branch ZIP downloads: use an Atlassian API token for private branch tracking, or switch the package to Published Releases. Published releases on Bitbucket Cloud use repository Downloads, which requires a Bitbucket Cloud Standard or Premium plan; Branch tracking works on Free plans. Keep repository read credentials read-only; if you choose to let Booster manage repository webhooks, create a separate credential with Repositories: Read and Webhooks read/write permissions (read:repository:bitbucket, read:webhook:bitbucket, write:webhook:bitbucket, delete:webhook:bitbucket for API tokens, or Repository read and Webhooks read/write on Access Tokens) rather than broadening an existing read-only credential. Do not add Pull requests, Projects, Pipelines, Runners, Issues, SSH keys or any repository Write, Admin or Delete permission. App passwords are not supported. Choose an expiry that suits your policy and replace the token before it expires.',
					array(
						array(
							'label' => 'Create a Bitbucket Cloud API token',
							'url'   => 'https://support.atlassian.com/bitbucket-cloud/docs/create-an-api-token/',
						),
						array(
							'label' => 'Bitbucket API token permissions',
							'url'   => 'https://support.atlassian.com/bitbucket-cloud/docs/api-token-permissions/',
						),
						array(
							'label' => 'Use API tokens with Bitbucket Cloud',
							'url'   => 'https://support.atlassian.com/bitbucket-cloud/docs/using-api-tokens/',
						),
						array(
							'label' => 'Bitbucket Cloud access tokens',
							'url'   => 'https://support.atlassian.com/bitbucket-cloud/docs/access-tokens/',
						),
						array(
							'label' => 'Use access tokens with Bitbucket Cloud',
							'url'   => 'https://support.atlassian.com/bitbucket-cloud/docs/using-access-tokens/',
						),
					),
					'Repository settings → Webhooks → Add webhook',
					'Repository push',
					'https://support.atlassian.com/bitbucket-cloud/docs/manage-webhooks/',
					'https://support.atlassian.com/bitbucket-cloud/docs/troubleshoot-webhooks/',
					releases_documentation_url: self::RELEASES_DOCUMENTATION_URL
				),
				new ProviderNavigationPlacement(
					ProviderNavigationPlacement::GIT_HOST,
					// Place Bitbucket after GitHub among ordinary Git host providers.
					200
				),
				'workspace/repository'
			),
			archive_api_version: 2,
			extension: new ExtensionMetadata(
				version: self::extension_version(),
				homepage_url: 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket',
				support_url: 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues',
				icon_paths: null,
				primary_color: '#1868db',
				secondary_color: '#10364e'
			)
		);
	}

	public function get_metadata(): ProviderMetadata {
		return $this->metadata;
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this->diagnostics;
	}

	public function get_credential_policy(): ProviderCredentialPolicy {
		return $this->credential_policy;
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return $this->webhooks->get_webhook_policy();
	}

	public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
		return $this->webhooks->diagnose_webhook_readiness();
	}

	public function validate_credential( string $credential_id ): CredentialValidationResult {
		return $this->credential_validator->validate_credential( $credential_id );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		return $this->browser->browse( $request );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( true );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return $this->browser->repository(
			$request->locator,
			$request->credential_id,
			public_only: $request->public_only
		);
	}

	public function repository_path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
		return $this->browser->path_exists( $repository, $ref, $path );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		return $this->archives->prepare_archive( $request );
	}

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		return $this->webhooks->normalize_webhook( $request );
	}

	public function upsert( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id, #[SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
		return $this->webhook_lifecycle->upsert( $repository_id, $repository, $callback_url, $credential_profile_id, $signing_secret );
	}

	public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->webhook_lifecycle->check( $repository_id, $repository, $callback_url, $credential_profile_id );
	}

	public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->webhook_lifecycle->ping( $repository_id, $repository, $callback_url, $credential_profile_id );
	}

	public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->webhook_lifecycle->delete( $repository_id, $repository, $callback_url, $credential_profile_id );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return $this->releases->expected_update_uri( $repository );
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		return $this->releases->release_details_url( $repository, $tag );
	}

	public function list_releases(
		RepositoryReference $repository,
		array $conditional = array(),
		bool $asset_binding = false
	): array {
		return $this->releases->list_releases( $repository, $conditional, $asset_binding );
	}

	public function resolve_release(
		RepositoryReference $repository,
		string $provider_release_id,
		?string $expected_tag = null
	): array {
		return $this->releases->resolve_release( $repository, $provider_release_id, $expected_tag );
	}

	private static function extension_version(): ?string {
		return defined( 'RAN_BOOSTER_BITBUCKET_VERSION' ) ? RAN_BOOSTER_BITBUCKET_VERSION : null;
	}
}
