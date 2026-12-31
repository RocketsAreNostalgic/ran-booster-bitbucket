# How Bitbucket Cloud differs from GitHub

RAN Booster manages plugins and themes from Bitbucket Cloud and GitHub through
the same screens, but the two services don't offer the same things. This page
is for the developer or administrator who connects a Bitbucket repository. Read
it before you create a token, because the token you choose decides whether a
private repository can use **Branch** tracking.

## Which token should I create?

| What you want to do | Create |
| --- | --- |
| Track a branch in a **private** repository | An **Atlassian API token** |
| Install **Published Releases** from a private repository (needs a Standard or Premium plan) | A read-only **Repository Access Token** |
| Use a **public** repository | No token |

For example, an agency that installs one private client plugin from Published
Releases can use a Repository Access Token that reads only that repository. If
the same site tracks the plugin's `develop` branch instead, it needs an Atlassian
API token.

An Atlassian API token works for everything Booster does with Bitbucket. Access
Tokens reach less if they are exposed, so prefer one unless you need private
branch tracking.

## At a glance

| | Bitbucket Cloud | GitHub |
| --- | --- | --- |
| Credentials | Atlassian API token, or a Repository, Project or Workspace Access Token | Fine-grained or classic personal access token |
| Private branch tracking | Atlassian API token only | Either kind of token |
| Where a published release comes from | A Git tag and a ZIP in Repository Downloads | A GitHub Release and its attached ZIP |
| Plan needed for Published Releases | Standard or Premium | Any |
| Can the host lock a published ZIP? | No | Yes, with immutable releases |
| Webhook test | Push a commit | Booster can send a ping |
| Repository list | One workspace per credential | The repositories the token can reach |

## Credentials

### Atlassian API token

