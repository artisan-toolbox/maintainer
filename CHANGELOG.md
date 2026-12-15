# Changelog

## [1.15.0] - 2026-12-15

### Fixes

- **Push work and release commits together and make releases resumable** (`1160687`)
  The Commit and release menu action and `commit --release` now keep the work commit local through version selection, release review, and the offer to run configured local checks. The work and release changes remain in separate commits, but a single branch push sends both. A missing `release.workflow` setting no longer blocks the combined action. When workflows are configured, they must pass on the exact release commit before its tag is pushed and the GitHub release is published. The new `release.workflow_timeout_seconds` setting defaults to 900 seconds and must be a positive integer, even when no workflows are configured. Standalone commits still offer an optional push and report push failures separately.

Every release, including one without required workflows, saves a local record of the prepared commit, version, repository, title, and notes before the branch push. After a branch-push, workflow-wait, tag-push, or publication failure, use `release:create --resume` or Versioning › GitHub releases to continue without creating another release commit. If preparation itself fails, rerun `release:create`. Successful publication clears the local record, runs the after-versioning callback, and offers deployment.

Branch and tag operations target explicit refs and verify that the configured origin has not changed. Branch pushes do not force updates or follow local tags. Required workflows need the origin fetch and push URLs to identify the same GitHub repository, though equivalent SSH and HTTPS URLs are accepted. Without workflow selectors, GitHub CLI resolves the release repository: if it differs from origin, the branch still goes to origin, while the tag and release go to the resolved repository. Custom integrations must update `GitCliReleaseRepository::push()` callers to pass the commit and branch explicitly and implement `repository()` and `pushTag()` on `GitHubReleasePublisher` implementations.

The first main menu is now usable while a new framed banner animates on supported interactive terminals. Later screens stay static, and narrow terminals or versions that do not fit use a one-line name and version. Scripts that match the old banner text may need updating. The development guide documents the new release sequence and recovery commands. Tests cover exact-SHA tagging and publication, retry behavior, origin verification, workflow timeout validation, npm lockfile version synchronization, and the timeout default in the distributed PHAR.

## [1.14.9] - Unreleased

### Features

- **Animate the interactive menu header.** You can use the menu while the colorful Maintainer monogram turns inside a frame that aligns with the menu. The header stays static on later menu screens. Narrow terminals show the name and version on one line.

### Fixes

- **Push the branch once for Commit and release.** Maintainer keeps the work commit local while it prepares the release and offers the configured local checks. It then pushes both commits together. Configured GitHub Actions workflows must pass on the release commit before Maintainer pushes the tag.
- **Resume any prepared release.** Maintainer saves the commit, version, repository, title, and notes before pushing the branch. If a branch push, workflow wait, tag push, or publication fails, resume with `release:create --resume`, including when CI is optional. Maintainer 1.14.7 and 1.14.8 work-commit records can still resume without a separate push of the work commit.
- **Configure the GitHub Actions wait.** Set `release.workflow_timeout_seconds` to a positive integer. The default is 900 seconds for the full set of required workflows. Timeout feedback lists pending workflows and links to matching runs.
- **Keep the npm lockfile version in sync.** When you accept package version synchronization, Maintainer also updates the tracked root `package-lock.json` version and its root package entry when present. It keeps resolved dependency versions.
- **Refresh bundled dependencies.** Update Laravel AI to 0.11.3, Guzzle to 7.18.0, CommonMark to 2.10.12, Carbon to 3.15.2, and affected Symfony HTTP packages.

## [1.14.8] - 2026-12-03

### Fixes

- **Require CI for Commit and release and recover missing workflow runs** (`49edf91`)
  Both `commit --release` and **Commit and release** in the interactive quality workflow now require `release.workflow`. If no required workflow is configured, Maintainer keeps the work commit local and stops before preparing a release.

  If the filtered GitHub Actions listing is empty and the workflow ID is known, Maintainer checks the 20 most recent runs for that workflow. The most recent `push` run for the exact commit and branch must pass before the release can proceed.

## [1.14.7] - 2026-12-02

### Fixes

- **Require work-commit CI before preparing a release** (`40b5dea`)
  When `release.workflow` is configured, `commit --release` and the interactive **Commit and release** action save a pending release, push the work commit to `origin/<major>.x`, and wait for the required GitHub Actions workflows on that exact commit before prompting for a version. The prepared release commit must then pass its own workflow checks before Maintainer tags or publishes it. If the first wait fails, the work commit is preserved without a version bump, tag, or GitHub release. Release preparation also stops if HEAD, the branch, or the working tree's clean state changes during that wait. Without configured workflows, the combined action still invokes `release:create` directly.

If either wait fails, resume from **Versioning › GitHub releases** or run `php vendor/bin/maintainer release:create --resume` at the saved commit. Resuming from a work commit requires interactive version selection and review; resuming publication from a prepared release commit does not. The maintainer development skill documents both CI stages and how to resume.

## [1.14.6] - 2026-12-01

### Features

- **Offer to release after an interactive commit** (`db23787`)
  The interactive `commit` command and Versioning › New Git commit now ask, before file selection, whether to Commit (the default) or Commit and release. Commit-only still offers to push. A release starts only after the commit succeeds and propagates its exit code if it fails. Use `--release` or `--no-release` to skip the prompt; existing interactive scripts can pass `--no-release` to preserve commit-only behavior. The quality workflow offers the same choice after checks pass. Failed checks force commit-only mode, and declining follow-up checks after `quality:fix` still allows a commit without offering a release. Release creation refreshes configuration before reading `release.workflow`, so workflows enabled after local checks are picked up. The documentation clarifies that configured GitHub Actions workflows must pass on the prepared release commit before its tag is published. Tests verify that a CI failure preserves the prepared commit and that `release:create --resume` publishes that same commit once the required workflows pass.

- **Import an existing Deployer SSH key when publishing secrets** (`4aa2d7e`)
  When publishing Laravel application secrets with `config:publish`, users can generate a Deployer SSH key with an editable `deployer@{username}` comment or import a valid, passphrase-free OpenSSH Ed25519 private key from a file. The selected private key is encrypted and stored in `ssh_key`. Direct callers must update calls to `ConfigurationFilePublisher::publish()` and `MaintainerSecretsTemplate::contents()` to pass private key material. CLI tests also verify that `ssh:public` labels the derived public key with `# Maintainer deployer key`, while `ssh:public --raw` prints only the key.

### Fixes

- **Avoid false positives in PHAR private-key scans** (`09a3f92`)
  Update PHAR credential checks so the OpenSSH format marker in `Ed25519KeyImporter.php` is not mistaken for private key material. Regression tests verify that the scan still detects actual private keys, including PEM with CRLF line endings, escaped newlines, and encrypted PEM. Credential and template-formatting tests now share a helper that reads `MAINTAINER_TEST_PHAR` and defaults to `builds/maintainer`. No production code changes are required.

## [1.14.5] - 2026-12-01

### Features

- **Generate AI release changelogs in resumable batches** (`c64b02d`)
  The `release:create` command now preserves the full commit inventory and generates changelog entries in batches of at most eight commits, with separate 6,000-byte limits for the batch inventory and shared diff summary. It emits one entry per commit in Git order, ignores unknown hashes, keeps the first valid entry for each hash, and uses the commit subject when the AI omits an entry. Transient failures are retried once; persistent timeouts or confirmed provider input or output limits cause multi-commit batches to split. The changelog agent supports optional batch progress reporting, and GitHub release highlights use the validated changelog. Diff analysis and changelog generation use the provider’s cheapest text model when no model is configured for `release_changelog_update`.

A repository-local checkpoint under Git’s `maintainer-release-ai` path lets reruns reuse validated diff summaries, changelog batches, and release notes when the provider, model, and prompt match. A resumed split batch skips the original failed batch and any completed sub-batches. The command clears the checkpoint after saving a prepared release or publishing directly.

Diff chunking now packs adjacent parts with the same optional classification within the character limit and no longer applies a default 16-chunk cap; callers can still set `maxChunks`. Version recommendations use each chunk’s classification to choose between stable version options and patch-only recommendations, and the prompt lists every changed file. Consumers of `ReleaseDiffContext` must now pass a `groups` array and read `paths` as a list of file paths per chunk rather than a single nullable path.

Tests cover UTF-8 prompt sizing, complete commit coverage and ordering, duplicate and numeric-only hashes, commit-subject fallbacks, retry and split behavior, checkpoint resumption, and default packing and explicit chunk caps.

## [1.14.4] - 2026-11-20

### Fixes

- **Make the release executable report the selected version** (`e027d09`)
  The release hook now builds the PHAR with `app:build --build-version=<next> --no-interaction` before versioning, so `maintainer --version` reports the same version as the released package without prompting during the build. The application now reads its version from `Maintainer::VERSION`; overriding the `git.version` container binding no longer changes `app.version`.

CI now runs Pest and checks the same distributed PHAR on PHP 8.5 and 8.6 on Ubuntu and Windows. The composite action updates its PHP setup pin to support stable PHP 8.6 without changing its PHP version or extension inputs. Regression tests verify the executable’s exact version output from a temporary project, the pre-versioning build arguments and execution context, and unconditional test execution across all four CI combinations.

`composer test` now runs Pest through Maintainer’s strict, non-interactive quality check instead of passing parallel flags directly. Pest still defaults to four workers when parallel execution is enabled, but parallel execution is now off by default on Windows and remains on elsewhere. Windows users who want the previous behavior can set `MAINTAINER_PEST_PARALLEL` explicitly. The Boost development guide now identifies the released versions that support strict checks, configurable Pest workers, multiple required release workflows, tracked `package.json` version placement, the configurable OpenAI text model default, macOS language fallback, and GitHub.com CI helpers. It also recommends pinning the published CI workflow or action to a full release commit SHA and verifying that PHP 8.6 jobs install the intended stable version.

## [1.14.3] - 2026-11-20

### Features

- **Refresh the interactive menu banner and SVG branding** (`6ae120c`)
  Replace the ASCII menu banner with a five-line Unicode MAINTAINER wordmark that displays the CLI version at the end of the middle line. The menu renders the banner as a Laravel Prompts note, using the terminal width minus one column and leaving the breadcrumb unchanged. If the middle line does not fit, the banner falls back to `MAINTAINER  v<version>` on one line. Decorated output adds Symfony Console colors and a bold version; undecorated output contains no ANSI escapes. Refresh the standalone SVG icon and both light and dark wordmarks with clipped-corner badges, slanted lettering, and warm gradients, while preserving their existing viewBoxes and accessible titles. The changelog documents the new layout and branding, and unit tests cover version placement, exact-width rendering, the one-column-short fallback, and color that leaves the banner text unchanged. Existing no-argument calls to `MaintainerBanner::render()` remain valid, but consumers that match the old ASCII text or version placement must update their expectations.

## [1.14.2] - 2026-11-20

### Fixes

- **Move the GitHub Actions CI setup action to the repository root** (`f32dc04`)
  Moved `.github/actions/setup-ci/action.yml` to the repository root so GitHub’s source archive includes `action.yml`. The action and its inputs are unchanged. This is a breaking path change for custom jobs: replace `artisan-toolbox/maintainer/.github/actions/setup-ci@<commit-sha>` with `artisan-toolbox/maintainer@<commit-sha>` after checkout, and pin it to a full commit SHA that contains the root `action.yml`. Quality-only jobs can keep using `.github/workflows/ci.yml`, which now calls the root action from its own revision. The repository’s test workflow also uses the root action without changing its PHP version or extensions. Updated the migration guidance and actionlint suppression, and added tests that verify the root action is composite and that the reusable workflow’s `quality` job calls it exactly once with only declared inputs.

## [1.14.1] - 2026-11-20

### Features

- **Add reusable GitHub Actions helpers for Maintainer CI** (`4965ed6`)
  Adds a reusable workflow that installs dependencies and runs `quality:check --no-interaction --strict`, with an option to run only one configured tool. The workflow defaults to Ubuntu 24.04, PHP 8.5, a 25-minute timeout, and `vendor/bin/maintainer`, and uses read-only repository permissions without persisting checkout credentials. Projects that need to keep existing job names, matrices, services, or custom steps can use the new `setup-ci` composite action after checkout instead. The action defaults to PHP 8.5 and Composer v2 and supports configurable PHP settings, Composer install or update modes, optional manifest validation, and optional Node.js setup with `npm ci`. Composer and npm scripts can be disabled. Composer download caching is on by default and keyed to the active manifest and lockfile; disable it for private dependencies. npm caching is opt-in and intended only for public dependencies. The test workflow now uses the composite action and adds a manually triggered job that exercises the reusable workflow with Pint. A workflow-specific actionlint exception suppresses the outdated missing-ref warning for GitHub’s workflow-relative action syntax. The adoption guide explains how to pin either helper to a full commit SHA, verify that the installed CLI supports the check flags, and confirm that restoring a cache does not skip dependency installation.

