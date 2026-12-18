# Contributing

**Tell us what you need, and we'll take it from there.** We don't take pull requests from
outside the project, so GitHub won't let you open one.

That's no judgment on your work. I'm the only reviewer, and this code runs on other
people's websites, so I need to understand every line before I publish it. Large pull
requests are hard for one person to check properly. AI tools can help, but a pull request
can also hide instructions meant to mislead them. It's safer for me to build the change
myself, from your description.

[Open an issue](https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues/new/choose) instead:

- **For a bug,** give us steps we can follow, what you expected, and what
  happened instead.
- **For a feature,** treat it like a short spec: the problem and who has it, an
  example step by step, what should happen when it goes wrong, and how we'd know
  it works.
- **For a question,** [Support](https://github.com/RocketsAreNostalgic/.github/blob/main/SUPPORT.md) says what to include.
- **For a security problem,** don't put any details in an issue.
  [Tell us privately](SECURITY.md).

Issues are public. Leave out passwords, keys, customer data, and the names of
private sites and repositories.

If you've tried the change in your own fork, you're welcome to link to it. Depending on the
change, that can be a useful example. I won't merge it, so describe what it does in the
issue too. If an AI agent helped, say so, and check what it wrote.

I read every suggestion. Thank you for your interest, and for taking the time to help
make this project better. As a solo developer, I can't build every feature or promise a
timeline.

The [shared contributing page](https://github.com/RocketsAreNostalgic/.github/blob/main/CONTRIBUTING.md)
explains what happens next, and how we sometimes invite someone to work with us.

The rest of this page is for maintainers, their agents, and people we've invited.
Read the shared page first. This one adds what's particular to this project.

## Set up and check

Set up the project on your computer, then run its checks to make sure your change hasn't
broken anything.

You need PHP 8.3 or newer and Composer. Start with the checks that don't need
Booster:

```sh
composer install
composer check
```

On a Mac, install GNU `sed` first (`brew install gnu-sed`), and put it ahead of the built-in
one in your `PATH`. Some of the tests need it.

Then run the rest against a separate copy of Booster, at the exact release named in
`composer.json`. Don't use a copy you're working in, because this switches its
version and removes its development tools:

```sh
tag="$(composer config extra.ran-booster-core-certification.tag)"
git -C ../ran-booster fetch origin tag "$tag"
git -C ../ran-booster checkout --detach "$tag"
composer --working-dir=../ran-booster install --no-dev

unset RAN_BOOSTER_CORE_TEST_MODE
export RAN_BOOSTER_CORE_PATH="$PWD/../ran-booster"
export RAN_BOOSTER_CORE_VENDOR_AUTOLOAD="$RAN_BOOSTER_CORE_PATH/vendor/autoload.php"
composer check:host
```

That runs the tests and PHPStan (which checks PHP types), and repeats the first
checks. `RAN_BOOSTER_CORE_TEST_MODE` is for trying an unreleased Booster, so clear it
or you'll test against the wrong one.

`composer check:host` doesn't pass on a Mac yet. Run it on Linux, or leave it to CI.

Passing here doesn't prove the add-on works on a site. We test that separately with
the published Booster ZIP before each release. See [Releasing](RELEASE.md).

If you change what ships, build the release ZIP too. It's built from a commit, so commit
your change first:

```sh
composer build:release -- "$(git rev-parse HEAD)"
```

If you change the plugin's main file, the version, the required Booster version, or the
list of shipped files, update the matching test as well.

## Rules for changes

- **Use only Booster's public interfaces.** Don't copy its test files here or use its
  internal classes. They can change in any release.
- **Don't trust what comes back from Bitbucket.** Check its shape before using it.
  Another plugin can also replace a WordPress HTTP response with anything, so
  `tests/phpstan/wordpress-http.stub` tells PHPStan to expect that. When you update
  the WordPress stubs, compare that file with the new version.
- **New PHP files.** `composer check:coverage` fails if a file would be missed by the
  checks. Fix the settings rather than excluding the file.

These rules are the same in every RAN Booster package:

- **Names.** Use `snake_case` for our own methods, properties, parameters, and
  variables, including in tests. Keep the original spelling for names that belong to
  WordPress, PHP, or another package.
- **Exceptions.** When a check is wrong, make an exception for that one line, name the
  exact rule, and give a reason. Don't turn a rule off for a whole file.
- **Types.** PHPStan checks types at level 8. Don't add a baseline (a list of errors to
  ignore), and don't loosen a type or remove a safety check just to make it pass.
- **Secrets.** Never commit passwords, tokens, private site or repository names, logs,
  `vendor/`, or release ZIPs. Treat anything pushed to GitHub as public for good.

One difference here: seven command-line scripts and test files may turn off
the variable prefix rule for the whole file. `scripts/check-product-php-coverage.php`
lists them, and rejects any others.

## Commits and releases

Only the owner decides when something is merged. A passing check or a good review
isn't permission.

Use **Squash and merge** by default. Use a merge commit only when the separate
commits are worth keeping. Rebase merging is turned off.

The exception is a release pull request, the kind titled `chore(main): release …`.
Choose **Create a merge commit** for those, because that's the method we've qualified.
GitHub won't stop you choosing the other one.

Write the title as a [Conventional Commit](https://www.conventionalcommits.org/),
such as `fix(webhooks): accept an empty push`. When you squash, the title becomes the commit message, and
Release Please (our release tool) uses it to pick the next version and write the
release notes. If you keep the separate commits, each one needs a title like that.