In your Atlassian account's security settings, choose
[**Create API token with scopes**](https://support.atlassian.com/bitbucket-cloud/docs/create-an-api-token/).
A token without scopes doesn't work with Bitbucket. Select **Bitbucket** as the
app, set an expiry date, and give the token only the `read:repository:bitbucket`
scope so that it can't change your code.

Save it in Booster with the account email address and the workspace slug.

The token belongs to a person. If that person loses access to the workspace or
repository, Booster loses it too.

### Access Tokens

These belong to a repository, project or workspace instead of a person. Give
them only the **Repositories: Read** permission, then save them with the details
that match their type:

| Type | Reaches | Save it with |
| --- | --- | --- |
| Repository Access Token | One repository | Workspace slug and repository slug |
| Project Access Token | The repositories in one project | Workspace slug and project key |
| Workspace Access Token | The repositories in one workspace | Workspace slug |

Atlassian lists [Project and Workspace Access Tokens](https://support.atlassian.com/bitbucket-cloud/docs/access-tokens/)
as Premium features.

With an Access Token, Booster can browse and look up repositories, check paths,
run diagnostics, install Published Releases, and track branches in public
repositories. It can also manage webhooks if the token has the extra permissions
described under [Webhooks](#webhooks).

### Why can't an Access Token track a private branch?

Booster installs a branch from the ZIP that Bitbucket builds for a commit.
Bitbucket doesn't accept Access Tokens for that download when the repository is
private. Atlassian tracks the request to change this in
[BCLOUD-22436](https://jira.atlassian.com/browse/BCLOUD-22436) and
[BCLOUD-22513](https://jira.atlassian.com/browse/BCLOUD-22513).

Booster stops before the download and leaves the installed package as it was. It
doesn't try another saved credential or continue without one. To fix it, do one
of these:

- Save an Atlassian API token and select it for the package.
- Switch the package to **Published Releases**, if the workspace has a Standard or
  Premium plan and the package is at the repository root.

### App passwords

Atlassian has replaced app passwords with API tokens, and Booster doesn't support
them. Create an Atlassian API token or an Access Token instead.

## Published Releases

Bitbucket has no equivalent of a GitHub Release. Booster builds one from two
parts: a version tag, such as `v1.2.3`, and a ZIP with a matching name in the
repository's **Downloads**, such as `my-plugin-1.2.3.zip`.

This changes three things:

- **You need a Standard or Premium plan.** On a Free workspace, Bitbucket answers
  requests for Downloads with HTTP `402`, and Booster reports that the plan
  doesn't include the feature. Use **Branch** tracking on a Free plan.
- **There are no drafts.** A release is available once both its tag and its ZIP
  are there. A hyphen in the version, as in `1.2.3-rc.1`, marks it as a
  prerelease.
- **The ZIP can be replaced.** Bitbucket doesn't lock a download or publish a
  checksum for it. For that reason, you can update by hand, but automatic updates
  stay off until an administrator allows them for releases that can change.

As on GitHub, the package must be at the repository root. To install from a
subdirectory, use **Branch** tracking.

[Publishing WordPress Releases with Bitbucket Pipelines](publishing-releases.md)
has the naming rules and a pipeline you can copy.

## Webhooks

Booster can create, check, repair and remove its own webhook in a Bitbucket
repository. It leaves other webhooks alone. Use a separate credential for this,
so the one that downloads code stays read-only:

| Credential | Permissions |
| --- | --- |
| Atlassian API token | `read:repository:bitbucket`, `read:webhook:bitbucket`, `write:webhook:bitbucket`, `delete:webhook:bitbucket` |
| Access Token | **Repositories: Read**, and **Webhooks: Read and write** |

For an API token, the Atlassian account also needs administrator access to the
repository. The scopes alone aren't enough to create a webhook.

### Why is there no test ping?

GitHub can send a test event to a webhook on request. Bitbucket Cloud can't: its
[list of webhook events](https://api.bitbucket.org/2.0/hook_events/repository)
has no ping. The `diagnostics:ping` event you may find in Atlassian's
documentation belongs to Bitbucket Data Center, a different product.

If a ping is requested, Booster returns `ping_unsupported` without contacting
Bitbucket. To test the webhook, push a harmless commit. Booster marks delivery
as verified when the signed push arrives. If the package has Push-to-Deploy
turned on, that push can also deploy it.

Booster acts only on push events. It ignores other signed Bitbucket events and
rejects any request without a valid signature.

## Workspaces, limits and errors

### Repositories are listed one workspace at a time

Bitbucket lists repositories by workspace, so each credential is saved with one.
If your repositories are in several workspaces, save a credential for each. A
Repository Access Token lists only its own repository, and a Project Access Token
only its project's repositories.

### What happens at a rate limit?

Bitbucket limits how many requests it accepts in an hour. When Booster reaches
the limit, it reports a rate limit instead of a permission problem. If
Bitbucket's `Retry-After` or `X-RateLimit-Reset` header says when to try again,
Booster passes that time on.

Requests without a token have a much lower limit, which every site on the same IP
address shares. If a public repository in your own workspace reaches it, save a
read-only token that covers that repository and select it for the package.
Atlassian publishes the current
[API request limits](https://support.atlassian.com/bitbucket-cloud/docs/api-request-limits/).

### What do the errors mean?

Booster turns Bitbucket's responses into the same error codes it uses for GitHub,
and doesn't repeat Bitbucket's own message text. These are the ones that most
often need action:

| Code | What it means | What to do |
| --- | --- | --- |
| `credential_rejected` | Bitbucket refused the token or, for an API token, the account email | Check the saved details. The token may be wrong, revoked or expired |
| `credential_expired` | Bitbucket says the token has expired | Create a new token and update the saved credential |
| `permission_denied` | The credential can't do this, or is saved for another workspace, project or repository | Check its permissions and saved details. For a private branch, use an Atlassian API token |
| `repository_not_found_or_no_access` | The repository doesn't exist, or the token can't see it | Check the address and the token's access |
| `plan_feature_unavailable` | The workspace's plan doesn't include Downloads | Upgrade the plan, or use **Branch** tracking |
| `rate_limited`, `rate_limited_secondary` | Too many requests | Wait, then try again |
| `repository_identity_changed` | A different repository now uses the same address | Confirm it's the one you expect before you reconnect the package |