### Fixes

- **Use the preferred macOS language for AI release feedback** (`46b1042`)
  When the terminal provides no usable locale, including `C.UTF-8`, Maintainer now uses the first preferred macOS language for AI release recommendation explanations. An explicit feedback locale still takes precedence, followed by a valid terminal locale. The macOS lookup has a one-second timeout and preserves the existing fallbacks if the preference cannot be read or is invalid. Locale normalization now preserves script subtags, for example converting `zh-Hant-TW` to `zh_Hant_TW`. The development configuration exposes optional environment-backed model overrides for commit messages, release type suggestions, release notes, and changelog updates without changing provider settings. It also exposes separate feedback and project locale settings, so generated project text continues to use the project locale, which defaults to English. Tests pin the existing cases to Linux and cover macOS preference detection, normalization, precedence, and fallback.

## [Unreleased]

- Keep the complete commit inventory for the release changelog and process it in bounded AI batches. Retry transient failures and split batches after repeated timeouts or provider size limits. Rerun `release:create` to reuse completed content requests with matching inputs.
- Group small files in release diff fragments and analyze eligible files beyond the previous 16-fragment limit. Generate GitHub release highlights from a compact excerpt of the validated changelog.
- Build the release executable with the selected version so the CLI reports the same version as its package.
- Identify the published CI action, strict quality checks, parallel Pest settings, and release options in the Boost usage skill.
- Run the Maintainer test suite and check the same distributed PHAR on PHP 8.5 and 8.6 across Ubuntu and Windows.

### Features

- Offer **Commit and release** when starting an interactive commit directly or from **Versioning › New Git commit**. **Commit** is the default. Use `commit --release` or `commit --no-release` to choose the action at invocation.
- Generate or import a Deployer identity when publishing Laravel application secrets. Import an OpenSSH Ed25519 private key without a passphrase from a local file. Generation prefills the editable comment with `deployer@{username}`.
- Print `# Maintainer deployer key` on the line above the public key in `ssh:public`. Copy both lines to `authorized_keys`, or use `ssh:public --raw` to print only the public key line.
- Refresh the interactive menu with a color wordmark and the CLI version alongside it. The header fits narrow terminals with a single-line layout. Update the standalone SVG icon and both wordmarks to match.
- Move the CI setup action to the repository root so GitHub's source archive includes it. Replace `artisan-toolbox/maintainer/.github/actions/setup-ci` with `artisan-toolbox/maintainer` and pin the call to a full commit SHA containing the root `action.yml`. The action keeps its existing inputs. The reusable CI workflow also uses the root action at the workflow's revision.

### Fixes

- With `release.workflow` configured, **Commit and release** pushes the work commit and waits for its GitHub Actions checks before preparing the next version. The required workflows must also pass on the prepared release commit before Maintainer creates the tag. If either wait fails, resume from **Versioning › GitHub releases** or run `release:create --resume` on the saved commit.
- Accept SSH key format markers in source code during PHAR validation and continue to flag private key material. Set `MAINTAINER_TEST_PHAR` to inspect a separately built candidate with both the archive and executable tests.
- Reload the release configuration when starting the release workflow, including after an interactive quality check and work commit. Require the configured GitHub Actions workflows to pass on the prepared release commit before publishing its tag.
- Use the first preferred macOS language for AI release recommendation explanations when the terminal does not supply a language, including when it reports `C.UTF-8`. An explicit feedback locale takes precedence. Generated project text uses its own locale setting.

## [1.14.0] - 2026-11-20

### Features

- **Show progress for each AI release-analysis fragment** (`e0f4be3`)
  The release command now reports progress one fragment at a time during AI diff summarization and version analysis, making it easier to see what is happening while a large diff is being reviewed. Both release agents register a progress callback through AI middleware. Code that constructs `ReleaseDiffSummaryAgent` directly must now pass a `Closure`; callers of `ReleaseVersionAgent` must also supply the progress callback.

- **Gate releases on GitHub Actions and structure AI-generated output** (`3b0fcaa`)
  Configure `release.workflow` to require one or more GitHub Actions workflows to pass on the exact commit being published. The setting defaults to `null`, so existing projects do not need to opt in. While waiting, the release command shows each workflow's status, elapsed time, retry attempt, run link, and active jobs. `release:create --resume` verifies that the prepared release still matches HEAD, the branch, version, repository, and resolved workflow set, and refreshes saved workflow details when needed. For eligible `package.json` files, `maintainer.syncVersion: true` enables automatic version syncing; otherwise syncing remains opt-in. Syncing updates an existing top-level `version` in place or inserts it first if missing.

AI commit messages, release notes, and version recommendations now use strict structured output. Direct consumers must migrate from plain-text commit messages to typed fields for the subject, breaking change, individual changes, and trailers; from a Markdown release-notes `body` to localized sections they render themselves; and from `release_increment` and `justification` to `recommended_version`, localized reasons for every offered version, and `public_change_evidence`. The version agent now takes the eligible versions, labeled options, and locale. Release analysis defaults to patch when there are no reviewable changes or analysis fails, calls for minor when the diff demonstrates a backward-compatible public capability or deprecation, and warns when a demonstrated breaking change requires a new major version or when the diff was truncated. Minor and required-major recommendations must cite a verbatim implementation line. Commit generation retains the 72-character subject limit, accepts trailers only when supplied as complete lines in user context, and still requires explicit evidence before claiming tests passed. AI commit-message generation uses shared console progress reporting.

`quality:check --strict` fails when no tools are selected or when a selected tool cannot run, without changing the default warn-and-skip behavior or the `--tool` filter. `quality.pest.processes` can set a fixed Pest worker count. Interactive quality workflows that ran at least one tool can offer to commit; they offer to release only if the quality check passed or no check was offered. Declining an offered check still permits a commit without a release, while a failed check stops the workflow before the commit prompt. `commit --release` skips the push prompt after a successful commit, starts `release:create`, and returns its exit code. Plain `commit` retains its optional push prompt. Quality workflow subclasses must replace any `offersCommit()` override: that hook was removed, and `requiresAllSelectedTools()` controls strict execution, not commit prompting.

CI now uses the source CLI's strict checks for Pint and PHPStan on Linux and Pest on Linux and Windows. It runs on branch pushes, pull requests, and manual dispatches rather than tag pushes, and cancels superseded or duplicate runs. It pins runner versions and action revisions, stops persisting checkout credentials, expands the PHP 8.5 extensions, sends `E_ALL` errors to stderr, validates Composer metadata, and caches Composer downloads by operating system, PHP version, and lockfile. The Windows smoke test uses the 1.5.2 and 1.6.0 PHARs from pinned commits and runs only after a Pest failure or after Pest passes in a manual run, unless canceled.

Maintainer documentation adds a required checklist for AI model and prompt reviews. It covers checking the models actually used by each request, validating Responses API structured output without breaking other-provider overrides, testing version recommendations against repository fixtures, keeping local feedback and project locales independent, and reporting whether validation used fixtures or a live provider. Git no longer ignores `config/dev_maintainer.php` through the project rule, but both that file and `.ai` are excluded from `git archive` exports. The development secrets file remains ignored.

## [1.13.0] - 2026-11-19

### Features

- **Gate release publishing on GitHub workflow and add resume support** (`31b42d8`)
  Adds GitHub Actions workflow gating for release publishing and introduces resumability for prepared releases.

Key changes:
- Adds a new CLI option: `release:create {--resume : Retry publication for the prepared release commit}` to retry/pick up publication after an interrupted prepared release.
- Introduces configuration-driven workflow support via a new `release.workflow` config value. It must be a nonempty workflow name/filename or `null` (default). This config is published as `release.workflow` in published configuration; consumers may now see/expect this key.
- When `release.workflow` is set:
  - The release process records a “PreparedRelease” (including repository, workflow, branch `{$major}.x`, commit, version data, title, and notes) into a `PreparedReleaseStore`.
  - Rollback/disarming is coordinated so that once the prepared commit/tag workflow succeeds, the process disarms rollback.
  - The command waits for a specific push workflow run to reach success via a new `GitHubReleaseGate::waitForSuccess(...)` implementation.
  - Publishing the GitHub release occurs only after the workflow passes, ensuring release artifacts reflect the validated push/workflow.
- Resumption logic: if `--resume` is provided (or a prepared release record exists at HEAD), the command validates that the prepared release matches the current config before continuing.

User impact & migration:
- Release creation/publishing behavior changes when `release.workflow` is configured: release publishing is no longer immediate and will now block until the configured GitHub Actions workflow succeeds.
- Users can recover interrupted releases using `--resume`.
- Any integrators relying on the previous interface/behavior should ensure they can accommodate the added workflow gating and the new configuration key (`release.workflow`).

- **Update README release and Packagist badges** (`9e65003`)
  Updates README documentation badges related to releases.

Changes:
- Replaces the generic GitHub “latest release” badge with a fixed version badge for v1.12.0.
- Adds a Packagist badge.
- Removes the README note that the Maintainer is “currently in beta” (which may change how users interpret readiness/expectations).
- Removes the standalone Packagist link from the Resources list; Packagist is now represented only by the badge.

Compatibility & impact:
- No code/API behavior changes are implied—this is documentation/badging only.

## [1.12.0] - 2026-11-18

### Features

- **Add maintainer development skill documentation** (`8bd1e4c`)
  Introduces new documentation for using the Maintainer CLI as a “project workflow skill” in existing Composer projects. The added file `resources/boost/skills/maintainer-development/SKILL.md` explains installation as a development dependency, key CLI commands (`list`, `config:publish`, `quality:check`), targeting quality tools (e.g., `--tool=pest`), and notes on how Maintainer contracts (such as `Versionable`) should be integrated (e.g., when considered for production dependencies). This is documentation-only and has no runtime/API or behavioral changes, but it improves discoverability and adoption of the Maintainer workflow via the Boost/skill catalog.

- **Add case-insensitive task search to deploy:run selector** (`843c08a`)
  Enhances the `deploy:run` interactive task selector to support case-insensitive searching by task name/description using the search prompt mechanism. When the `{task?}` argument is omitted, the command switches from a non-search `select` prompt to a `search` prompt backed by `SearchPrompt`, with a UI that includes a search placeholder (e.g., “Search tasks by name or description”), scroll limited to up to 10 results, and arrow-key guidance. Results are filtered using a case-insensitive substring match against the task label (name/description). If the search yields no matches and `SearchPrompt::shouldFallback()` indicates fallback behavior, the command throws a `RuntimeException` instructing the user to broaden the search or leave the task argument empty, preventing accidental execution of unintended tasks. Public command signature/arguments remain unchanged; this is a UX and selection-filter behavior change with a new failure mode when no results are found under fallback conditions.

### Tests

- **Cover deploy:run task search prompts across platforms** (`9eb334f`)
  Expands automated coverage for the interactive `deploy:run` task selector to validate search behavior across prompt modes and platforms. Tests are updated to run with both “native prompts” and “fallback prompts” (with native prompts disabled on Windows), ensuring consistent behavior for matching, identity handling, and large-catalog scenarios. The change focuses on verifying the prompt interaction contract using search-based assertions rather than choice-only assertions, preventing regressions where platform-specific prompt rendering or fallback behavior could otherwise break task discovery or selection.

## [Unreleased]

- Run the Linux formatting and PHPStan checks and the cross-platform Pest suite through Composer scripts. Run the historical Windows PHAR checks on demand or after a Pest failure.
- Allow projects to require a GitHub Actions push workflow before publishing a release. Publish the exact checked commit and resume an interrupted release with `release:create --resume`.
- Offer to resume a prepared release from the Versioning menu.
- Include `release.workflow` in published configuration with a `null` default.
- Show GitHub Actions status, elapsed time, and workflow links while waiting to publish a release.
- Accept one or more required GitHub Actions workflows in `release.workflow`. Every workflow must pass on the exact release commit before publication.
- Add `quality:check --strict` to fail when a selected check cannot run or the selection is empty.
- Run the Maintainer repository's Pint, PHPStan, and Pest checks through the source CLI in GitHub Actions. Run the test workflow on branch pushes, pull requests, and manual runs.
- Support a fixed number of parallel Pest workers through `quality.pest.processes`.
- Add a missing top-level `version` as the first property of `package.json` when syncing a release version. Update an existing property in place.
- Allow automatic release version sync with `maintainer.syncVersion` in `package.json`. The confirmation points to the setting and release guide.
- Offer Commit and Commit and release after successful interactive quality checks. Default to Commit and use the regular release workflow after creating a commit when the release option is selected.
- Offer to deploy the published tag after an interactive release when the project has a local Deployer recipe.
- Explain the suggested version and the other available versions. Treat routine repository maintenance as patch-level work when the diff shows no public change.
- Configure each AI task's model and set separate languages for local feedback and project artifacts. OpenAI defaults to GPT‑6.2 Sol.
- Show the resolved provider and model for each AI request in the commit and release workflows.
- Show the current fragment, total, and number left during AI release recommendations and diff summaries. Interactive terminals animate the current request.
- Compose Conventional Commit messages and GitHub release notes from structured AI output.

