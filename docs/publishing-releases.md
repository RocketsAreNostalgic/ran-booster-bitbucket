# Publishing WordPress Releases with Bitbucket Pipelines

This guide provides a standalone, tag-triggered `bitbucket-pipelines.yml` recipe
that builds, verifies, and uploads a WordPress plugin or theme release archive
to Bitbucket Cloud Repository Downloads for RAN Booster's **Published Releases**
source.

## Prerequisites

1. **Bitbucket Cloud Standard or Premium plan:**
   Published Releases on Bitbucket Cloud use the Repository Downloads API, which
   requires a **Standard** or **Premium** plan. Bitbucket Cloud Free workspaces
   return HTTP `402` (`plan_feature_unavailable`) on `/downloads`; use **Branch**
   tracking on Free plans instead.
2. **Repository-root plugin or theme with valid WordPress headers:**
   Published Releases require the plugin or theme at the repository root
   (subdirectories are supported on Branch tracking only). Your main plugin PHP
   file (or theme `style.css`) must include:
   - `Plugin Name` (plugin) or `Theme Name` (theme)
   - `Version` matching the pushed tag without its leading `v` (for example,
     tag `v1.2.3` requires `Version: 1.2.3`; prerelease tag `v1.2.3-rc.1`
     requires `Version: 1.2.3-rc.1`)
   - `Update URI: https://bitbucket.org/<workspace>/<repo_slug>` (no trailing
     slash)
   - `Requires at least` and `Requires PHP`

   Plugin header example (`my-plugin.php`):

   ```php
   <?php
   /**
    * Plugin Name: My Plugin
    * Version: 1.2.3
    * Update URI: https://bitbucket.org/my-workspace/my-plugin
    * Requires at least: 7.0
    * Requires PHP: 8.3
    */
   ```

   Theme header example (`style.css`):

   ```css
   /*
   Theme Name: My Theme
   Version: 1.2.3
   Update URI: https://bitbucket.org/my-workspace/my-theme
   Requires at least: 7.0
   Requires PHP: 8.3
   */
   ```

3. **Enabled Bitbucket Pipelines and a secured Repository Access Token:**
   - Enable Pipelines in **Repository settings -> Pipelines -> Settings**.
   - Create a dedicated **Repository Access Token** in
     **Repository settings -> Access tokens -> Create Repository Access Token**
     with **only** `Repositories: Write` (`repository:write`). Keep this CI
     publishing token separate from the read-only credential stored in WordPress
     for RAN Booster.
   - Save the token under **Repository settings -> Pipelines -> Repository
     variables** with:
     - **Name:** `BITBUCKET_ACCESS_TOKEN`
     - **Value:** your Repository Access Token
     - **Secured:** enabled (masks the token in pipeline logs)
   - Never commit tokens to the repository or echo `$BITBUCKET_ACCESS_TOKEN` in
     pipeline commands. Choose a token expiry that matches your policy and
     rotate the variable before expiry.

## Release archive and tag rules

RAN Booster's Bitbucket release resolver (`BitbucketReleases`) enforces these
contracts:

- **Tag format:** Push SemVer tags starting with `v`, such as `v1.2.3` or
  `v1.2.3-rc.1` (tags with a hyphenated prerelease suffix are treated as preview
  releases). Do not include `+` build metadata, and keep tag names at or under
  100 bytes.
- **Single top-level folder:** The ZIP must extract to one top-level directory
  (`<slug>/...`) matching the installed WordPress plugin or theme directory
  name, containing the main plugin PHP file or theme `style.css`, with plain
  ASCII file paths and no `.git` or development-only files.
- **Versioned filename:** Upload one ZIP named `<repo_slug>-<version>.zip`
  (for example, `my-plugin-1.2.3.zip`, at most 128 characters matching
  `[A-Za-z0-9][A-Za-z0-9._-]*\.zip`).
