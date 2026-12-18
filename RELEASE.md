# Release process

RAN Booster Bitbucket is released as an immutable verified GitHub artifact, never through WordPress.org or SVN.

## Architecture

Release Please owns version semantics, changelog, release PR, tag and draft GitHub Release creation. The pinned shared RAN Profile B workflow owns exact successful-main admission, bounded exact Release Please candidate Quality dispatch, exact tested-asset promotion and immutable publication.

The repository owns only its product-specific evidence:

- `Quality` builds and verifies the Bitbucket ZIP and checksum from the exact revision under test;
- the promotion manifest binds those exact bytes to the Quality revision and expected release tag;
- repository Quality checks the exact pinned Core source contract and source tests;
- the release-candidate lane installs and reads back the exact candidate ZIP;
- `Certified Core installed proof` gates release admission by exercising the add-on beside the immutable certified Core release in WordPress 7.0.3.

Do not recreate local Release Please lifecycle state, candidate markers, custom version semantics, merge geometry, trusted-run discovery, mutable recovery, or a repository-local publisher.

## Contributor release checks

1. Review the Release Please pull request, including the plugin header, `readme.txt`, manifest and changelog versions.
2. Run `composer check` for the Core-independent source-quality contract, including the maintained-PHP analysis/standards coverage drift guard and its negative controls.
3. Check out the exact Core release recorded in `extra.ran-booster-core-certification`, install its locked production dependencies, set `RAN_BOOSTER_CORE_PATH` and `RAN_BOOSTER_CORE_VENDOR_AUTOLOAD`, and run `composer check:host`.
4. `composer check:host` includes required level-8 PHPStan analysis before the host tests. Analysis errors fail the aggregate and the full repository Quality lane. `composer analyze` is available as a focused rerun; it is not an additional release step or an advisory gate. Direct analysis covers all shipped PHP: `autoload.php`, the plugin entrypoint, `src/`, `views/` and `index.php`. The current certified host is immutable Core beta.55.
5. Run `composer build:release -- "$(git rev-parse HEAD)"`, then run `composer verify:release -- "build/ran-booster-bitbucket-<version>.zip" "$(git rev-parse HEAD)"` for the resulting ZIP. Preserve the package allowlist and exclusion of tests, vendor, Core code, caches, credentials and development tooling.
6. Preserve the certified Core tuple in `composer.json`: exact immutable release tag, tag-target commit and archive-source commit.
7. Do not manually publish, replace or clobber release assets. A bad artifact is corrected by a new qualified version.

## Automated release path

```text
ordinary PR / main
→ full Quality
→ exact tested ZIP + checksum + promotion manifest
→ certified immutable Core installed proof for that exact main SHA
→ shared Profile B exact successful-main admission
→ Release Please
→ exact candidate Quality when a release PR exists
→ draft release bound to the admitted main revision
→ upload/reconcile only the exact Quality assets
→ immutable publication + readback
```

`workflow_dispatch` on `Quality` is intentionally input-free. The shared Profile B workflow dispatches the canonical Release Please branch when exact candidate qualification is required; the repository validates that the dispatched revision is the unique bot-owned Release Please candidate before treating it as the release-candidate lane.

Candidate content validation compares the actual pull-request base and head. The net change must contain exactly the four generated release files with aligned versions, preserved changelog history and no unrelated bootstrap or readme edits. Ancestry, commit count and merge-parent order do not determine content validity; missing content from the supplied base still fails the complete diff. Refreshing a candidate from main requires qualification against its refreshed pull-request base. Repository merge policy still applies.

The reduced candidate lane relies on that content boundary: production code, dependencies, tests and workflow configuration must match the supplied base, apart from the generated version values. It therefore skips the repository-specific quality job while retaining shared PHP quality, building and verifying the exact candidate archive, and installing and reading back that ZIP. Ordinary PRs and main continue through full Quality; candidate validation does not establish that a previously captured base is still current.

The release workflow is a thin caller pinned to the reviewed shared Profile B implementation. It does not rebuild release bytes. The shared promoter downloads the exact run/attempt artifact named by the successful main Quality run and requires the promotion manifest to bind repository, admitted SHA, tag, asset names and SHA-256 digests. Missing, conflicting or expired evidence fails closed.

Release Please is configured with `draft: true` and `force-tag-creation: true`. Publication occurs only after the exact tested assets have been attached and read back. GitHub immutable releases remain an external production constraint.

## Certified Core installed proof

`tests/WordPress/bitbucket-installed-proof.sh` remains the repeatable installed boundary. It verifies both archives, Core release provenance, the installed Bitbucket tree, normal dependency activation, public provider registration, authenticated-delivery diagnostics and cleanup.

The reusable `Certified Core installed proof` workflow downloads the immutable Core GitHub release named by the certification record, validates release target, asset digest and checksum, installs WordPress 7.0.3, then runs the same disposable proof against the exact successful main Quality SHA supplied by the release caller. The release job depends on this proof succeeding; failure or a skipped proof prevents shared Profile B admission, including after a release PR merges. Full pull-request Quality also calls this same proof for the exact PR head and requires success before its terminal gate passes. This catches installed compatibility regressions before merge. Main release admission retains its separate proof of the exact successful main SHA. Manual dispatch remains available for certification diagnosis and does not invoke publication.

## API 16 released-host qualification

Source Quality and local host checks use default released mode against immutable
Core beta.55, pinned in `extra.ran-booster-core-certification`. The tag target and
embedded archive-source commit are verified independently. Candidate mode is a
test-only facility for future source changes and is not used for release admission.

Released-host analysis and unit checks do not replace the separate certified
installed proof. That proof must pass for the final source revision before Release
Please can refresh the candidate. After refresh, qualify the exact candidate again.

The active native **Protect main** rule permits both merge commits and squash merges. Squash ordinary source pull requests by default, and use a merge commit only when the separate commits are worth keeping; see [CONTRIBUTING.md](CONTRIBUTING.md). Rebase merging is not permitted.

Bot-owned Release Please pull requests retain the qualified **Create a merge commit** procedure. The native rule does not enforce this release-specific restriction: the owner must select the qualified method. Squashed release publication requires separate qualification against the pinned shared Profile B workflow before changing this procedure. Its release SHA, tag target and promoted archive source must all match the exact admitted successful-main Quality SHA; unchanged candidate content alone does not prove that publication contract.