- Ship the Maintainer CLI and project workflow skill for discovery by Laravel Boost in consuming Laravel applications.

### Features

- Search the interactive `deploy:run` task selector by name or description without matching letter case. Display up to ten tasks at once, with automatic height adjustment for smaller terminals.

### Testing

- Exercise task search through Laravel's fallback on every platform and through native prompts on macOS and Linux. Keep Windows CI coverage for matching, task identity, unmatched queries, and large catalogs without invoking the unsupported native renderer.

## [1.11.0] - 2026-11-06

### Features

- **Add deploy:run task selector with unlock retry support** (`5a3241c`)
  Introduces deployment functionality by adding a `deploy:run` task selector and unlock retry behavior. In practice (per the provided fragments), this includes a new `deploy:run` CLI command that discovers available Deployer tasks and allows selection in interactive mode (or requires a task in non-interactive mode), then executes the selected task with proper argument construction. It also adds/uses logic to rerun deployment after a successful interactive unlock when confirmed by the user. User impact: users gain a new command for choosing and running Deployer tasks via the Maintainer/Laravel Zero interface, and can streamline the unlock→retry flow on interactive sessions. Compatibility/migration: this is an additive feature; existing `deploy` behavior should remain, but unlock behavior can now optionally re-run deployment in interactive mode after confirmation. Consumers should update usage docs/scripts to leverage the new `deploy:run` command if desired.

### Fixes

- **Preserve Windows interactive stdin using native IO** (`de0b7c7`)
  Fixes Windows interactive Deployer stdin handling by preserving interactive stdin using native IO rather than relying on Symfony Process behavior that can poll or mishandle input on Windows. This matters because interactive deployments/tests can otherwise block, fail to read input, or deadlock when stdin is not handled correctly. User impact is primarily for Windows users running interactive deployer flows (including Deployer task execution and fixture-driven tests). Compatibility: no public API changes are indicated, but runtime behavior on Windows for interactive stdin is corrected. No migration steps are expected for consumers.

- **Inherit interactive Deployer input directly on Windows** (`7856a3f`)
  Fixes interactive Deployer behavior on Windows by inheriting interactive Deployer input directly when running interactive operations. This prevents output/test blocking and interactive deadlocks caused by stdin not being correctly forwarded to the Deployer subprocess. User impact: Windows interactive deployments and any interactive Deployer-related commands/tests should behave reliably. Compatibility: no public API changes indicated; this is a runtime behavior correction for Windows interactive mode.

### Documentation

- **Standardize README badges with release-linked values** (`17779fc`)
  Updates documentation branding by standardizing README badges and keeping release-linked values consistent (e.g., version/status badges). User impact is limited to documentation/UX; no runtime behavior changes are implied. Compatibility: none; this affects how information is displayed on GitHub.

### Code Style

- **Merge 1.x branch into 1.x** (`1d28e0e`)
  Merges the remote-tracking branch 'origin/1.x' into the 1.x line. This is an integration-only change; it does not introduce a specific functional feature by itself but brings in whatever commits were included from the merged branch. User impact depends entirely on the merged content; no explicit API changes are described in the provided fragments for this merge commit.

- **Merge pull request for Windows deployer stdin fix** (`d3e00e0`)
  Merges PR #1 from artisan-toolbox/codex/windows-deployer-stdin into the 1.x branch. This is an integration commit for the Windows deployer stdin fix and related changes described in other fragments. User impact comes from the included functional fix; the merge itself is not a behavior change beyond incorporating the PR content.

- **Format Node collision fixture using configured Rector rules** (`cbdab42`)
  Formats the Node collision fixture according to the configured Rector formatting rules. This is a non-functional change intended to keep fixtures consistent with project code style/autoformatting conventions. User impact is none; it may reduce noisy diffs and improve maintainability.

### Tests

- **Derive PM2 numeric collisions from executing Node process** (`4a28351`)
  Adjusts tests to derive PM2 numeric collision behavior from the executing Node process, improving determinism and alignment with how PM2/Node are actually used. This matters for reliability: collision-related tests can be flaky if they rely on assumptions that differ between environments. User impact is indirect—test stability improves, reducing false failures and making CI more trustworthy.

- **Preserve Windows fixture arguments and verify rebuilt CLI** (`3cf3a84`)
  Updates Windows fixture/test coverage to preserve Windows fixture arguments and ensure the rebuilt CLI is verified correctly. This matters because Windows paths/arguments frequently differ from non-Windows behavior, and rebuild/CLI regeneration can break argument handling. User impact is indirect via more accurate regression coverage, improving confidence for Windows users.

- **Reproduce Windows Deployer stdin failures with live test events** (`0f7eab3`)
  Adds/adjusts tests to reproduce Windows Deployer stdin failures using live test events. This increases regression confidence by ensuring the previously problematic behavior is exercised in a realistic way. User impact is indirect: more reliable detection of stdin-handling issues and reduced chance of untested regressions in Windows interactive flows.

- **Run Deployer tests in parallel with isolated subprocess environment** (`3c2636c`)
  Updates the test execution approach to run Deployer tests in parallel while isolating subprocess environments, mitigating cross-test interference and race conditions. This matters because parallel test execution can introduce flakiness when subprocesses share state (e.g., environment variables, temp dirs, ports, or fixture files). User impact is indirect: improved CI throughput and reliability, though it may expose latent ordering/race issues.

## [Unreleased]

### Tests

- Preserve literal PM2 namespaces in Git Bash fixtures, derive numeric-path collisions from the actual Node working directory, and isolate the Git push race wrapper from executable caches.

- Check the actual standard-input mode on Windows and cover held-open input, delayed interactive input, and bounded output-cleanup handshakes.
- Limit CI test execution to 15 minutes per platform and each job to 25 minutes.

- Isolate the APT frontend environment in Deployer test subprocesses so inherited runner settings do not affect reboot assertions.
- Group Deployer integration tests by behavior and run the CI suite with four Pest workers, preserving the complete recipe and subprocess coverage.

### Added

- Add a pending-push workflow that lists local branches and their outgoing commits before an explicitly confirmed push to origin.
- Add `deploy:run` to select or directly execute declared Deployer tasks with Maintainer's temporary SSH identity.
- Offer to run deployment again after a successful interactive unlock, preserving the selected hosts and deployment options.
- Add opt-in APT update, upgrade, and server reboot tasks to the shared Deployer recipe.

### Fixed

- Inherit interactive Deployer input directly on Windows to avoid blocking process output and parallel test workers while standard input remains open.

- Restore the original standard input blocking mode after interactive Deployer subprocesses, including failures and output exceptions, so surrounding console runners can continue reading input.
- Isolate PM2 ecosystem replacement by application namespace and persist successful process changes before proceeding.
- Keep other named PM2 namespaces intact and make cleanup of legacy processes in the default namespace configurable.
- Update Symfony Filesystem, HttpFoundation, HttpKernel, and YAML to 8.1.11 to address seven dependency security advisories.

### Documentation

- Update documentation links and managed README badges to `https://atb.dev.br`, and use `contact@atb.dev.br` for public package contact metadata.

- Standardize README badges for release status, compatibility, CI, and documentation.

## [1.10.0] - 2026-11-04

### Features

- **Support multiple centered README description paragraphs** (`5df28c8`)
  Updated the README head rendering to support multiple centered description paragraphs instead of a single description string. The change documents the new capability via the “Added” section and implements it by introducing a multi-line description API on the README head model and teaching the README head writer how to render each paragraph as its own centered `<p>` block. Functionally, inline Markdown is converted per line (escaping HTML while allowing safe link handling), whitespace is normalized, and only the first paragraph retains `id="maintainer-description"` while subsequent paragraphs are rendered without that ID. This matters for users who want richer, paragraph-based centered descriptions in generated README output. Compatibility impact: assumes/introduces a `descriptionLines()` accessor and changes behavior from the previous single-`description` handling; callers relying on the old `withDescription(?string)` semantics or expecting a single description string (rather than paragraph joining with `"\n\n"`) will need to update to the new multi-line model (including using string arrays or `appendDescriptionLine()`). The writer update also removes the previous single-description HTML escaping path in favor of per-line inline Markdown conversion, which may affect exact output formatting compared to earlier versions.

## [1.9.0] - 2026-11-04

### Features

- **Manage README head via versioned release markers** (`f4cce85`)
  Introduces a new mechanism for managing the README “head” section using versioned release markers (e.g., MAINTAINER:README_HEAD start/end region markers). Functionally, this shifts README header updates from older badge/link-only approaches to a structured, delimited region that can be reliably replaced during release creation and refreshed via a dedicated flow. User impact is primarily documentation/branding: the README header becomes consistently generated and can include an optional logo, title/description, and a set of badges associated with release/version state. Compatibility/migration: any prior implementation that depended on the old managed badge/header structure should migrate to the new README head management approach, since the header content is now controlled by the marker-delimited region rather than older placeholder anchors/markers.

### Fixes

- **Remove duplicate Packagist badge from maintainer header** (`bdf4c33`)
  Removes a duplicated Packagist badge from the maintainer header portion of the project’s README. This aligns the maintainer/managed README header with the intended single-badge output, improving readability and preventing inconsistent badge duplication between header sections.

### Documentation

- **Remove duplicate Packagist badge from README** (`fea1313`)
  Eliminates a duplicated Packagist badge in the repository README. This cleans up the README presentation so only one Packagist badge is shown, avoiding confusion and visual clutter for users viewing the project documentation on GitHub.

## Unreleased

### Added

- Support multiple centered README description paragraphs with inline Markdown and `Head::appendDescriptionLine()`.
- Add the Maintainer logo and show its icon in the repository README.
- Add `Head::withLogo()` to render an optional logo above the README title with a configurable display width.
- Add the `WithReadmeHead` contract and Composer-autoloadable `Head` and `Badge` types for managing a marked README header during release creation.
- Add `Badge::releaseVersion()` for badges that display the selected release version. Maintainer uses the new header contract for its own README.
- Add `readme:update` to the Versioning menu to refresh the managed README header outside a release.

### Breaking changes

- Remove `WithReadmeBadgeVersion` and its standalone badge updater. Migrate existing implementations to `WithReadmeHead` and place the new header markers around the content Maintainer should replace.

## [1.8.0] - 2026-11-04

### Features

- **Optionally sync package.json version during release creation** (`744cd94`)
  When running the frontend release creation command, the release workflow can now optionally update the root `package.json` `version` to match the selected release version.

Implementation changes:
- Introduced `App\Support\Release\PackageJsonVersionWriter` to safely update `package.json`.
- Added `GitWorkingTree::isTracked()` to verify `package.json` is tracked by git before attempting an update.
- Updated `app/Commands/Versioning/CreateReleaseCommand.php` to prompt the user: “Update package.json to {$selectedVersion}?”. The prompt defaults to `false` and the update only proceeds when `canUpdate($projectRoot)` allows it.
- Enhanced release-side README version badge handling to better deal with multiple existing managed badges (replace the last match and remove duplicates).
- Updated maintainer version constant to `1.8.0`.

Why it matters / user impact:
- Keeps the frontend `package.json` version aligned with the selected release version, but does so interactively to prevent unintended version changes.
- Prevents updates in situations where the repo layout is unsuitable (missing, symlinked, or untracked `package.json`).
- Improves README version badge correctness by avoiding duplicate version badges and supporting mixed badge formats.

Compatibility and migration:
- Behavior change: `release:create` may modify `package.json` version when the user confirms and the update writer determines it is safe; otherwise no change occurs.
- If a README contains multiple managed version badges, only the last matching one is updated and earlier duplicates are removed. No user action is required beyond reviewing README changes if duplicates existed.

Testing coverage:
- Extended feature tests to validate the new confirmation prompt, `package.json` and `src/ProjectVersion.php` updates on confirmation, and improved failure messaging/rollback behavior (including ensuring the repository remains clean and `package.json` is unchanged when preparation fails).

## Unreleased

### Added

- Offer to sync the root `package.json` version with the selected release version before running the before-versioning callback.

### Fixed

