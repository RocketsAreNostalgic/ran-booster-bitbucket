# RAN Booster Bitbucket add-on

This repository is a dependent RAN Booster add-on, not a standalone plugin.

## Critical: nothing from a local machine goes public

Treat everything on GitHub as public: PR and issue titles and bodies, comments, reviews, commit
messages, branch names, release notes, source, and docs. Editing a post doesn't remove the old text.

- **Never include** a real path from your machine (`/Users/...`, `/home/<name>/...`, `C:\...`,
  `file://...`, a worktree, or a temporary folder), a computer or login name (GitHub usernames are
  fine), a local site's name or URL (plain `localhost` is fine), or a link that only opens on one
  machine (`t3-thread://...`). This includes pasted commands, test output, and screenshots.
- **Write instead** a path inside the repository, or `/path/to/ran-booster-bitbucket` if it has to be
  absolute. To link to a file, use its full `https://github.com/...` address at a commit.
- **Check before you commit or post.** Search the exact text for your home folder, login name, and
  local site names, then run this on it:

  ```sh
  grep -nE '/Users/|/home/|file://|t3-thread:|Local( |%20)Sites|/private/tmp|/var/folders|[A-Za-z]:\\|\.local([^[:alnum:]_-]|$)'
  ```

  Don't go ahead until every match is gone or is a made-up example. Reviewers check the PR's title,
  body, comments, and commit messages as well as the diff.
- **If something is already public,** edit the post, or fix the file in a new commit. Never rewrite
  pushed history. Then tell the owner. Pass this rule on to every agent you brief.

## Runtime contract

- RAN Booster is required. This add-on supports exactly Provider API `17` and the official-suite
  Add-on API `18` generation, WordPress 7.0+, and PHP 8.3+; PHP 8.4 is recommended, not required.
- The exact tag, tag-target commit, and archive-source commit in
  `extra.ran-booster-core-certification` identify the immutable Core release used for released-host
  qualification. It is not a second runtime version gate: if Core keeps the same published Provider
  API 17 / Add-on API 18 generation, rely on that public compatibility contract rather than
  inferring a private minimum version from unchanged interfaces.
- Provider API `17` supplies bounded activity progress through ArchiveRequest and optional
  host-protocol published releases via `RepositoryReleaseSupport` (implemented over Bitbucket Cloud
  Tags + Downloads). Diagnostics retain bounded typed results; do not add a general logging channel
  or local fallback.
- Bitbucket implements the optional `RepositoryWebhookLifecycle` capability (version 4) backed by Core's `StatelessWebhookLifecycleRunner`, supporting Atlassian User API tokens and resource-scoped Access Tokens, lossless `{uuid}` <-> lowercase RFC-4122 `hook_id` mapping, and honest `ping_unsupported` with zero remote calls because Bitbucket Cloud has no remote webhook ping endpoint. Keep repository read credentials read-only and use a dedicated credential with Bitbucket Cloud Webhooks permissions when opting into Booster-managed webhooks.
- On a missing or incompatible Core, register no provider, make no remote calls, and render only the
  safe administrator compatibility notice.
- The add-on may intentionally use public RAN Booster runtime classes through Core's shipped
  production autoloader after the runtime API guard. Do not vendor, copy, or ship RAN Booster
  production or test code.
- Do not read Core sidecar paths, persist credentials, assume deployment authority, or reach into
  Core container/storage internals. Provider credentials arrive only through
  `ProviderCredentialStore`; authenticated delivery diagnostics and webhook-profile presence checks
  use only the provider-bound `AuthenticatedWebhookDeliveryEvidenceReader` supplied by Provider
  API 17 registration.
- The add-on owns one non-interactive guide at
  `ran_booster_documentation_sections_after_provider_bb`. It receives only the canonical
  documentation URL and administration scope, imports no Core documentation classes, and must not
  add forms, nonces, remote calls, assets, mutations, or service acquisition to that callback.

## Development, standards, and release

- **Worktree & checkout hygiene:** Do not create unrequested clones, extra worktrees, or
  stacked/accumulator branches; report unexpected local worktrees or branches without reusing,
  switching to, or deleting them. A PR reviewer may use one temporary `git worktree add --detach`
  outside this repository and any WordPress site tree (no commits or branches) and must remove it
  when done.
- Released certification tests require the exact sibling Core checkout recorded in
  `extra.ran-booster-core-certification`. Set `RAN_BOOSTER_CORE_PATH` only when that checkout lives
  elsewhere.
- Quality and local host checks use default released mode against the exact `beta.60` certification
  tuple. Leave `RAN_BOOSTER_CORE_TEST_MODE` unset. Explicit candidate mode remains a test-only
  facility for separately reviewed source changes, using `extra.ran-booster-core-candidate`; it
  never certifies publication. Release admission requires the immutable released host and installed
  proof. No candidate-to-release fallback is permitted.
- Bitbucket tests consume Core's shipped `autoload.php` and public production contracts. Install
  only the exact configured Core checkout's locked production Composer dependencies with
  `composer install --no-dev`; do not install Core development dependencies or import Core-owned
  test fixtures.