- **Avoid ambiguous Downloads:** Never upload an unversioned `<repo_slug>.zip`
  alongside versioned archives, and never upload both
  `<repo_slug>-<version>.zip` and `<repo_slug>-v<version>.zip` for the same tag.
  Either triggers `package_asset_ambiguous` in Booster and rejects the release.
- **Listing bounds:** Booster scans up to 500 Downloads (5 pages of 100 items,
  1 MiB total response bytes) and 500 recent tags. Prune retired historical
  archives if a long-lived repository approaches 500 Downloads.
- **Manual vs. Automatic updates:** Bitbucket Downloads assets are mutable (no
  host-published digest or release lock). Manual release updates work by
  default; automatic updates from mutable releases are disabled in Core unless
  an administrator explicitly opts into Core's mutable-release setting.

## Standalone `bitbucket-pipelines.yml` recipe

Commit this file as `bitbucket-pipelines.yml` at the root of your plugin or
theme repository. Set `SLUG` if your installed WordPress directory name differs
from `$BITBUCKET_REPO_SLUG`, and set `HEADER_FILE` to `style.css` for a theme
(or your main plugin PHP filename if it differs from `${SLUG}.php`).

```yaml
image: php:8.3-cli

pipelines:
  tags:
    'v*':
      - step:
          name: Build, verify, and publish WordPress release ZIP
          script:
            - apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends curl git unzip
            - |
              set -euo pipefail

              # Single top-level folder inside the ZIP (must match the installed WordPress folder).
              SLUG="${BITBUCKET_REPO_SLUG}"
              # Main header file inside the package root: "<slug>.php" for a plugin, or "style.css" for a theme.
              HEADER_FILE="${SLUG}.php"

              if [ -z "${BITBUCKET_ACCESS_TOKEN:-}" ]; then
                echo "Missing secured repository variable BITBUCKET_ACCESS_TOKEN." >&2
                exit 1
              fi

              VERSION="${BITBUCKET_TAG#v}"
              ZIP="${BITBUCKET_REPO_SLUG}-${VERSION}.zip"
              UPDATE_URI="https://bitbucket.org/${BITBUCKET_WORKSPACE}/${BITBUCKET_REPO_SLUG}"

              # Packages committed files only (excluding .git and .gitattributes export-ignore paths).
              # If you add Composer or JS/CSS build steps, replace git archive by staging and zipping the built directory.
              git archive --format=zip --prefix="${SLUG}/" -o "$ZIP" HEAD

              STAGE="$(mktemp -d)"
              trap 'rm -rf "$STAGE"' EXIT
              unzip -q "$ZIP" -d "$STAGE"

              php -- "${STAGE}/${SLUG}/${HEADER_FILE}" "$VERSION" "$UPDATE_URI" "$BITBUCKET_TAG" "$ZIP" <<'PHP'
              <?php
              [$script, $file, $version, $expectedUri, $tag, $zipName] = $argv;
              if (
                  strlen($tag) > 100
                  || str_contains($tag, '+')
                  || 1 !== preg_match('/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*)?\z/D', $version)
              ) {
                  fwrite(STDERR, "Invalid SemVer tag (no + build metadata allowed): {$tag}\n");
                  exit(1);
              }
              if (strlen($zipName) > 128 || 1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\.zip\z/iD', $zipName)) {
                  fwrite(STDERR, "Invalid release ZIP filename: {$zipName}\n");
                  exit(1);
              }
              if (!is_file($file)) {
                  fwrite(STDERR, "Missing package header file: {$file}\n");
                  exit(1);
              }
              $h = str_replace("\r", "\n", (string) file_get_contents($file, false, null, 0, 8192));
              $get = static fn (string $k): string => preg_match('/^[ \t\/*#@]*' . preg_quote($k, '/') . ':(.*)$/mi', $h, $m)
                  ? trim((string) preg_replace('/\s*(?:\*\/|\?>).*/', '', $m[1]))
                  : '';
              $nameHeader = str_ends_with($file, '/style.css') ? 'Theme Name' : 'Plugin Name';
              if ($get($nameHeader) === '') {
                  fwrite(STDERR, "Missing required {$nameHeader} header.\n");
                  exit(1);
              }
              if ($get('Version') !== $version) {
                  fwrite(STDERR, "Header Version mismatch (expected {$version}).\n");
                  exit(1);
              }
              if ($get('Update URI') !== $expectedUri) {
                  fwrite(STDERR, "Header Update URI mismatch (expected {$expectedUri}).\n");
                  exit(1);
              }
              if ($get('Requires at least') === '' || $get('Requires PHP') === '') {
                  fwrite(STDERR, "Missing Requires at least or Requires PHP header.\n");
                  exit(1);
              }
              PHP

              find "$STAGE" -type f -name '*.php' -print0 | xargs -0 -r -n 1 php -l >/dev/null

              printf 'header = "Authorization: Bearer %s"\n' "$BITBUCKET_ACCESS_TOKEN" | curl \
                --fail-with-body \
                --silent \
                --show-error \
                --request POST \
                --config - \
                --form "files=@${ZIP}" \
                "https://api.bitbucket.org/2.0/repositories/${BITBUCKET_WORKSPACE}/${BITBUCKET_REPO_SLUG}/downloads"
```