- Update README version badges with single-quoted titles in place and remove duplicate badges that previous releases inserted above them.

## [1.7.0] - 2026-11-03

### Fixes

- **Register bundled commands on Windows** (`8226bc2`)
  Ensures bundled PHAR command discovery/registration works correctly on Windows by explicitly registering the packaged console commands so command-name resolution behaves consistently. This matters because Windows-specific path/module resolution differences can prevent auto-discovered commands from being available, breaking expected CLI behavior. User impact: Windows users running the bundled PHAR will see the expected command set instead of missing commands. Compatibility/migration: no public API changes; this is a behavior correction inside the bundled/packaged command registration logic.

- **Normalize PHAR archive paths and add distributed PHAR tests** (`d638735`)
  Normalizes PHAR archive paths (notably addressing Windows path separator differences such as backslashes) to ensure PHAR-internal path references resolve reliably. In the same change, adds tests validating distributed PHAR packaging/startup behavior, including a smoke path that checks the bundled defaults load as expected. This matters because incorrect archive path formatting can cause configuration templates or bundled defaults to fail to load, leading to runtime failures on Windows. User impact: improved reliability of PHAR execution—especially for distributed PHAR scenarios—across platforms. Compatibility/migration: aside from improved path robustness, this aligns runtime behavior with intended PHAR layout; consumers relying on non-normalized Windows separators inside phar:// paths should not exist, but if they do, they may now observe normalized path formatting consistent with PHAR requirements.

- **Resolve bundled config paths in maintainer PHAR on Windows** (`7d324d0`)
  Fixes Windows-specific handling of bundled configuration file paths inside the Maintainer PHAR so that the correct bundled config assets (e.g., configuration and publishing-related templates) are located and used when the PHAR runs. This matters because Windows path resolution differences can cause bundled config lookups to fail, preventing configuration publishing and other maintenance tasks from working. User impact: Windows users will be able to resolve and use the bundled configuration assets inside the Maintainer PHAR, restoring expected CLI functionality. Compatibility/migration: no public API changes; this corrects internal asset path resolution for Windows.

## Unreleased

### Fixed

- Resolve bundled configuration and publishing template paths inside the Maintainer PHAR on Windows.
- Register bundled commands explicitly so the PHAR can resolve command names on Windows.

## [1.6.0] - 2026-11-03

### Documentation

- **Improve documentation** (`07b761f`)
  Updated the documentation (CHANGELOG/docs) to reflect upcoming 1.6.0 changes and provide clearer guidance for maintainers/users. This includes documenting fixes such as AI commit prompt truncation to avoid provider context-length failures, the quality-fix execution order adjustment (Rector before Pint), and README version badge markup/behavior updates (including marker-based migration and single-line badge formatting). Also documented the underlying README badge maintenance behavior changes so users can better understand how version badges are inserted/updated and what to expect.

## Unreleased

### Fixed

- Limit the AI commit prompt for large staged changes so oversized diffs are less likely to exceed the provider’s context window.
- Run Rector before Pint in the default quality fix workflow so Pint formats Rector’s changes.
- Keep managed README version badges on one line and migrate legacy comment blocks in place.

## [1.5.2] - 2026-10-20

### Features

- **Enforce strict structured output for release changelog types** (`669e9f6`)
  This update enforces strict structured output for AI-generated release changelog entries to ensure only supported Conventional Commit types are produced.

Key changes:
- Changelog configuration guidance: The release changelog documentation was updated to state that the release process now requests strict structured output from AI providers. If a provider returns an invalid changelog `type`, the release aborts with an error that includes (a) the originating commit identifier, (b) the received invalid value, and (c) the list of allowed types.
- Strict agent execution: `ReleaseChangelogAgent` was updated to run in strict mode via the `#[Strict]` attribute (alongside the existing `#[UseCheapestModel]`). This affects how responses are validated/accepted and reduces the chance of providers emitting unexpected or non-conformant structures.
- Improved error diagnostics: `LaravelAiReleaseChangelogGenerator` now enhances validation failure messaging when an AI provider returns an invalid changelog entry `type`. The thrown `RuntimeException` message now includes the commit hash, a debug/truncated representation of the returned `type`, and the full list of expected types (`self::TYPES`) instead of a generic message.
- Test coverage: Unit tests were expanded to confirm:
  - The generator requests strict output using an OpenAI JSON schema with `strict: true`, and that `entries[].type` is constrained to the allowed enum set: `feat, fix, docs, style, refactor, perf, test, build, ci, chore, revert`.
  - Invalid `type` values (unknown category, null, non-string) are rejected and cause `generate()` to throw a `RuntimeException` that includes the commit hash, the invalid received value, and the expected allowed types.

Why it matters / user impact:
- Release changelog generation becomes more reliable and deterministic across AI providers by preventing unsupported changelog entry types from being accepted.
- Failures become easier to diagnose because exception messages now contain the commit identifier and the specific invalid value.

Compatibility and migration:
- The change is primarily about stricter validation. If any provider/configuration previously produced changelog `type` values outside the allowed set, the release process will now fail early instead of accepting them.
- No public API/config keys are described as changed; migration is only relevant for any workflow that relies on previously non-compliant AI outputs.

## [1.5.1] - 2026-09-04

### Fixes

- **Preserve template indentation/layout in packaged PHAR** (`827e661`)
  Updated the PHAR distribution process so that publishable templates keep their exact indentation and layout when shipped inside the PHAR. This matters because prior packaging behavior could alter whitespace/formatting, making configuration/template contents harder to diff, validate, or consume reliably.

Concretely, the release/publishing pipeline was adjusted to package `config/maintainer.php` and `config/maintainer_secrets.php` as unmodified template files via a dedicated `files-bin` group in `box.json`, rather than through the broader `files` set. This change helps ensure JSON and other project templates remain packaged without modification.

To prevent regressions, unit test coverage in `tests/Unit/ComposerManifestTest.php` was refined and expanded to verify:
- `box.json` no longer includes `directories` for `config`/`resources` (ensuring configuration separation is explicit).
- Config files are split correctly between compacted `boxManifest['files']` entries (e.g., `config/ai.php`, `config/app.php`, `config/commands.php`) and unmodified template entries in `boxManifest['files-bin']` (e.g., `config/maintainer.php`, `config/maintainer_secrets.php`).
- Built PHAR contents preserve byte-for-byte template formatting by asserting `getContent()` for `config/maintainer.php`, `config/maintainer_secrets.php`, and `resources/pint.json` matches the repository-root files exactly.

User impact: shipped PHAR distributions should now retain exact template formatting for the affected configuration/templates, improving consistency and reducing risk of whitespace/layout-related issues at runtime.

Compatibility/Migration: no source-level migration is required for consumers; this is a packaging/publishing behavior fix. If you rely on non-standard assumptions about how these template files were previously formatted when installed from the PHAR, re-validate those assumptions.

## [Unreleased]

### Fixes

- Request strict structured output for AI-generated release changelog entries so supported providers enforce the allowed Conventional Commit types. Invalid types still abort the release, with an error identifying the commit, received value, and allowed types.
- Preserve the indentation and layout of the published `config/maintainer.php` and `config/maintainer_secrets.php` arrays in the distributed PHAR. JSON and other project templates remain packaged without modification.

## [1.5.0] - 2026-09-03

### Features

- **Introduce contract-based code-quality workflows and fix** (`c993c64`)
  This release introduces a contract-based approach to the code-quality workflows and “fix/check” command wiring, and adjusts how quality tooling is exposed to consumers.

Key changes:
- Replaces the previous quality workflow exports with explicit consumer integration surfaces built around quality “contract” FQCNs (e.g., `RunsPintFix` / `RunsPintCheck`, plus related SSH/encryption and Deployer/maintainer surfaces). This matters because it narrows what is publicly exportable/consumable, reducing accidental coupling to internal classes.
- Updates quality tool selection and discovery around contract implementations rather than older console command classes. As a result, consumers should migrate any references from legacy `App\Support\Quality\Commands\...` entries used by `quality.fix` and `quality.test` to the corresponding `Runs...` contract FQCNs.
- Improves Versionable class discovery by using both the production Composer `autoload.classmap` and direct production PSR-4 namespaces so that exact-file exports remain correct without expanding broader namespaces.
- Refactors CI/menu/workflow UX by splitting the former single `quality` flow into two separate workflows and menu entries:
  - `quality:fix` (defaults include Pint, Rector, and the package script invoking the fix workflow)
  - `quality:check`
  This changes how users select and run quality tooling (the prior multiselect/CI menu for individual tools is removed; users instead select `quality:fix` or `quality:check` and optionally narrow with `--tool=*`).

Command and workflow behavior updates:
- Deletes the old LaravelZero console command `app/Commands/CI/RunQualityCommand.php`, including its `quality {--tool=*}` interactive behavior (tool config creation, extra-arg derivation from maintainer config, and optional git commit prompting). Any external consumers invoking that command/behavior will break because it no longer exists.
- Adds a new command `quality:check` (`app/Commands/CodeQuality/RunCheckCommand.php`) extending shared workflow logic; it is wired to `quality.test` configuration and targets CI code-quality checks.
- Adds a new command `quality:fix` (`app/Commands/CodeQuality/RunFixCommand.php`) extending the shared workflow logic; it is wired to `quality.fix`, labeled appropriately, and indicates it can both create a commit and run checks. It supports `--tool=*` to run only selected configured tools.
- Introduces a shared abstract workflow command `RunCodeQualityWorkflowCommand` implementing the core execution flow: validates project root, loads a list of configured `QualityCommand` contract implementations from the maintainer configuration provided by subclasses, supports interactive tool selection, checks tool availability per project root (skipping with warnings if unavailable), and resolves/uses tool-specific configuration when declared by each tool.

Release and service integration changes:
- Release creation now runs `quality:fix` non-interactively (failing the release command if it fails) and conditionally runs `quality:check` non-interactively based on `shouldRun()`. This is done with a helper that preserves prompt/input interactivity after `--no-interaction => true`.
- The maintainer version constant is bumped to `1.5.0`.
- Adds new container bindings for the quality fix/test contract types so the framework can resolve `RunsPintFix`, `RunsRectorFix`, `RunsPestCheck`, `RunsPintCheck`, `RunsPhpStanCheck`, `RunsVitePlusCheck`, `RunsVitePlusTest`, and `RunsVueTscCheck` to their concrete command implementations.

Quality contract surface additions (new types):
- Adds new quality contract marker interfaces under `App\Quality\Contracts` for code-quality typing/organization, including (at minimum) `RunsPestCheck`, `RunsPhpStanCheck`, `RunsPintCheck`, `RunsPintFix`, `RunsRectorFix`, and `RunsVitePlusCheck`. These interfaces are empty/marker-only.

Migration / compatibility notes:
- You must migrate any `quality.fix` / `quality.test` configuration entries that pointed to `App\Support\Quality\Commands\...` into the new `Runs...` contract FQCNs.
- If you used or automated the removed `quality` command behavior (`app/Commands/CI/RunQualityCommand.php`), update scripts to use `quality:fix` and/or `quality:check` instead.
- Package publishing behavior is adjusted to skip Maintainer SSH key email generation for Laravel package project types (no application encryption key dependency).

Overall impact:
- User-facing CLI workflow names and menu structure change (CI “quality” is split into `quality:fix` and `quality:check`).
- External integrations relying on the deleted `quality {--tool=*}` command must be updated.
- Release automation is strengthened by enforcing non-interactive quality runs during release creation.

## [1.4.0] - 2026-08-28

### Features

- **Review generated commit messages before committing** (`e465810`)
  Adds a new interactive step that reviews generated commit messages before they are finalized and committed. Generated commit messages are now always routed through a reviewer UI (a textarea prompt) where users can edit the suggested message; manual messages also use the same editing flow. Implementation-wise, the interactive flow in the commit command is refactored to use injected workflow/UX services: `CommitWorkflowPrompts` (for diff review, message mode selection, and push-to-origin decisions) and `CommitMessageReviewer` (for editing/validating commit message text). For non-manual AI modes, commit-message generation still happens (including optional additional context for `AiWithContext`), but the resulting suggested message is then presented for user editing rather than being used directly. User impact: commits no longer become immutable immediately after AI generation; users get an explicit “Review the generated commit message” editing step and validation (non-empty trimmed message). Compatibility/migration: no public API/CLI signature changes are indicated; however, users will see an additional interactive prompt when generating commit messages (AI modes), and release title editing is similarly handled in the release flow (see related changes in this release).

### Refactoring

