<?php

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$ran_booster_bitbucket_settings_url       = admin_url( 'admin.php?page=ran-booster&tab=bb' );
$ran_booster_bitbucket_install_plugin_url = admin_url( 'admin.php?page=ran-booster-plugins-create' );
$ran_booster_bitbucket_install_theme_url  = admin_url( 'admin.php?page=ran-booster-themes-create' );
$ran_booster_bitbucket_releases_guide_url = 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/blob/main/docs/publishing-releases.md';
$ran_booster_bitbucket_support_url        = 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues';

?>
		<p><?php esc_html_e( 'The Bitbucket Cloud add-on connects RAN Booster to public and private Bitbucket repositories. It supplies repository discovery, archive downloads, credential checks, signed webhook handling and provider diagnostics while Core remains responsible for package records, secret custody, deployment policy and deployment execution.', 'ran-booster-bitbucket' ); ?></p>
			<p><?php esc_html_e( 'This is trusted credential-bearing provider code. Core binds the provider to the bb namespace; during named provider operations the add-on may request individual Bitbucket credentials from that namespace more than once. It cannot enumerate or read another provider’s credentials, store the plaintext or receive Core’s sidecar, key or container. This supported boundary is not confidentiality from hostile PHP running in the same WordPress process.', 'ran-booster-bitbucket' ); ?></p>

		<h3><?php esc_html_e( 'Create the narrowest token', 'ran-booster-bitbucket' ); ?></h3>
		<p><?php esc_html_e( 'Public repositories do not require a token. For private repositories, create either a dedicated, expiring Bitbucket Cloud API token with only Repositories: Read (read:repository:bitbucket), or a resource-scoped Repository, Project, or Workspace Access Token with read-only Repository permission. Keep repository read credentials read-only; if you choose to manage Bitbucket repository webhooks through Booster, create a separate credential with Repositories: Read and Bitbucket Cloud Webhooks read/write permissions (read:repository:bitbucket, read:webhook:bitbucket, write:webhook:bitbucket, delete:webhook:bitbucket for API tokens, or Repository read and Webhooks read/write on Access Tokens). Do not add Pull requests, Projects, Pipelines, Runners, Issues, SSH keys, or any repository Write, Admin or Delete permission.', 'ran-booster-bitbucket' ); ?></p>
		<p><?php esc_html_e( 'Save API tokens with the Atlassian account email and exact workspace slug, or save Access Tokens with their workspace (plus project key or repository slug). Resource-scoped Access Tokens require a Bitbucket Cloud plan that includes Access Tokens and work with repository browsing, path checks, and Published Releases (Downloads API); Bitbucket Cloud does not support Access Tokens for private branch ZIP downloads, so use an Atlassian API token for private branch tracking or switch the package to Published Releases. App passwords are not supported. Choose an expiry that matches your operating policy, record it outside WordPress, and replace the saved credential before it expires.', 'ran-booster-bitbucket' ); ?></p>
		<ul>
			<li><a href="https://support.atlassian.com/bitbucket-cloud/docs/create-an-api-token/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Create a Bitbucket Cloud API token', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></li>
			<li><a href="https://support.atlassian.com/bitbucket-cloud/docs/api-token-permissions/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Review Bitbucket API token permissions', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></li>
			<li><a href="https://support.atlassian.com/bitbucket-cloud/docs/access-tokens/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Bitbucket Cloud access tokens', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></li>
		</ul>
		<p><a class="button" href="<?php echo esc_url( $ran_booster_bitbucket_settings_url ); ?>"><?php esc_html_e( 'Open Bitbucket settings', 'ran-booster-bitbucket' ); ?></a></p>

		<h3><?php esc_html_e( 'Connect a package', 'ran-booster-bitbucket' ); ?></h3>
		<ol>
			<li><?php esc_html_e( 'Open Install Plugin or Install Theme, select Bitbucket, then browse with an eligible saved credential or enter the workspace/repository address manually.', 'ran-booster-bitbucket' ); ?></li>
			<li><?php esc_html_e( 'Confirm the resolved repository, branch and optional package subdirectory. Select a saved credential only when anonymous access is insufficient.', 'ran-booster-bitbucket' ); ?></li>
			<li><?php esc_html_e( 'Install the package and verify it in WordPress. New installs start with Updates set to Manual, while working copies start Disabled; keep that policy until manual updates and any webhook delivery have been tested.', 'ran-booster-bitbucket' ); ?></li>
		</ol>
		<p>
			<a href="<?php echo esc_url( $ran_booster_bitbucket_install_plugin_url ); ?>"><?php esc_html_e( 'Install a plugin', 'ran-booster-bitbucket' ); ?></a>
			<span aria-hidden="true"> · </span>
			<a href="<?php echo esc_url( $ran_booster_bitbucket_install_theme_url ); ?>"><?php esc_html_e( 'Install a theme', 'ran-booster-bitbucket' ); ?></a>
		</p>
		<p><?php esc_html_e( 'Published releases on Bitbucket Cloud use repository Downloads, which requires a Bitbucket Cloud Standard or Premium plan; Branch tracking works on Free plans. Upload one versioned ZIP named <repository-slug>-<version>.zip (or <repository-slug>-<tag>.zip) alongside the matching Git tag. Add Update URI: https://bitbucket.org/<workspace>/<repository> to the plugin or theme header so Booster can verify release ownership.', 'ran-booster-bitbucket' ); ?></p>
		<p><?php esc_html_e( 'For configuration-managed installations, define RAN_BOOSTER_BB_TOKEN in wp-config.php as an associative array with an optional kind key (default api-token, or workspace-access-token, project-access-token with project, or repository-access-token with repository):', 'ran-booster-bitbucket' ); ?> <code>define( 'RAN_BOOSTER_BB_TOKEN', array( 'workspace' => 'example', 'email' => 'deploy@example.com', 'token' => '...' ) );</code> <?php esc_html_e( 'or', 'ran-booster-bitbucket' ); ?> <code>define( 'RAN_BOOSTER_BB_TOKEN', array( 'kind' => 'repository-access-token', 'workspace' => 'example', 'repository' => 'plugin', 'token' => '...' ) );</code> <?php esc_html_e( 'Constants are an alternative credential source; do not duplicate the same credential in the administrator screen.', 'ran-booster-bitbucket' ); ?></p>

		<h3><?php esc_html_e( 'Publish releases with Bitbucket Pipelines', 'ran-booster-bitbucket' ); ?></h3>
		<p><?php esc_html_e( 'Published releases use Bitbucket Cloud Repository Downloads, which requires a Bitbucket Cloud Standard or Premium plan (Free plans return HTTP 402; Branch tracking works on Free plans). Keep the plugin or theme at the repository root and include Plugin Name or Theme Name, Version, Update URI (https://bitbucket.org/<workspace>/<repository>), Requires at least and Requires PHP in the main plugin file or theme style.css.', 'ran-booster-bitbucket' ); ?></p>
		<ol>
			<li><?php esc_html_e( 'Create a dedicated Bitbucket Repository Access Token with only Repositories: Write (repository:write) and store it as a secured Pipelines repository variable named BITBUCKET_ACCESS_TOKEN. Keep it separate from the read-only credential stored in WordPress, and never commit or print the token.', 'ran-booster-bitbucket' ); ?></li>
			<li><?php esc_html_e( 'Add a tag-triggered bitbucket-pipelines.yml for v* tags that strips the leading v (no + build metadata), verifies the headers and PHP syntax, packages one top-level <slug>/ folder without .git or development files into <repository-slug>-<version>.zip, and uploads it to the repository Downloads API with Bearer authentication.', 'ran-booster-bitbucket' ); ?></li>
			<li><?php esc_html_e( 'Never upload an unversioned <repository-slug>.zip or two matching ZIPs for the same tag (such as both <repository-slug>-1.0.0.zip and <repository-slug>-v1.0.0.zip); either makes the release ambiguous and Booster rejects it.', 'ran-booster-bitbucket' ); ?></li>
			<li><?php esc_html_e( 'Push a matching SemVer tag to run the pipeline and publish the release ZIP:', 'ran-booster-bitbucket' ); ?></li>
		</ol>
		<pre tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Code example: tag and push a Bitbucket release', 'ran-booster-bitbucket' ); ?>"><code>git tag v1.0.0 &amp;&amp; git push origin v1.0.0</code></pre>
		<ul>
			<li><a href="<?php echo esc_url( $ran_booster_bitbucket_releases_guide_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Copy the standalone Bitbucket Pipelines release recipe', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></li>
			<li><a href="https://support.atlassian.com/bitbucket-cloud/docs/deploy-build-artifacts-to-bitbucket-downloads/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Deploy build artifacts to Bitbucket Downloads', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></li>
			<li><a href="https://support.atlassian.com/bitbucket-cloud/docs/variables-and-secrets/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Configure Bitbucket Pipelines variables and secrets', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></li>
		</ul>

		<h3><?php esc_html_e( 'Set up Push-to-Deploy', 'ran-booster-bitbucket' ); ?></h3>
		<p><?php esc_html_e( 'You can let Booster set up, validate, repair, and remove one repository webhook per managed repository from the Bitbucket provider screen using a dedicated credential with Bitbucket Cloud Webhooks permissions, or configure webhooks manually. Bitbucket Cloud does not provide a remote test-ping endpoint, so push a harmless commit to confirm signed delivery. In manual setup, create a workspace-scoped or repository-scoped webhook secret and copy it when Core presents it; a repository secret gives the narrowest isolation, while a workspace secret applies only to repositories in that workspace.', 'ran-booster-bitbucket' ); ?></p>
		<ol>
			<li><?php esc_html_e( 'In Bitbucket, open Repository settings, then Webhooks, then Add webhook.', 'ran-booster-bitbucket' ); ?></li>
			<li><?php esc_html_e( 'Use the payload URL shown by the Bitbucket provider screen, keep SSL verification enabled, select the Repository push event and paste the same secret.', 'ran-booster-bitbucket' ); ?></li>
			<li><?php esc_html_e( 'Save the remote hook, push a harmless commit, and confirm both Bitbucket delivery history and Booster Deployment activity report the expected result.', 'ran-booster-bitbucket' ); ?></li>
			<li><?php esc_html_e( 'Only after the site is reachable over public HTTPS and the signed delivery succeeds should you deliberately change the intended package to Automatic.', 'ran-booster-bitbucket' ); ?></li>
		</ol>
		<p><?php esc_html_e( 'A saved local secret proves only that Core can verify a matching signature. It does not prove that the remote Bitbucket webhook exists, is enabled or contains the same secret.', 'ran-booster-bitbucket' ); ?></p>
		<ul>
			<li><a href="https://support.atlassian.com/bitbucket-cloud/docs/manage-webhooks/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Manage Bitbucket webhooks', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></li>
			<li><a href="https://support.atlassian.com/bitbucket-cloud/docs/troubleshoot-webhooks/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Troubleshoot Bitbucket webhooks', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></li>
		</ul>

		<h3><?php esc_html_e( 'Move or recover a package with Transporter', 'ran-booster-bitbucket' ); ?></h3>
		<p><?php esc_html_e( 'A Transporter Blueprint records the selected package and Bitbucket repository configuration. A file-stored API-token profile is copied only when you explicitly select it for the password-protected Blueprint. Profiles that Booster will remove automatically are unavailable for transfer; provider-native or manually recorded expiry does not itself block transfer, and Transporter does not assess token permissions.', 'ran-booster-bitbucket' ); ?></p>
		<p><?php esc_html_e( 'On the target, keep the compatible Bitbucket add-on active and choose separately for each carried credential: import the copied material, use a saved Bitbucket credential on that site, or leave its packages unchanged. There is no credential or anonymous fallback. Preview writes no credential; Apply revalidates the exact repository before Core re-encrypts an imported credential with the target site’s key.', 'ran-booster-bitbucket' ); ?></p>
		<p><?php esc_html_e( 'Transfer copies a credential. It does not remove, revoke or rotate the source API token, and it cannot reconstruct a source-local automatic-removal date from an older Blueprint V1 archive.', 'ran-booster-bitbucket' ); ?></p>
		<p><?php esc_html_e( 'Blueprints do not carry webhook secrets, provider-side webhooks, deployment history, locks or source deployment policy. Recreate and test the Bitbucket webhook on the target site, then choose its deployment policy deliberately. Keep the normal database and filesystem backup as the recovery source for the complete WordPress site.', 'ran-booster-bitbucket' ); ?></p>

		<h3><?php esc_html_e( 'Deactivation, deletion and provider cleanup', 'ran-booster-bitbucket' ); ?></h3>
		<p><?php esc_html_e( 'Deactivating this add-on stops the bb provider from registering. Core keeps the managed package records, credentials, webhook secrets and deployment history unchanged, but Bitbucket packages remain unavailable until a compatible add-on is active again. Reactivation reconnects those records through their stored provider and stable repository identity.', 'ran-booster-bitbucket' ); ?></p>
		<p><?php esc_html_e( 'Deleting the add-on removes only its plugin files. It does not revoke Bitbucket API tokens, remove remote webhooks or delete Core-owned records. Before permanent retirement, remove the remote hooks in Bitbucket, revoke the API token at Atlassian, and follow Core’s documented package, credential and uninstall procedures.', 'ran-booster-bitbucket' ); ?></p>

		<h3><?php esc_html_e( 'Releases and support', 'ran-booster-bitbucket' ); ?></h3>
		<p><?php esc_html_e( 'Updates are supplied as verified GitHub release ZIPs with a matching SHA-256 checksum. Generated source archives are not distributable WordPress packages.', 'ran-booster-bitbucket' ); ?></p>
		<p><?php esc_html_e( 'For ordinary, non-sensitive support, use the repository’s GitHub issue tracker. Never post API tokens, account email addresses, webhook secrets, signed URLs, release assets or customer data in an issue. For a suspected security vulnerability, request a confidential contact route without disclosing the sensitive details.', 'ran-booster-bitbucket' ); ?></p>
		<p><a href="<?php echo esc_url( $ran_booster_bitbucket_support_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Bitbucket add-on support', 'ran-booster-bitbucket' ); ?><span class="screen-reader-text"><?php esc_html_e( ' (opens in a new tab)', 'ran-booster-bitbucket' ); ?></span></a></p>