## Excluding development files

`git archive` omits `.git/` automatically and honors `.gitattributes`
`export-ignore` entries. Add a `.gitattributes` file to exclude CI configs,
tests, and tooling from the release ZIP:

```gitattributes
.gitattributes export-ignore
.gitignore export-ignore
bitbucket-pipelines.yml export-ignore
tests/ export-ignore
```

## Packages with Composer or asset build steps

`git archive` packages committed files only and ignores untracked build output
such as `vendor/` or compiled JS/CSS assets. If your release requires a build
step:

1. Include `zip` in the `apt-get install` line, and make sure your build
   toolchain is available — `php:8.3-cli` does not preinstall Composer or
   Node.js/npm, so either install them in the step (for example, `composer` or
   `nodejs npm`) or switch `image:` to a container that includes PHP 8.3 and
   your required build tools.
2. Run your production build (for example, `composer install --no-dev
   --optimize-autoloader` or `npm ci && npm run build`).
3. Stage only the shipped files into a temporary `"$BUILD/${SLUG}"` directory
   (excluding `.git`, `node_modules`, tests, and CI files), then create the ZIP
   from that staged root before running the header, `php -l`, and upload steps:

   ```sh
   BUILD="$(mktemp -d)"
   mkdir -p "${BUILD}/${SLUG}"
   # Copy only the files your plugin or theme ships at runtime into "${BUILD}/${SLUG}".
   (cd "$BUILD" && zip -qr "${BITBUCKET_CLONE_DIR}/${ZIP}" "$SLUG")
   rm -rf "$BUILD"
   ```

## Publishing a release

1. Update the `Version` header in your main plugin file or theme `style.css` and
   commit the change.
2. Push a matching `v`-prefixed tag:

   ```sh
   git tag v1.2.3 && git push origin v1.2.3
   ```

3. Confirm the Bitbucket Pipeline step succeeds and that
   `<repo_slug>-1.2.3.zip` appears under **Downloads** in Bitbucket Cloud.
4. In WordPress, install or update the package in RAN Booster using the
   **Published Releases** source.

## References

- [Deploy build artifacts to Bitbucket Downloads](https://support.atlassian.com/bitbucket-cloud/docs/deploy-build-artifacts-to-bitbucket-downloads/)
- [Variables and secrets in Bitbucket Pipelines](https://support.atlassian.com/bitbucket-cloud/docs/variables-and-secrets/)
- [Bitbucket Cloud Access Tokens](https://support.atlassian.com/bitbucket-cloud/docs/access-tokens/)