- **Inject commit workflow prompts for deterministic tests** (`a12af19`)
  Refactors the commit/release title generation and commit-message editing flows used during tests to remove platform-dependent prompt fallback behavior. This makes interactive review/generation-mode/push decisions deterministic on Windows by explicitly injecting the prompt behavior (review/generation-mode/push decisions) rather than relying on OS-specific prompt resolution. User impact: interactive CLI prompting behavior becomes more predictable in test and CI environments, without changing the CLI surface area. Compatibility/migration: no migration required; this is internal test determinism/behavioral consistency work.

## [1.3.0] - 2026-08-28

### Features

- **Opt-in Pest parallel execution and normalize AI release titles** (`f37d602`)
  Introduces opt-in parallel Pest execution controlled by `quality.pest.parallel` (default `false`) and the `MAINTAINER_PEST_PARALLEL` environment variable; when enabled, the quality workflow forwards Pest’s `--parallel` flag to speed up CI test runs. Updates AI-generated GitHub release title handling by prefixing titles with the exact selected tag in `TAG - <compact outcome>` form, normalizing AI output to avoid duplicating an already-present version/tag, and limiting the outcome text length for cleaner release listings. Refines SemVer release increment recommendations based on Laravel project type: reusable packages still consider developer-facing AI/MCP/development AI instructions, while Laravel applications omit conventional development-AI evidence; if an application’s diff contains only omitted development AI/support/dependency-related changes, the recommender deterministically defaults to a patch (and does not prompt AI for increment rationale). Expands quality CLI argument routing so Pest/PhpStan receive their tool-specific options via a `match` structure, and adds validation that `quality.pest.parallel` must be a boolean—CI now throws a runtime exception with `quality.pest.parallel must be true or false.` on invalid configuration. Updates AI release-notes generation and diff-chunking to support these title-format and recommendation-context changes (including new `ReleaseDiffChunker` omission controls and added diff-context state for whether any analyzable changes remain), and bumps the maintainer version constant to `1.3.0`. Adds/updates tests to cover the new title payload (GitHub release publishing includes `title`), the new configuration default and env override for `quality.pest.parallel`, quality command success/failure behavior (including `--parallel` and invalid-value handling), and improved release title normalization behavior when the AI agent includes the version/tag in its suggested title. Compatibility impact: downstream consumers expecting AI agent titles to include version/tag inside the `title` field may observe different content (the version/tag is now handled deterministically by the caller/generator); CI behavior changes include stricter boolean validation for `quality.pest.parallel` and potentially different release increment recommendations for Laravel applications where only development-AI artifacts changed. Migration: set `MAINTAINER_PEST_PARALLEL=true` (or configure `quality.pest.parallel` to a real boolean) only if parallel execution is desired, and ensure any maintainer configuration sets `quality.pest.parallel` to `true`/`false` (not strings/other values) to avoid CI failures.

## [1.2.0] - 2026-08-28

### Fixes

- **Scope project .env variables during maintainer configuration evaluation** (`d126185`)
  This release fixes an environment-leakage issue during Maintainer’s evaluation of a consuming project’s configuration. Maintainer now scopes values loaded from the consuming project’s `.env` so they are only used while evaluating maintainer configuration, and are prevented from persisting into subsequent quality-tool and deployment subprocess environments.

Why it matters: previously, `.env`-loaded values could bleed into later subprocesses, which could cause quality tools to run with the wrong environment. A concrete impact mentioned is PHPStan causing a subsequent Pest run to inherit the app’s local environment instead of the PHPUnit/test environment.

In addition, the fix includes related execution and packaging hardening:
- Quality binaries are now executed with the same PHP interpreter that started Maintainer on POSIX systems, avoiding interpreter mismatches that could occur when using `env php` shebang resolution.
- PHAR packaging now includes only an explicit allowlist of distributed configuration files; local development config files (e.g., `config/dev_maintainer.php`, `config/dev_maintainer_secrets.php`) are no longer bundled. The build is also checked for local config path/credential signatures to prevent accidental inclusion.
- Maintainer SSH identity handling is mentioned as part of the broader fix set.

User impact: users running Maintainer in projects with `.env` files should see fewer unexpected side effects where later tools (tests/quality/deployment) inherit the wrong environment variables.

Compatibility/migration: no configuration keys or public APIs are described as changed; this is primarily a behavioral correction. If any workflows implicitly relied on the old (leaky) behavior, they may need adjustment to explicitly pass required environment variables to the subprocesses.

## [1.1.0] - 2026-08-20

### Features

- **Add deploy:unlock command, contrib deploy recipe, and SSH key wrapper** (`f56f015`)
  Introduces new deployment ergonomics by adding (1) a `deploy:unlock` command and (2) a Deployer contribution recipe under `app/Deployer/contrib.php` to wire maintainer SSH identity handling into Deployer. Also adds/introduces an SSH key wrapper via console tooling so keys can be decrypted/obtained as needed for deployments. Functionally, this enables unlocking failed deployments and standardizes identity usage for Deployer tasks while keeping SSH identity lifecycle explicit and controlled. Compatibility impact: adds new CLI surface area (new commands/recipes); existing workflows should continue to work.

- **Add deploy workflow delegating to consuming Deployer binary** (`0d6443b`)
  Adds a new `deploy` command/workflow that delegates execution to the consuming project’s Deployer binary. The command resolves the consuming project root via `ProjectPath`, then builds Deployer CLI arguments from provided options (e.g., file/tag/revision/branch/overrides/limits/no-hooks/plan/start-from/log/profile) and streams Deployer output to the console. It includes explicit error handling and preserves the Deployer exit code on failure, enabling predictable automation behavior. Compatibility impact: introduces a new CLI command; scripts should be updated to use `deploy` (delegation wrapper) if they previously invoked Deployer directly in a different way.

- **Add env config support and encrypted secrets keys** (`4df96b9`)
  Enhances maintainer configuration by adding support for environment-based configuration and adding encrypted secrets key handling. This matters because it allows deployments to use secrets safely (encrypted at rest) while enabling configuration to be provided via environment variables. Compatibility impact: users may need to ensure the new encrypted secrets key configuration (e.g., required environment/app key or maintainer secrets key) is set so encryption/decryption can succeed.

- **Add config publish workflow and migrate Maintainer config** (`224bde0`)
  Introduces an interactive `config:publish` workflow that lets users select which configuration templates to publish, optionally choose a project type (Application/Package) for project-specific templates, and decide whether to add published destinations to `.gitignore` (default yes). It also changes overwrite behavior to be conservative by default (preserve), requiring explicit confirmation for overwriting existing files (default no for existing destinations). For maintainer secrets, it prompts for an email and passes it through `sshKeyEmail()` (with email validation via `filter_var`). Additionally, it migrates Maintainer configuration flow to align with the new menu/commands architecture. Compatibility impact: replaces/obsoletes the old `init`-driven setup process; users should migrate to `config:publish` and follow new prompts for overwrite and `.gitignore` updates.

### Fixes

- **Restrict PHAR package to explicit config allowlist** (`5c7541c`)
  Tightens PHAR packaging/repackaging rules to only include PHAR content that matches an explicit configuration allowlist. This reduces the risk of unintentionally shipping unwanted files into the PHAR distribution and improves security/supply-chain hygiene. Compatibility impact: deployments that relied on implicitly included files will need to ensure those files are present in the allowlist configuration.

### Refactoring

- **Centralize consuming project root paths via project_path()** (`d3e908c`)
  Refactors code to centralize consuming project path resolution through a shared `project_path()` helper. This standardizes how paths are derived across deployment/command code paths, reducing drift and path-handling inconsistencies. User impact is primarily stability/maintenance; compatibility impact is limited unless external integrations depended on prior ad-hoc path construction quirks.

- **Restructure Maintainer console menus into CI/Configuration/Deployment/Versioning** (`aadfb7f`)
  Reworks the interactive `MaintainerCommand` UI from a single flat “which workflow” prompt into a hierarchical menu with dedicated sections (CI, Configuration, Deployment, Versioning, Exit). Adds submenu flows for configuration (`config:publish`, `ssh:key`, `ssh:public`), deployment (`deploy`, `deploy:unlock`), and CI quality tool selection. Also updates non-interactive guidance to reference `config:publish` instead of the removed `init` flow and implements submenu cancellation behavior so Ctrl+C returns to the main menu rather than terminating the entire command. Compatibility impact: users/scripts relying on older menu text or prompt order will change; integrations that expected `init` behavior must migrate.

- **Remove init workflow and migrate SSH key naming** (`3eae4c7`)
  Removes the `init` console workflow and updates related SSH key naming/usage so configuration/secrets and keys align with the new publish/unlock/ssh tooling. Compatibility impact is significant: the `init` command is no longer available, so any user flow that depended on it to generate `maintainer.json` / `maintainer_secrets.json` and update `.gitignore` must be migrated to the new `config:publish` and related commands.

- **Centralize consuming project root paths via project_path()** (`d3e908c`)
  Refactors code to centralize how the consuming project’s filesystem paths are resolved using a shared `project_path()` helper. This eliminates inconsistencies across commands (notably deployment-related ones) and ensures related operations derive roots consistently. User impact is mainly improved stability and fewer environment-specific edge cases; migration is not expected unless external code relied on non-standard path derivation.

### Tests

- **Normalize PHAR scanner entry paths for distributed archives** (`4b7648b`)
  Updates the distributed PHAR scanning logic to normalize PHAR entry paths. This makes scanner behavior consistent across environments/packaging layouts where path formats can differ (e.g., differing prefixes or separators), reducing missed/incorrect matches during scanning. User impact is indirect but important for reliability of scanning in packaged/distributed artifacts; no CLI/API changes are implied.

## [Unreleased]

### Features

