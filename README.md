![RAN Booster for Bitbucket Cloud — Deploy WordPress plugins and themes from Bitbucket Cloud.](docs/assets/banner-1544x500.png)

# RAN Booster for Bitbucket Cloud

Archive preparation reports resolving and verified revision stages through the public
progress handle. Core owns the enclosing check outcome; no local activity store
or logging channel is added.

RAN Booster for Bitbucket Cloud is the free Bitbucket provider for RAN Booster. It
registers the `bb` provider and adds the Bitbucket settings tab through Provider
API 17. The add-on requires Add-on API 18 and inserts its operational guide
after Core's Bitbucket provider documentation.

## Compatibility and safety

- Requires WordPress 7.0+, PHP 8.3+ (PHP 8.4 recommended), and exactly RAN Booster Provider API 17 and Add-on API 18.
- Released-host qualification uses immutable Core `v1.0.0-beta.60`, tag target and archive-source commit `eb4588f3089f152f3a449c7b84f04ce6c1db7993`. Its archive SHA-256 is `75cf00c56651c0cced4b557397cc399472ff9a6c9df417fed90f524187c3e801`. Publication also requires installed proof against this genuine archive.
- `Requires Plugins: ran-booster` declares Core as a package dependency, but WordPress does not check Booster's APIs. The add-on checks `RAN_BOOSTER_PROVIDER_API_VERSION`, `RAN_BOOSTER_ADDON_API_VERSION` and the supported runtime mode; a missing or incompatible API boundary disables provider registration and remote calls.
- Provider API 17 supplies bounded archive progress, not a general logging capability. Diagnostics return bounded `ProviderDiagnosticResult` values to Core and never send exceptions or vendor text through a logging facade.
- If Core is missing or incompatible, the add-on displays a compatibility notice only to administrators who can activate plugins.
- Credentials come only from Core's provider-bound `ProviderCredentialStore` (or `RAN_BOOSTER_BB_TOKEN` associative array constant with optional `kind` defaulting to `api-token` for Atlassian User API tokens over HTTP Basic, or `workspace-access-token`, `project-access-token` with `project`, and `repository-access-token` with `repository` for resource-scoped Access Tokens over HTTP Bearer). Resource-scoped Access Tokens work across REST API 2.0 validation, browsing, path inspection, diagnostics, and Published Releases (Downloads API); private branch-tracking ZIP archives require an Atlassian User API token. Authenticated webhook-delivery diagnostics and webhook-profile presence checks use Core's provider-bound `AuthenticatedWebhookDeliveryEvidenceReader`, supplied by Provider API 17 registration. The add-on neither stores credentials nor reads Core's sidecar paths, service container, database repositories or test fixtures.
- The provider declares shared `ExtensionMetadata` branding, version, and repository/support links on `ProviderMetadata::$extension`, and implements `RepositoryReleaseSupport` over Bitbucket Cloud Git Tags and Repository Downloads (which requires a Bitbucket Cloud Standard or Premium plan; Branch tracking works on Free plans). See [Publishing WordPress Releases with Bitbucket Pipelines](docs/publishing-releases.md) for a standalone `bitbucket-pipelines.yml` release recipe.
- Bitbucket Cloud and GitHub differ in tokens, published releases, webhooks and rate limits. Read [How Bitbucket Cloud differs from GitHub](docs/bitbucket-vs-github.md) before you create a token.
- The provider implements the optional `RepositoryWebhookLifecycle` capability (version 4) backed by Core's `StatelessWebhookLifecycleRunner` so administrators can set up, validate, repair, and remove one Booster-owned Bitbucket Cloud repository webhook per managed repository using a dedicated credential with Bitbucket Cloud Webhooks permissions (or continue configuring webhooks manually). Bitbucket Cloud has no remote test-ping endpoint, so `ping()` returns `ping_unsupported` with zero remote calls and delivery verification updates on the next signed push. Its webhook diagnostics also report whether Core has authenticated a delivery and whether that delivery matched a managed package.
- The documentation callback is non-interactive. It receives no Core object or facade and makes no remote calls.

## Install and operate

1. Install and activate a RAN Booster release that provides Provider API 17 and Add-on API 18.
2. Download `ran-booster-bitbucket-<version>.zip` and its `.sha256` file from
   the same GitHub release. Do not use GitHub's generated source archives.