- Run `composer install` and `composer check` for the Core-independent source-quality contract,
  including maintained-PHP coverage drift and its negative controls. With the exact configured Core
  checkout available through `RAN_BOOSTER_CORE_PATH` and its generated production dependency
  autoloader identified by `RAN_BOOSTER_CORE_VENDOR_AUTOLOAD`, run `composer check:host` for
  blocking level-8 analysis, Core-backed unit tests, and the candidate contract; `composer analyze`
  runs the required PHPStan gate separately and `composer build:release` builds the release archive.
  The add-on owns all PHP tooling in its own `vendor/`; Core is a production-contract fixture, not
  a packaged or development dependency.
- **PHPCS and PHPStan policy:** PHPCS/PHPCBF cover all maintained product, test, CLI, and `.stub`
  PHP through the same profile; the coverage guard rejects PHPCS include/exclude selectors,
  `phpcs-only`/`phpcbf-only` attributes, and blanket suppressions. Owned inherited methods and
  locals are enforced, and the standalone-variable diagnostic exemption stays restricted to the
  guarded bootstrap, installed-site, and CLI files. Product source retains only the occurrence-local
  `base64_encode` exception for Bitbucket HTTP Basic credentials; the HTTP `.stub` retains only its
  exact `wp_remote_get` and `wp_remote_request` prefix exceptions. PHPStan blocks at level 8 for both production and
  root-discovered development PHP (excluding already-covered production paths, dependencies, and
  generated roles) with no baseline or broad ignore list; fixture symbols never enter the product
  profile. Narrow occurrence-local annotations for locked PHPStan discovery internals and JSON type
  assertions require independent review — green checks alone do not authorize new exceptions.
- **Merging and releases (Profile B):** Every PR requires independent review against its exact
  base/head SHAs, and **agents never merge without explicit owner authorization** for that specific
  PR (including Release Please PRs). Prefer **Squash and merge** for ordinary PRs, never
  rebase-merge, and **use Create a merge commit (never squash or rebase) for
  `chore(main): release ...` PRs**.
- Releases are immutable GitHub artifacts. Release Please owns version/changelog/release-PR/tag/
  draft-release lifecycle and the pinned shared Profile B workflow owns exact tested-asset
  promotion. Keep the entry header, `readme.txt` stable tag, Release Please manifest, and changelog
  aligned; Quality must emit the exact ZIP, checksum, and `ran-profile-b-promotion.json` consumed by
  shared Profile B. Do not add repository-local candidate markers, version engines, publisher state
  machines, mutable recovery, WordPress.org/SVN publishing, or ship `vendor/`, tests, Git metadata,
  caches, credentials, or Core files. Follow `RELEASE.md` as the authoritative release procedure.

## Splits and pre-implementation LoC budget gate

- **Split only at a one-way boundary.** A new helper or collaborator takes values in and returns a
  result. It never changes its caller's state (by reference, callback, or shared mutable object),
  never takes a flag that selects one caller's behavior, and never only forwards a call. Injected
  dependencies such as clocks or WordPress readers are fine; otherwise keep the code together.
- **Pre-implementation LoC budget gate:** Before coding any PR projected to exceed **`+100` net
  production NCLOC** (or **`+400` net test NCLOC**), **any `perf` change exceeding `+50` net
  production NCLOC**, or **any work that would exceed an already-approved feature budget**, stop
  and obtain explicit maintainer sign-off with receipts: exact projected prod/test NCLOC delta, why
  simplifying existing code cannot solve it, and — for `perf` — a measured before/after benchmark
  on a representative production setup (e.g. warm OPcache, not cold-only micro-cases) proving the
  gain justifies the complexity. Lightweight spikes and prototypes used to size the change or
  gather these receipts are allowed before sign-off; do not open the implementation PR from them
  until it is given. Once a feature's projected budget is approved, proceed without re-gating
  unless implementation exceeds it. Adding `0` new concrete types never exempts net growth poured
  into existing files.

## External AI agent prohibition and attribution

Do not invoke, delegate work to, tag, enable, or otherwise use Blacksmith [code]smith,
`@codesmith-bot`, Blacksmith Autofix, Blacksmith CI Tuning, Blacksmith Testbox agents,
or any other Blacksmith AI/agent feature.

Blacksmith may be used only as infrastructure for ordinary GitHub Actions runners where
the repository workflow explicitly specifies a Blacksmith runner.

Do not click or trigger "Enable autofix", do not ask [code]smith to investigate or repair
CI, and do not call Blacksmith agent/MCP/CLI/API features that perform AI inference.

If CI fails, inspect GitHub Actions logs directly and diagnose/fix the failure yourself.

This prohibition is a cost-control requirement and must not be overridden by convenience,
CI failure, review comments, or suggestions from GitHub/Blacksmith UI.

AI tools are tools, not authors: never add `Co-Authored-By`, `Generated with`, or any AI
attribution to commits, PRs, issues, reviews, release notes, or docs.