- Export only explicit consumer integration surfaces through Composer: readable code-quality contracts, versioning contracts, SSH helpers, encryption support, Deployer integration, and the root `Maintainer` version class. New directories under `app/` remain private unless deliberately added to the production autoloader. Published and distributed quality configuration now uses stable identifiers such as `RunsPintFix` and `RunsPintCheck`, while Maintainer resolves them to private implementations internally. Migration: replace every `App\Support\Quality\Commands\...` entry in `quality.fix` and `quality.test` with its corresponding `Runs...` contract.
- Discover versionable classes from production Composer `autoload.classmap` entries as well as direct production PSR-4 namespaces. This keeps exact-file public exports usable without opening a broader package namespace.
- Replace the single `quality` workflow and **CI** menu with **Code Quality**, split into `quality:fix` and `quality:check`. Fix defaults to Pint, Rector, and the package script that invokes `vp check --fix`; CI Check defaults to Pest, Pint test mode, package scripts that invoke `vp check`, `vp test`, and `vue-tsc --noEmit`, then PHPStan. The ordered `quality.fix` and `quality.test` configuration lists contain public contract FQCNs and drive the default interactive multi-selection. PHP commands now require both their `vendor/bin` executable and recognized configuration file; frontend commands require both their `node_modules/.bin` executable and a matching `package.json` script, whose name is discovered from its command contents. Missing requirements emit a `Skipped` warning without failing the remaining workflow. Migration: replace automation that invokes `quality` with `quality:fix` or `quality:check`, and customize the new contract lists when the distributed selection is not appropriate.
- Present generated commit messages and GitHub release titles in editable Laravel Prompts textareas before using them. Manual commit messages use the same editor, while edited release titles must preserve the exact `TAG - compact outcome` format.
- Add opt-in parallel Pest execution through `quality.pest.parallel` or `MAINTAINER_PEST_PARALLEL`. The default remains `false`; when enabled, the quality workflow passes Pest's native `--parallel` flag.
- Prefix every generated GitHub release title with the exact selected tag using `TAG - compact outcome`. AI output is normalized so an already-present version is not duplicated, and the outcome portion is bounded for concise release listings.
- Scope SemVer recommendations by Laravel project type. Package recommendations continue to consider development AI instructions and MCP configuration, while Laravel applications omit conventional AI-assistant rules, prompts, skills, and MCP files because they do not change the delivered application. An application release containing only omitted development-AI or generated/dependency changes now defaults deterministically to patch without prompting AI.
- Add a `deploy:unlock` command and Deployment submenu workflow that invoke Deployer's native `deploy:unlock` task with host selectors, alternative recipes, configuration overrides, execution limits, hooks, plans, logs, and profiles. The command uses the same temporary Maintainer SSH identity lifecycle and returns Deployer's original exit code.
- Group the interactive menu into CI, Configuration, Deployment, and Versioning submenus. `Ctrl+C` returns from a submenu to the main menu, where Exit closes Maintainer. Compatible terminals are cleared on each navigation before the banner and current breadcrumb are redrawn, with a non-clearing fallback for unsupported terminals. CI uses a multi-select to run any tool combination in one workflow, backed by the repeatable `quality --tool=<tool>` option; omitting the option preserves the complete quality sequence.
- Add an interactive `config:publish` workflow with granular template selection for Maintainer settings and secrets, Pint, Rector, PHPStan, Pest/PHPUnit, and Deployer. Selected files can be added to `.gitignore` by default without duplicate entries. Every existing destination requires an explicit per-file overwrite confirmation that defaults to preserving the file.
- Add a package-managed Deployer contribution recipe. The `deploy` command passes its absolute path through `MAINTAINER_CONTRIB`, allowing the published `deploy.php` to import it after the Laravel and npm recipes while keeping project configuration, hosts, and hooks in the consuming project.
- Add a `deploy` command and interactive workflow that delegate deployments to the consuming project's `vendor/bin/dep`, stream Deployer output, preserve interactive terminal access, forward supported deployment options and selectors, and return Deployer's exit code. When Maintainer secrets contain an encrypted `ssh_key`, the wrapper decrypts it into a restricted temporary identity file, supplies only that file's path to Deployer, and deletes it after the process finishes, including failed deployments. Projects without a generated key keep Deployer's normal SSH configuration.
- Add an opt-in `repository:tag` Deployer task that queries remote tags without peeled-reference duplicates, sorts semantic versions newest-first, filters by the configured `N.x` branch major, limits the interactive choices to 10 tags by default, and uses the selected tag as the deployment target. Configure `repository_tag_limit` to change the number of choices; an explicit `--tag` skips remote discovery and prompting.
- Add an authoritative `pm2:config` Deployer task for ecosystem configuration changes. The task validates `pm2_config_file`, `release_path`, the ecosystem file, and the PM2 executable; inspects `pm2 jlist` as JSON; deletes existing processes only when the list is non-empty; starts the configured ecosystem with updated environment values; and saves the resulting PM2 state. It remains opt-in and can be hooked into a deployment or invoked from another task.
- Move project configuration from root-level JSON files to `config/maintainer.php` and `config/maintainer_secrets.php`. Both files return arrays and project values are recursively merged over the latest distributed PHP defaults. `config:publish` is the single configuration creation workflow, while legacy JSON remains readable for manual migration. Source development uses the configurable `dev_` prefix to keep local overrides separate from packaged defaults; Laravel Zero's production build environment disables that prefix in the PHAR.
- Remove the redundant `init` command and workflow menu entry. Configuration creation now always uses the selective, overwrite-protected `config:publish` workflow.
- Support Laravel-style `env()` calls in Maintainer configuration files. Distributed and published templates now expose environment-backed defaults, and Maintainer loads the consuming Composer project's `.env` before evaluating its configuration while preserving operating-system environment precedence.
- Add Laravel's authenticated encryption layer through `Crypt`, `encrypt()`, and `decrypt()`. The lazily resolved encrypter requires `maintainer_secrets.key`, whose distributed default is `env('APP_KEY')`, and throws `MissingAppKeyException` only when encryption is requested without an available key.
- Generate an OpenSSH Ed25519 key when publishing Maintainer secrets. Only the Laravel-encrypted private key is stored under `ssh_key`; `ssh:key` decrypts it, `ssh:public` derives the public key on demand, and consumer-side `maintainer_ssh_key()` and `maintainer_ssh_public_key()` helpers call the same public key service directly without starting a subprocess. Published files receive normalized line endings, trailing whitespace, and final newlines. Key generation uses phpseclib without requiring the Sodium extension or an external `ssh-keygen` binary.

### Fixes

- Offer to run `quality:check` after every successful interactive `quality:fix` workflow and then explicitly ask before entering the commit workflow. Nested non-interactive checks now restore the parent prompt state, preventing the commit confirmation from silently accepting its default and jumping directly to diff review. The release workflow runs fixes without offering a separate quality commit, presents the check offer before staging, and retains its existing rollback when a fixer or accepted check fails.
- Skip SSH identity generation when publishing Maintainer secrets for a Laravel package. Package projects no longer need an application `.env` file or `APP_KEY` just to run `config:publish`; the secrets file is published with `ssh_key` set to `null`, while Laravel applications retain encrypted key generation and validation.
- Scope values loaded from a consuming project's `.env` to Maintainer configuration evaluation. Project variables no longer leak into later quality-tool or deployment subprocesses, preventing PHPStan from causing a following Pest run to inherit the application's local environment instead of PHPUnit's testing environment. Existing operating-system and CI variables keep their precedence.
- Run project quality binaries with the same PHP interpreter that started Maintainer on POSIX systems. This prevents Pint, Rector, PHPStan, or Pest from selecting a different or broken PHP installation through their `env php` shebang. No configuration or migration is required.
- Package only an explicit allowlist of distributed configuration files in the PHAR. Local `config/dev_maintainer.php` and `config/dev_maintainer_secrets.php` files are no longer collected by Box, and the committed build is checked for local configuration paths and common credential signatures.
- Initialize the temporary Maintainer SSH identity silently while importing the shared Deployer contribution recipe. Every remote task in that invocation now receives the identity, including direct unlock, lock inspection, rollback, release listing, log, push, granular task, `--no-hooks`, and `--start-from` flows. The hidden hooks only report the selected identity after Deployer output is available.
- Preserve comments and indentation in every published project template from the PHAR. The `resources` directory is now packaged without Box compactors, preventing PHP templates such as `deploy.php` and `rector.php` from being stripped before `config:publish` reads them.
- Configure Deployer's temporary SSH `identity_file` without writing to its output service while the shared recipe is being imported. Deployer initializes console output only after loading recipes, so this prevents `Uninitialized "output" in Deployer container` before a deployment can start.

### Tests

- Keep the editable commit-message workflow regression test deterministic on Windows by injecting its review, generation-mode, and push decisions instead of relying on platform-specific prompt fallback behavior.
- Keep the Maintainer test suite portable across Windows and POSIX runners. Deployer task fixtures now match Deployer's Bash execution environment, command assertions ignore Windows-only serialization quotes, path assertions use the host directory separator, and the PHAR credential scanner normalizes archive entry paths before excluding vendored dependencies.

### Refactoring

- Remove abandoned code from the previous quality workflow: the development-only `maintainer_config()` and `maintainer_config_missing()` helpers, automatic template installation through `QualityConfigurationManager`, and unused quality-tool presentation methods. Configuration publishing remains exclusively owned by `config:publish`, while quality workflows only locate existing project configuration.
- Organize console command classes into CI, Configuration, Deployment, and Versioning namespaces that mirror the interactive menu structure.
- Centralize consuming-project path resolution in the Laravel-style `project_path()` helper. Relative paths accept either slash style and are normalized for the host operating system, while Maintainer-owned paths use Laravel's `base_path()`, `config_path()`, and `resource_path()` helpers.

## [1.0.0] - 2026-08-17

### Features

- **Display version in maintainer banner** (`ad29f27`)
  Enhances the maintainer CLI banner to append `Maintainer::VERSION`, making it easier for users to verify which installed version they are running. This is user-facing but non-breaking: it changes only display output. Compatibility: no API changes. Migration: none.

- **Bound AI release diff analysis with chunking and summaries** (`f751e3a`)
  Limits AI analysis of release diffs by chunking the diff and producing per-fragment summaries, reducing the chance of context-window failures and improving robustness for larger diffs. Why it matters: AI-based release tooling must scale to real-world repository diffs. User impact: more consistent generation of changelog/release artifacts for large change sets; output quality should improve due to guided summarization. Compatibility/migration: no manual migration, but the structure/content of AI-generated summaries may differ from prior behavior.

- **Pass current and next versions to versioning callbacks** (`6e83eb7`)
  Updates the versioning lifecycle so that callbacks receive both the current version and the next target version. This matters because callbacks often need to compute behavior based on an explicit version transition (e.g., updating files, validating constraints, or customizing changelog sections). User impact: improved callback capability/expressiveness. Compatibility: existing callback signatures may need adjustment depending on how the callback interface is defined in the codebase. Migration: update any custom `BeforeVersioning`/`AfterVersioning` implementations to accept/use the new parameters as applicable.

- **Normalize directory paths and log content handling in RunQualityCommandTest** (`cb57143`)
  Improves test robustness by normalizing directory paths and log content handling in `RunQualityCommandTest`. This helps avoid platform-specific failures and makes assertions less brittle. User impact: none directly (test-only). Compatibility/migration: none.

- **Add ReleaseDiffReviewer with browser review and terminal pause support** (`fea4324`)
  Introduces `ReleaseDiffReviewer`, adding a review step that can render diffs for browser inspection and optionally pause in the terminal for user confirmation. Why it matters: release workflows benefit from an explicit human review loop, especially when AI-generated changelog/release notes are involved. User impact: more controlled release creation workflow with improved review ergonomics. Compatibility: no API breaking changes implied, but release flow UI/interaction changes (an additional review step/pause) may affect automation scripts if they rely on fully non-interactive execution.

- **Support zero-major SemVer branches and improve platform compatibility** (`8e8c090`)
  Enhances SemVer handling for zero-major branches and improves platform compatibility, along with refinements to content handling. This matters for repositories whose branching/version scheme starts with `0.x` and for ensuring consistent behavior across environments/OSes. User impact: more reliable release/version behavior in early-stage versioning and fewer cross-platform issues. Compatibility/migration: behavior changes in version inference/content handling; migration typically not required but automation expectations may need validation.

- **Introduce AI-powered release versioning and changelog generation** (`a65f1d1`)
  Adds AI-powered tooling to recommend release version increments and generate changelog entries as part of the release workflow. Why it matters: reduces manual effort and improves speed/consistency in release notes. User impact: `release:create` can now use AI to draft changelog and version increment recommendations. Compatibility: introduces new behavior and potential new dependencies/configuration for AI operations. Migration: ensure AI configuration/environment is set up if you enable AI features; otherwise the non-AI path should remain functional depending on existing defaults.

- **Add Git commit workflow with AI-generated message support** (`feb74be`)
  Adds a Git commit workflow that supports AI-generated commit messages. Why it matters: streamlines developer commit creation and enforces Conventional Commit structure. User impact: new interactive/assisted commit flow, potentially changing developer experience. Compatibility: introduces new CLI command/workflow; no breaking changes expected for existing git usage. Migration: none unless you want to adopt the new commit command.

- **Add HTML Git diff generation and browser viewing workflow** (`6712dda`)
  Adds functionality/workflow to generate HTML Git diffs and view them in a browser. This supports review of changes, particularly useful for AI-assisted release workflows. User impact: new option to visually inspect diffs. Compatibility: adds a command/path; no breaking changes expected. Migration: none.

- **Add release:create and maintainer commands; replace InspireCommand** (`9d8f6a9`)
  Implements `release:create` and `maintainer` commands, replaces `InspireCommand`, and updates documentation/tests accordingly. Why it matters: establishes the core CLI entry points for release and interactive maintenance tasks. User impact: command set changes; users should use the new commands. Compatibility: if you used the old `InspireCommand`/CLI entry points, they may no longer exist. Migration: update your command usage to `maintainer` and `release:create`.

- **Generate HTML or Markdown version badges in README** (`4f6de16`)
  Includes the changes introduced by commit 4f6de16: feat: generate HTML or Markdown version badges in README.

### Fixes

- **Reconcile AI release changelog hashes with git commits** (`4498dcc`)
  Fixes AI-generated release changelog entries so that they reconcile against actual git commits. This matters because deterministic traceability is critical for changelogs: entries must map to real commit hashes. User impact is improved reliability/accuracy of generated changelog output. Compatibility and migration: no breaking compatibility changes, but generated changelog history for the affected release can differ from previously generated outputs.

- **Fetch missing GitHub release tags from origin** (`9d5675a`)
  Improves the release flow by fetching missing GitHub release tags from `origin` when they are not present locally. This prevents the release process from missing context about the latest release state, which can otherwise lead to incorrect version selection and changelog/release note generation. User impact: more reliable `release:create` behavior when local tag state is incomplete. Migration: none required.

- **Reject non-interactive execution for maintainer command** (`fe78a0c`)
  Ensures the `maintainer` command is rejected when run in non-interactive mode, and updates error messaging, tests, and documentation with workflow instructions. Why it matters: interactive CLI commands can behave incorrectly or hang in CI/non-interactive environments. User impact: clearer failure behavior when automation tries to run interactive commands. Compatibility: scripts that previously invoked `maintainer` non-interactively may now fail. Migration: run `maintainer` in interactive contexts, or adjust scripts to use non-interactive-friendly alternatives if provided.

- **Prevent README badge updates inside code fences** (`9a53012`)
  Includes the changes introduced by commit 9a53012: fix: prevent README badge updates inside code fences.

### Documentation

