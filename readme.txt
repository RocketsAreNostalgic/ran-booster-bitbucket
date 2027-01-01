=== RAN Booster for Bitbucket Cloud ===
Contributors: rocketsarenostalgic
Tags: git, deploy, deployment, bitbucket
Requires at least: 7.0
Tested up to: 7.0
Requires PHP: 8.3
<!-- x-release-please-start-version -->
Stable tag: 0.1.0-beta.25
<!-- x-release-please-end -->
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Bitbucket Cloud support for RAN Booster, by Rockets Are Nostalgic.

== Description ==

This add-on restores the familiar Bitbucket Cloud tab in a compatible RAN
Booster installation. It supports public and private repository discovery,
Atlassian User API token and resource-scoped Access Token (Repository, Project,
and Workspace) credential validation, archive preparation (with User API tokens
for private branch ZIPs), published releases over Bitbucket Downloads and Tags,
webhook handling, repository webhook lifecycle management and diagnostics. Its
add-on-owned Documentation guide covers token permissions,
`RAN_BOOSTER_BB_TOKEN` constant formats, package connection, Booster-managed and
manual webhook setup, Transporter recovery, deactivation and support.

This free official add-on is distributed as a verified GitHub release artifact,
not through WordPress.org. It also serves as the production-shaped reference for
maintained provider extensions. It performs no provider registration or remote calls when RAN
Booster Provider API 17 or Add-on API 18 is absent or incompatible. Optional
repository webhook lifecycle management uses a dedicated Bitbucket Cloud
credential with Webhooks permissions; manual webhook setup remains available.

== Installation ==

1. Install and activate a compatible RAN Booster release.
2. Download this add-on's ZIP and checksum from the same GitHub release. Do not
   use GitHub's generated source archives.
3. Verify the checksum, then upload and activate the ZIP through WordPress.
4. Open RAN Booster. The Bitbucket tab appears directly after GitHub.
5. Open RAN Booster Documentation for the complete Bitbucket operational guide.

Transporter copies only explicitly selected eligible file-stored credentials.
Each carried credential requires an explicit import, saved-target or leave
choice on a target where this compatible add-on is active; there is no fallback
and no token permission assurance. Copying does not revoke or rotate the source
API token.

== Releases, updates, and support ==

Install updates from the repository's GitHub Releases page using the ZIP and
checksum attached to the same release. This add-on is not distributed through
WordPress.org and does not currently register an automatic update service.

Use the GitHub issue tracker for ordinary support. Follow the repository's
security policy for vulnerabilities. Never post credentials, webhook secrets,
signed URLs, release assets, customer data or vulnerability details in a
public issue.

Notices and trademarks: https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/blob/main/NOTICE.md

== Changelog ==

= 0.1.0-alpha.1 =
* Initial standalone Bitbucket Cloud provider release.