3. Verify the checksum, then upload and activate the ZIP through WordPress's
   Plugins screen.
4. Open RAN Booster. The Bitbucket tab appears after GitHub.
5. Open RAN Booster's Documentation tab for the add-on's guide to API-token
   permissions, package connection, publishing releases with Bitbucket
   Pipelines ([full recipe](docs/publishing-releases.md)), Booster-managed and
   manual webhook setup, Transporter recovery, deactivation and support.

Transporter copies only eligible file-stored credentials selected for export.
On a target with a compatible version of this add-on active, each carried
credential requires a separate choice: import the copied credential, use a
saved Bitbucket credential, or leave its packages unchanged. There is no
credential or anonymous fallback, and Transporter does not assess token
permissions. Copying does not revoke or rotate the source API token.

Deactivating the add-on stops it from registering the `bb` provider. It owns no
installation records or credential storage to remove.

## Development

This is a dependent add-on, not a generic standalone plugin. Development tests
use the exact Core release in `extra.ran-booster-core-certification`: beta.60 at
`eb4588f3089f152f3a449c7b84f04ce6c1db7993`. Check it out in a separate Core
checkout at `../ran-booster` and install only its locked production dependencies.
The suite loads Core's shipped `autoload.php` and public production contracts.
Leave candidate mode unset for released-host qualification:

```sh
composer install
composer check
git -C ../ran-booster checkout --detach v1.0.0-beta.60
(cd ../ran-booster && composer install --no-dev --no-interaction --prefer-dist --no-progress)
unset RAN_BOOSTER_CORE_TEST_MODE
export RAN_BOOSTER_CORE_PATH=../ran-booster
export RAN_BOOSTER_CORE_VENDOR_AUTOLOAD=../ran-booster/vendor/autoload.php
composer check:host
composer analyze
composer build:release -- "$(git rev-parse HEAD)"
```

`composer check` is the Core-independent source-quality contract used by the
shared PHP provider. It also checks that maintained product PHP remains directly
selected by PHPStan and PHPCS/PHPCBF, including future root files.
`composer check:host` adds blocking level-8 PHPStan analysis,
the Core-backed unit and release-candidate contracts and is required for the
source handoff against the exact certified Core release. It does not replace
release certification or installed proof.

Set `RAN_BOOSTER_CORE_PATH` if the exact configured Core checkout is elsewhere and set `RAN_BOOSTER_CORE_VENDOR_AUTOLOAD` to that checkout's generated `vendor/autoload.php` when running Core-backed source tests or analysis.
Quality and local host checks use the released certification tuple by default;
no fallback to candidate mode is allowed. Explicit candidate mode remains a
test-only facility for a separately reviewed future Core source change. It never
substitutes for the immutable released archive and installed proof described in
[RELEASE.md](RELEASE.md).
Do not import Core-owned test fixtures into this repository. The add-on owns its
PHP tools in its local `vendor/`, but never packages a vendor tree or Core code
in the release artifact. PHPStan is a blocking, Bitbucket-only host gate; read
the rules in [CONTRIBUTING.md](CONTRIBUTING.md) before adding an exception. Raising
its level or adopting it elsewhere needs the owner's decision.

## Releases and support

Releases are GitHub artifacts built and checked by the repository's release
workflow, not WordPress.org/SVN publications. To upgrade, download the ZIP and
checksum attached to the same release. The plugin's `Update URI` prevents
WordPress.org from claiming its update channel; this add-on does not currently
register an automatic update service.

See [RELEASE.md](RELEASE.md) and use Conventional Commits as described in
[CONTRIBUTING.md](CONTRIBUTING.md). Report ordinary issues through the
repository's GitHub issue tracker. Report vulnerabilities through the
[security policy](SECURITY.md), and never put credentials, webhook secrets,
signed URLs, release assets, or customer data in a public issue.

## License

Licensed under [GPL-2.0-or-later](license.txt). That doesn't cover the Rockets Are Nostalgic™ and RAN Booster™ names and logos, which are our trademarks. [Notices](NOTICE.md) says more about them, and lists the credits.

This is a third-party add-on. It isn't affiliated with or endorsed by Atlassian, which owns Bitbucket.