- **Clarify README and documentation links** (`d5e9844`)
  Updates README and other documentation links for improved clarity and easier navigation. This affects where users click to learn about usage and configuration, but it does not change runtime behavior or APIs. Compatibility impact is limited to documentation consumers; no migration is required.

- **Update README badges to reference 1.x branch workflows** (`0e99316`)
  Updates README badges so they point to 1.x branch workflow references. This helps users find the correct CI status indicators. User impact: documentation-only; no behavior changes. Migration: none.

### Code Style

- **Update branding and requirements** (`17167cf`)
  Updates branding and requirements. This likely affects visible naming/branding text and documented constraints. User impact: documentation/branding changes. Compatibility: if requirements change (e.g., PHP/library minimums), this affects installation. Migration: ensure your environment meets the updated requirements in docs.

### Refactoring

- **Add version selector and refine initial zero-major handling** (`611b56f`)
  Refactors release/version selection logic by adding a version selector and updating handling for the initial “zero major” state in SemVer-like workflows. This matters for projects starting at `0.x.y` where the rules for next versions can be unintuitive. User impact: more correct and predictable version selection in the release tooling. Compatibility: behavior change in version calculation; migration may not be required, but users relying on previous selection semantics should be aware that outputs can shift for early-stage versioning.

- **Refine test and class method chaining and exception handling** (`1d1dce8`)
  Refactors for more concise method chaining and updates exception handling patterns across tests and classes. Goal: reduce verbosity while improving clarity and consistent error behavior. User impact should be limited to more predictable failure modes and cleaner internal code; no API changes intended. Compatibility: if exception types/messages surface, tests or integrations might need updates. Migration: none expected for typical usage.

- **Refactor tests and classes for concise object instantiation** (`ff0124a`)
  Refactors code to simplify object instantiation patterns in tests and classes, improving readability while keeping behavior intended to remain the same. User impact: none directly. Compatibility/migration: none expected.

- **Introduce JsonTemplateFormatter for consistent JSON formatting** (`6b3ef64`)
  Adds `JsonTemplateFormatter` to ensure consistent JSON formatting across configuration contexts. This matters because reliable JSON formatting improves diffability, test stability, and downstream parsing expectations. User impact: more consistent JSON output/formatting where templates are used. Compatibility: if consumers depended on a specific formatting style, they may see different whitespace/ordering behavior. Migration: none unless you do strict string comparisons of formatted JSON.

- **Refactor MaintainerConfiguration and ComposerManifestTest; update rector/phpstan config and composer.lock** (`dc084ce`)
  Improves robustness/simplicity in `MaintainerConfiguration` and `ComposerManifestTest`. Also removes unused paths (`public`, `resources`, `routes`) from `rector.php` and `phpstan.neon`, and updates `composer.lock` with additional dependencies to enhance functionality (including packages like `fruitcake/php-cors`, `guzzlehttp/uri-template`, `iamcal/sql-parser`, `larastan/larastan`). User impact: improved internal configuration handling and potentially better static analysis/inspection coverage. Compatibility: dependency set changes can affect tooling; runtime behavior changes are not claimed but new dependencies are introduced for package operations/testing. Migration: run `composer install` to pick up lock changes; review any local static analysis config overrides if you customize them.

- **Refactor bootstrap and namespace structure** (`fdc3c32`)
  Refactors bootstrap and namespace structure to improve project organization. Why it matters: cleaner initialization and namespacing reduces complexity and can prevent autoloading issues. User impact: minimal if autoloading works correctly. Compatibility: if external references to old namespaces/classes exist, they may break. Migration: update any custom integrations that rely on previous namespace structure.

### Tests

- **Centralize temporary directory deletion helper** (`071c465`)
  Refactors tests by centralizing a helper that deletes temporary directories. This improves test maintainability and reduces duplication, without intended functional changes to production code. User impact: none. Compatibility/migration: none.

- **Enable fileinfo extension in tests workflow for PHP 8.5** (`1df3f47`)
  Updates the GitHub Actions test workflow to enable the `fileinfo` PHP extension for PHP 8.5. Why it matters: some code paths or dependencies require `fileinfo`, and CI must mirror requirements. User impact: more reliable CI/test execution on PHP 8.5. Compatibility/migration: none beyond CI environment.

### Build

- **Add default PHPUnit configuration for Laravel package projects** (`4c4c7d7`)
  Adds a default `phpunit.xml` configuration suited for Laravel package projects. This improves out-of-the-box test configuration consistency for new/standard environments. User impact: easier contributor setup and more consistent test execution. Compatibility: may change test defaults (e.g., bootstrap/files). Migration: if you have custom PHPUnit config, reconcile it with the new defaults as needed.

- **Add Pest support and configure PHPStan memory limit** (`d5af994`)
  Adds Pest testing support and introduces PHPStan memory limit configuration. Why it matters: supports projects that prefer Pest while ensuring PHPStan has enough memory for analysis. User impact: improved test tooling flexibility and more stable static analysis runs in constrained CI environments. Compatibility/migration: if you rely on PHPUnit-only workflows, you may need to update CI scripts to use Pest (or keep PHPUnit as applicable).

- **Add release:create workflow with versionable class inspection** (`62d6f9a`)
  Adds a `release:create` workflow that includes versionable class inspection. This matters for ensuring the release tooling understands what can be versioned and updated. User impact: improved automation coverage for release creation. Compatibility: workflow addition only. Migration: none for runtime, but CI/release automation might now perform additional inspection steps.

- **Add tests.yml GitHub Actions workflow for cross-platform automation** (`bb87379`)
  Introduces a GitHub Actions workflow `tests.yml` to run the test suite across `ubuntu-latest` and `windows-latest`, installing PHP 8.5 (with `fileinfo`), dependencies via Composer, and executing tests via `composer exec pest`. User impact: improved cross-platform validation; PRs can now fail due to platform differences that previously went unnoticed. Compatibility: primarily CI behavior. Migration: ensure tests pass on both Ubuntu and Windows.

- **Add maintainer ASCII banner, init workflow, and tests; update docs/menu** (`0f3f3d8`)
  Adds the maintainer ASCII banner, an `init` workflow, and supporting tests, plus updates to documentation and workflow/menu items. Why it matters: improves onboarding (init command/workflow) and clarifies available tooling. User impact: new initialization and improved UX visuals; docs and workflow navigation changes. Compatibility: new CLI capabilities; no breaking runtime changes implied. Migration: none.

- **Add Rector, Pint, PHPStan, and testing dependencies** (`84c9f80`)
  Adds dependencies for code formatting and quality tooling: Rector, Pint, PHPStan, and related testing components. Why it matters: ensures consistent enforcement of standards and more reliable static analysis. User impact: contributors/CI may now enforce additional checks. Compatibility: tooling dependencies only. Migration: run `composer install`; ensure your development environment supports the new tooling.

### Maintenance

- **Prepare 1.0.0-beta.2 release** (`b54f95b`)
  Runs release preparation work for the 1.0.0-beta.2 development cycle. This is internal workflow/release bookkeeping and is not intended to change user-facing functionality. User impact is indirect (enables the release artifacts to be produced). No migration is expected.

- **Prepare 1.0.0-beta.1 release** (`865040c`)
  Performs internal release preparation for the 1.0.0-beta.1 cycle. This typically involves release workflow state and artifact readiness rather than code behavior changes. User impact is indirect (enables the beta release). No migration is expected.

- **Rename application executable to maintainer and update config/tests/docs** (`08be173`)
  Renames the application executable to `maintainer`, updates `box.json` configuration, and adjusts related tests and documentation. Why it matters: correct binary naming ensures the documented command works and reduces confusion for users. User impact: command name changes. Compatibility: existing instructions using the previous executable name may break. Migration: update your usage from the old executable to `maintainer` (and any automation scripts referencing the old name).

- **Update README badges for consistency and clarity** (`206e8ae`)
  Adjusts README badges to be more consistent and clearer. This is documentation-only work that improves presentation. User impact: none for runtime. Migration: none.

- **Add AI tools and configuration support** (`abd0956`)
  Adds AI-related tools and configuration support needed by the AI-assisted release/versioning features. Why it matters: without configuration support, AI features cannot be enabled reliably. User impact: enables AI functionality in workflows that depend on it. Compatibility: may require environment variables/credentials for AI providers if you use AI modes. Migration: configure AI provider settings as required by the new AI tooling.

- **Initial commit for Artisan Toolbox Maintainer application** (`72735e4`)
  Introduces the initial version of the Artisan Toolbox Maintainer application. This is the foundational baseline for subsequent features. User impact: provides the starting CLI/tooling skeleton. Compatibility: sets the initial structure. Migration: none.

- **Add `quality` workflow to run Pint, Rector, and PHPStan with project-specific configurations:** (`1203720`)
  Includes the changes introduced by commit 1203720: Add `quality` workflow to run Pint, Rector, and PHPStan with project-specific configurations:.

## [1.0.0-beta.2] - 2026-08-17

### Features

- **Display version in maintainer banner** (`ad29f27`)
  Enhances the maintainer ASCII banner rendering to append the running executable version (`Maintainer::VERSION`) to the final banner line. Why it matters: makes it easier for operators to confirm which version of the maintainer/tooling is running directly from CLI output. User impact: banner text changes; automated checks/tests that assert exact banner output may need updates. Compatibility: output format is modified but no public API signatures changed.

- **Bound AI release diff analysis with chunking and summaries** (`f751e3a`)
  Introduces bounded AI analysis for release diffs by chunking the diff and generating per-fragment summaries via a new structured-output agent. This prevents context-window failures and enforces a controlled summarization size. User impact: release note/changelog generation becomes more stable for large diffs and avoids truncation-induced analysis errors. Compatibility: the content/wording of AI-generated summaries may change because analysis is now fragment-based and bounded. Migration: none for end users; maintainers should expect slightly different AI-generated release artifacts for large releases due to the new chunking strategy.

- **Generate HTML or Markdown version badges in README** (`4f6de16`)
  Adds functionality for generating version badges for the README, supporting both HTML and Markdown badge markup. This updates badge management so the README can reflect the current version consistently. User impact: README displays updated version badges according to the configured/managed badge format. Compatibility: badge rendering/placement may change. Migration: maintainers should ensure their badge markers/management workflow aligns with the new generated badge markup approach.

### Fixes

- **Reconcile AI release changelog hashes with git commits** (`4498dcc`)
  Updates the release-changelog generation flow to ensure AI-produced changelog entries are traceable to the authoritative set of git commit hashes. The changelog generator no longer accepts invalid or invented hashes from AI output; instead it validates that each returned entry’s `hash` matches one of the exact abbreviated hashes from the supplied commit list. Any commit hash not represented by the AI output now receives an appended fallback changelog entry derived from the git commit subject, ensuring full coverage. User impact: changelogs become reliable and reproducible (no missing/incorrect entries), and every entry can be mapped back to a real commit. Compatibility: this can change the number/content of changelog entries compared to earlier behavior when AI output was less strictly validated. Migration: none required for end users; maintainers should be aware that workflow-related/generated release-prep changes without supplied commit hashes are intentionally omitted from changelog output.

- **Fetch missing GitHub release tags from origin** (`9d5675a`)
  Improves the release/create workflow robustness by fetching missing GitHub release tags from `origin` into the local clone when needed. It verifies that the selected tag resolves to a commit, preventing failures such as “bad revision” in shallow clones or clones without tags. User impact: release creation is less likely to fail due to missing tag history. Compatibility: no code API change, but it alters runtime behavior of the release command in environments where tags are not present locally. Migration: none for users; maintainers may notice releases succeed in previously failing tagless/shallow scenarios.

- **Prevent README badge updates inside code fences** (`9a53012`)
  Fixes README badge update logic to avoid modifying badge examples when they appear inside fenced code blocks. Why it matters: prevents accidental corruption of documentation/code samples and ensures only the intended managed badge regions are updated. User impact: README remains accurate and example code is preserved. Compatibility: changes only affect documentation update behavior during badge management; no runtime application behavior is altered. Migration: none.

## [Unreleased]

### Features

- **Display the running version beside the Maintainer terminal banner**
  Appends `Maintainer::VERSION` to the final line of the interactive ASCII banner so users can immediately identify which executable version is running. Because the banner reads the version constant directly, release builds automatically display the newly selected version without requiring a second manual update.

### Fixes

- **Reconcile AI changelog output against actual Git commits**
  Treats `git log` as the authoritative changelog hash list instead of aborting when the model returns an empty or invented hash. The agent is instructed to create exactly one entry per supplied commit and ignore temporary release-preparation changes without commits. Invalid hash entries are discarded, while every real commit omitted by the model receives a deterministic entry derived from its Conventional Commit type and subject. This preserves complete, traceable changelogs and prevents a malformed structured response from rolling back an otherwise valid release.

- **Fetch GitHub release tags that are absent from the local clone**
  Resolves the latest online release tag locally before version recommendation, lifecycle callbacks, release-content generation, or HTML diff review. When the tag is missing, Maintainer fetches that exact tag from `origin` and verifies that it resolves to a commit. This prevents `fatal: bad revision` failures in shallow or `--no-tags` clones while avoiding unnecessary network access when the release tag already exists locally.

- **Roll back interrupted releases when SIGTERM is received**
  Registers `release:create` as a Symfony signal-aware command on platforms with `pcntl`, arms the existing worktree rollback after the starting `HEAD` is captured, and restores prepared release changes before exiting with status 143. The shared rollback state prevents duplicate restoration when signal handling intersects the normal exception path. Interruptions after a successful push report that automatic rollback was skipped because local restoration cannot safely reverse remote state. Platforms without signal support, including Windows configurations without `pcntl`, continue without registering unsupported handlers.

- **Bound AI release analysis to prevent model context-window failures**
  Replaces repeated full-diff prompts with a bounded map-and-consolidate workflow. Maintainer now splits release diffs into source-oriented fragments of no more than 24,000 characters, processes no more than 16 fragments, omits generated artifacts and dependency-heavy files from prompt bodies, and limits fragment summaries and commit context before downstream generation. Release type recommendations are consolidated across fragments, with any backwards-compatible public feature promoting the suggested increment to minor. Changelog generation consumes the consolidated summaries, while GitHub release notes are generated from the validated changelog entries rather than receiving the complete diff again. Stage-specific failures now identify whether analysis, changelog generation, release-note generation, Git operations, or GitHub publication failed, while preserving the existing pre-push rollback behavior.

### Tests

- **Cover bounded fragmentation, omitted artifacts, consolidated SemVer recommendations, and analysis failures**
  Adds regression coverage for maximum fragment sizes and counts, generated and lockfile omission, structured summary reuse, minor selection across mixed patch/minor fragments, release-note generation from changelog context, actionable stage-specific errors, and worktree rollback after analysis failure.

## [1.0.0-beta.1] - 2026-08-17

### Features

- **Initial release of Maintainer 1.0.0-beta.1 with quality and release workflows** (`72735e4`)
  Introduces the Maintainer console application (Laravel Zero based) as a new project and sets the package version to 1.0.0-beta.1.

Key user-facing capabilities added:
- Interactive workflow menu via `maintainer` with options for:
  - `commit`: stage selected changes and create a Git commit message (manual or AI-generated).
  - `quality`: run Pint, Rector, PHPStan, and Pest using project-local configs, with an interactive prompt to create missing configs when running interactively.
  - `release:create`: create GitHub releases end-to-end (version selection, generate release notes/changelog, update README badge, commit release files, push, and publish via `gh`).
  - `init`: generate `maintainer.json` and `maintainer_secrets.json`.
  - `diff:html`: generate an HTML Git diff (optionally between references) and open it in the default browser.

Important underlying behavior and compatibility constraints:
- Requires an interactive terminal for interactive workflows (`maintainer`, `commit`, `release:create`).
- Quality tooling always executes binaries installed in the consuming project (`vendor/bin/*`) and explicitly passes the project configuration file.
- AI generation is supported for commit messages and release content, driven by `maintainer.json` + protected credentials in `maintainer_secrets.json`.
- Release versioning enforces SemVer 2.0.0 rules (MAJOR.MINOR.PATCH with optional `-alpha.N` / `-beta.N`) and restricts release creation to major branches matching `0.x`, `1.x`, etc.

User impact:
- Enables centralized, consistent maintenance/release operations across repositories, reducing custom scripting.
- Provides AI-assisted generation for commit messages and GitHub release artifacts (with structured validation to avoid malformed outputs).

Migration notes / requirements for consumers:
- Install the package as a dev dependency.
- Configure the consuming repository by running `maintainer init` to create `maintainer.json` and `maintainer_secrets.json`.
- For release workflows, implement a production PSR-4 class in the repo that implements `ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable` and optionally lifecycle/README badge marker interfaces.
- Ensure the repo has a release major branch (e.g., `1.x`) and the repo has access to GitHub CLI (`gh`).

- **AI-powered release versioning, release notes, and changelog generation with structured validation** (`a65f1d1`)
  Adds AI agents and generators that produce GitHub release artifacts from the selected version and a computed change set (commit history + Git diff).

What was added:
- AI agents:
  - `CommitMessageAgent` for Conventional Commit messages.
  - `ReleaseNotesAgent` for GitHub release notes (title + Markdown body).
  - `ReleaseVersionAgent` to recommend the next stable increment (`patch` or `minor`) with a justification.
  - `ReleaseChangelogAgent` to build a Conventional Commit-style changelog entry list with strict typing.
- Generators:
  - `LaravelAiCommitMessageGenerator`
  - `LaravelAiReleaseNotesGenerator`
  - `LaravelAiReleaseChangelogGenerator`
  - `LaravelAiReleaseVersionRecommender`
- Provider wiring:
  - `ConfiguredAiProvider` resolves the configured Laravel AI provider for each purpose from `maintainer.json`, loads credentials from `maintainer_secrets.json`, merges them into Laravel AI config, and ensures the provider supports text generation.

Why it matters:
- Release workflows can now be driven by AI while still remaining deterministic and safe: outputs are validated via structured agent responses and strict runtime checks.

User impact:
- `release:create` can automatically generate:
  - release notes (Markdown)
  - CHANGELOG.md entries (grouped by Conventional Commit type)
  - optionally an AI-based default for the next stable version increment
- Commit creation can generate Conventional Commit messages via AI.

Compatibility / migration:
- Requires installing and configuring Laravel AI credentials for the selected providers.
- AI provider names and purposes are configured in `maintainer.json` (`ai.providers.*`).
- Protected credentials must exist in `maintainer_secrets.json` (created by `maintainer init`).

- **Release versioning supports zero-major SemVer branches and enforces strict semantic/versionable rules** (`8e8c090`)
  Implements release version selection and lifecycle rules including support for SemVer’s initial-development lifecycle on the `0.x` branch.

Key behaviors added:
- `ReleaseVersionOptions` defines available version transitions for stable, alpha, and beta flows.
- `SemanticVersion` and parsing/validation enforce allowed SemVer formats:
  - `MAJOR.MINOR.PATCH`
  - optional prerelease only as `-alpha.N` or `-beta.N`
  - no leading zeros, no build metadata, no release candidates.
- `ReleaseVersionSelector` provides interactive selection of the computed version options.
- `CreateReleaseCommand`:
  - determines `major` from the current Git branch (`0.x`, `1.x`, etc.)
  - enforces a clean working tree before proceeding
  - discovers a “versionable” class directly in the production PSR-4 namespaces and validates interface/constant constraints
  - runs optional `BeforeVersioning` and `AfterVersioning` lifecycle callbacks with the same `$current` → `$next` versions.

Why it matters:
- Ensures release automation remains consistent with SemVer expectations, including `0.x` behavior.
- Prevents invalid releases by validating the version format and limiting release execution context.

User impact:
- Maintainers can now reliably create alpha/beta/stable releases on both `0.x` and other major branches.

Migration notes:
- Consumers must use supported semantic version formats in their version constants (`VERSION`).
- Release must be run from a release major branch (e.g., `1.x`, `0.x`). Detached HEAD and non-matching branches fail.

- **Add HTML Git diff generation and browser viewing workflow** (`6712dda`)
  Introduces an HTML diff workflow to generate an interactive static HTML report and open it in the default browser.

What was added:
- `diff:html` command (`CreateHtmlDiffCommand`) to:
  - generate HTML diffs between `base` and `target` Git references or between a reference and the working tree
  - optionally control output format using `git.diff.output_format` (`line_by_line` default or `side_by_side`)
  - write HTML output to a specified path (`--output`) or to a temp directory
  - open the output in a browser unless `--no-open` is provided
- `HtmlDiffGenerator` (`GitDiffGenerator`) creates the diff via `git diff`.
- `HtmlDiffRenderer` embeds pinned diff2html assets (version 3.4.56) loaded from JSDelivr and safely renders title + diff.
- `BrowserLauncher` opens the file using OS-appropriate mechanisms.

User impact:
- Maintainers can review diffs visually before selecting files for commits or before proceeding with release creation.

Compatibility / migration:
- When running in CI/non-interactive mode, diff generation does not rely on browser opening; use `--no-open` or ensure the command is run with appropriate flags.

- **Add cross-platform GitHub Actions workflow for running Pest tests with PHP 8.5** (`bb87379`)
  Adds a GitHub Actions workflow `tests.yml` that executes the project test suite.

Key details:
- Runs on both `ubuntu-latest` and `windows-latest`.
- Sets up PHP 8.5 with the `fileinfo` extension.
- Installs dependencies via `composer install`.
- Runs tests via `composer exec pest`.

User impact:
- Ensures consistent automated testing across major OS environments and PHP 8.5.

Compatibility / migration:
- Requires no consumer migration; intended for repository CI.

- **Test infrastructure: centralize temporary directory deletion helper** (`071c465`)
  Adds/centralizes a helper used by tests to delete temporary directories safely.

Why it matters:
- Improves test robustness by ensuring temporary filesystem artifacts are cleaned up reliably across platforms, reducing flakiness.

User impact:
- Indirect: improves CI/test reliability for this repository.

- **Add default PHPUnit configuration for Laravel package projects** (`4c4c7d7`)
  Introduces `resources/laravel-package/phpunit.xml` for Laravel package-style projects.

Functional impact:
- Provides an installable Pest/quality workflow template when the consuming project is detected as a Laravel package.

User impact:
- When running `quality` interactively, the tool can create the appropriate PHPUnit configuration for Pest execution depending on project type.

Compatibility / migration:
- No direct migration; only affects how templates are generated for consuming projects during interactive quality setup.

- **Pass current and next versions to versioning callbacks** (`6e83eb7`)
  Updates the release lifecycle so `BeforeVersioning` and `AfterVersioning` callbacks receive both the current and selected version strings.

Why it matters:
- Versioning callbacks can now generate artifacts that depend on both states (e.g., embedding the next version into built assets).

User impact:
- Projects implementing the Maintainer contracts get more context and can implement correct multi-version workflows.

Compatibility / migration:
- Consumers implementing `beforeVersioning($current, $next)` and `afterVersioning($current, $next)` should expect both arguments to be passed consistently by `release:create`.

- **Harden release/version configuration and update packaged dependency set** (`dc084ce`)
  Refactors internal configuration and tests for robustness/simplicity and updates bundled configuration/dependency sets.

Specific changes shown in diff summary:
- Refactors `MaintainerConfiguration` and `ComposerManifestTest` for improved robustness and simplicity.
- Removes unused paths (`public`, `resources`, `routes`) from `rector.php` and `phpstan.neon` template used for analysis.
- Updates `composer.lock` by adding additional dependencies (e.g., CORS, URI template support, SQL parser, Larastan, etc.) for enhanced functionality.

User impact:
- Indirect: improves reliability of the repository toolchain (quality analysis and packaging).

Compatibility / migration:
- No consumer migration; affects Maintainer internals and repository analysis configuration.

### Fixes

- **Reject non-interactive execution for maintainer command with clearer guidance** (`fe78a0c`)
  Improves UX and safety by rejecting non-interactive execution of the `maintainer` command.

What changed:
- Non-interactive mode now fails with a clearer explanation and directs users to run `release:create` or `init` directly for non-interactive setup workflows.
- Adds/updates tests and documentation to reflect expected behavior.

User impact:
- Prevents commands from hanging or producing unclear output in CI-like environments.

Compatibility / migration:
- Users invoking `maintainer` without an interactive terminal must switch to the specific subcommands (`release:create` or `init`).

### Build

- **Add Pest support and PHPStan memory-limit configuration for quality workflow** (`d5af994`)
  Adds Pest-based test execution and introduces PHPStan memory-limit handling as part of the quality workflow.

Key behaviors:
- Repository is configured to use Pest as the test runner.
- `RunQualityCommand` validates `quality.phpstan.memory_limit` format and passes it as an explicit `--memory-limit` argument to PHPStan.
- Interactive mode can create missing quality configuration templates; non-interactive mode fails fast when configuration files are missing.

Why it matters:
- Memory-limit control prevents out-of-memory failures and supports known analysis workloads.
- Passing configuration explicitly reduces environment-dependent analysis differences.

User impact:
- `maintainer quality` now provides deterministic PHPStan behavior aligned with consuming-project configuration.

Compatibility / migration:
- Consumers can set `quality.phpstan.memory_limit` in `maintainer.json` (default is 2G). Invalid values fail the workflow with an actionable error.
