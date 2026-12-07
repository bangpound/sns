# Agent Instructions

This is the single source of agent instructions for this repository. `CLAUDE.md` only points here — edit this file, not that one.

## Commands

Requires PHP >= 8.3.

```bash
composer install                                   # Install dependencies
vendor/bin/phpunit                                 # Run all tests
vendor/bin/phpunit tests/Webhook/RequestParserTest.php                 # One file
vendor/bin/phpunit --filter testMethodName tests/Webhook/RequestParserTest.php  # One method
vendor/bin/phpstan analyse                         # Static analysis (level 8)
vendor/bin/php-cs-fixer fix                        # Apply code style (@Symfony)
```

PHPUnit is configured strictly (`phpunit.xml`): `requireCoverageMetadata=true`, `failOnRisky=true`, `failOnWarning=true`. Every test class needs a `#[CoversClass]` (or equivalent) attribute or the suite fails.

PHPStan runs at level 8 with no baseline: fix errors rather than suppressing them. PHP-CS-Fixer enforces `@Symfony` plus `void_return` and `declare_strict_types` (every file starts with `declare(strict_types=1);`). PHP-CS-Fixer supports PHP syntax only up to 8.5, so run it under PHP 8.3, 8.4 or 8.5.

CI (`.github/workflows/ci.yml`) runs three parallel jobs: tests on PHP 8.3, 8.4 and 8.5 with lowest and highest dependencies; lint (`composer validate`, `composer audit`, PHPStan, PHP-CS-Fixer); and coverage. Coverage goes to the job summary and a sticky PR comment.

## Development Process

**TDD is mandatory.** Every feature or bug fix follows red → green → refactor:
1. Write a failing test first and confirm it fails for the right reason.
2. Write the minimal source code to make it pass.
3. Refactor with the suite green.

Because coverage metadata is enforced, a new class starts with its test class carrying `#[CoversClass]`.

**Never commit directly to `main`.** All changes — features, fixes, refactors — go through a branch and pull request.

## Architecture

A library integrating AWS SNS webhooks with Symfony's Webhook and RemoteEvent components (namespace `Bangpound\Sns\`, PSR-4 from `src/`). Request flow:

1. **`RequestMatcher/SnsHeaderRequestMatcher`** — header pre-filter (`x-amz-sns-*`); not authentication. `RequestParser` also requires `POST` and a JSON body.
2. **`Webhook/RequestParser`** — parses the raw body once into a `Message`, rejects non-string signed fields, validates the AWS signature (certificates fetched via `CertificateClient`), then, still before conversion, enforces the required `TopicArn` allowlist (`$topicArns`, autowired from the `bangpound_sns.topic_arns` parameter; full-match regexes, empty list rejects all, `['.*']` allows all), optionally `SignatureVersion` 2 (`$requireSignatureVersion2`) and a max `Timestamp` age (`$maxAgeSeconds`, optional PSR-20 `$clock`; symmetric, off when null), and finally converts exactly the verified data with `PayloadConverter` (an unknown `Type` there is also rejected). Any failure is a `RejectWebhookException` (406). The webhook `secret` is unused.
3. **`RemoteEvent/PayloadConverter`** — maps the SNS `Type` field to one of three `RemoteEvent` subclasses: `Notification`, `SubscriptionConfirmation`, `UnsubscribeConfirmation`. Throws `UnexpectedValueException` for unknown types.
4. **`RemoteEvent/Consumer`** — the `sns` remote event consumer (`#[AsRemoteEventConsumer]`); routes events to handlers through a PSR-11 locator of services tagged `bangpound_sns.handler`, indexed by the tag's `type` attribute. Types without a handler are ignored.

Key design points:

- `Message` extends the AWS SDK `BaseMessage`, overriding `fromJsonString()` and adding `fromSymfonyRequest()`.
- `Aws\Sns\MessageValidator` must be wired with `CertificateClient` as its cert client; autowired bare it silently uses `file_get_contents`. The README has the full wiring example and Security section; keep them in sync with constructors and attributes.
- `CertificateClient` wraps a Symfony HTTP client (no redirects, timeouts) and optionally a `Symfony\Contracts\Cache\CacheInterface` (TTL configurable). It caches only 200 responses containing a PEM certificate and returns `false` on any failure, which is what `Aws\Sns\MessageValidator` expects from its cert client.
- Events expose signed and unsigned fields side by side; docblocks mark which is which (`UnsubscribeURL` and `MessageAttributes` are unsigned).
- Traits `SignedMessage`, `Subscribable`, `Unsubscribable` compose shared fields onto the three event types.
- `SubscriptionConfirmation` has two consumer implementations: `SubscriptionConfirmationApiConsumer` (confirms via the SNS API) and `SubscriptionConfirmationHttpGetConsumer` (HTTP GET on the subscribe URL). `UnsubscribeConfirmationConsumer` handles unsubscribes.

### Test fixtures

`tests/fixtures/sns/` holds PHP files returning arrays of sample SNS payloads for all three message types. `tests/Webhook/RequestParserTest.php` mocks `MessageValidator` (it covers parsing and rejection paths), while `tests/Webhook/RequestParserSignatureTest.php` exercises the real validator with a freshly generated keypair, so signed bodies are verified end to end. Prefer the real validator when behavior depends on the signature.

## Issue tracking

This project uses **bd** (beads) for issue tracking. Run `bd prime` for full workflow context.

> **Architecture in one line:** Issues live in a local Dolt database
> (`.beads/dolt/`); cross-machine sync uses `bd dolt push/pull` (a
> git-compatible protocol), stored under `refs/dolt/data` on your git
> remote — separate from `refs/heads/*` where your code lives.
> `.beads/issues.jsonl` is a passive export, not the wire protocol.
>
> See [sync-concepts](https://github.com/gastownhall/beads/blob/main/docs/core-concepts/sync-concepts.md)
> for the one-screen overview and anti-patterns (don't treat JSONL as the
> source of truth; don't `bd import` during normal operation; don't
> reach for third-party Dolt hosting before trying the default).

## Quick Reference

```bash
bd ready              # Find available work
bd show <id>          # View issue details
bd update <id> --claim  # Claim work atomically
bd close <id>         # Complete work
bd dolt push          # Push beads data to remote
```

## Non-Interactive Shell Commands

**ALWAYS use non-interactive flags** with file operations to avoid hanging on confirmation prompts.

Shell commands like `cp`, `mv`, and `rm` may be aliased to include `-i` (interactive) mode on some systems, causing the agent to hang indefinitely waiting for y/n input.

**Use these forms instead:**
```bash
# Force overwrite without prompting
cp -f source dest           # NOT: cp source dest
mv -f source dest           # NOT: mv source dest
rm -f file                  # NOT: rm file

# For recursive operations
rm -rf directory            # NOT: rm -r directory
cp -rf source dest          # NOT: cp -r source dest
```

**Other commands that may prompt:**
- `scp` - use `-o BatchMode=yes` for non-interactive
- `ssh` - use `-o BatchMode=yes` to fail instead of prompting
- `apt-get` - use `-y` flag
- `brew` - use `HOMEBREW_NO_AUTO_UPDATE=1` env var

<!-- BEGIN BEADS INTEGRATION v:1 profile:minimal hash:46cd31e7 -->
## Beads Issue Tracker

This project uses **bd (beads)** for issue tracking. Run `bd prime` to see full workflow context and commands.

### Quick Reference

```bash
bd ready              # Find available work
bd show <id>          # View issue details
bd update <id> --claim  # Claim work
bd close <id>         # Complete work
```

### Rules

- Use `bd` for ALL task tracking — do NOT use TodoWrite, TaskCreate, or markdown TODO lists
- Run `bd prime` for detailed command reference and session close protocol
- Use `bd remember` for persistent knowledge — do NOT use MEMORY.md files

**Architecture in one line:** issues live in a local Dolt DB; sync uses `refs/dolt/data` on your git remote; `.beads/issues.jsonl` is a passive export. See https://github.com/gastownhall/beads/blob/main/docs/core-concepts/sync-concepts.md for details and anti-patterns.

## Agent Context Profiles

The managed Beads block is task-tracking guidance, not permission to override repository, user, or orchestrator instructions.

- **Conservative (default)**: Use `bd` for task tracking. Do not run git commits, git pushes, or Dolt remote sync unless explicitly asked. At handoff, report changed files, validation, and suggested next commands.
- **Minimal**: Keep tool instruction files as pointers to `bd prime`; use the same conservative git policy unless active instructions say otherwise.
- **Team-maintainer**: Only when the repository explicitly opts in, agents may close beads, run quality gates, commit, and push as part of session close. A current "do not commit" or "do not push" instruction still wins.

## Session Completion

This protocol applies when ending a Beads implementation workflow. It is subordinate to explicit user, repository, and orchestrator instructions.

1. **File issues for remaining work** - Create beads for anything that needs follow-up
2. **Run quality gates** (if code changed) - Tests, linters, builds
3. **Update issue status** - Close finished work, update in-progress items
4. **Handle git/sync by active profile**:
   ```bash
   # Conservative/minimal/default: report status and proposed commands; wait for approval.
   git status

   # Team-maintainer opt-in only, unless current instructions forbid it:
   git pull --rebase
   bd dolt push
   git push
   git status
   ```
5. **Hand off** - Summarize changes, validation, issue status, and any blocked sync/commit/push step

**Critical rules:**
- Explicit user or orchestrator instructions override this Beads block.
- Do not commit or push without clear authority from the active profile or the current user request.
- If a required sync or push is blocked, stop and report the exact command and error.
<!-- END BEADS INTEGRATION -->

<!-- BEGIN BEADS CODEX SETUP: generated by bd setup codex -->
## Beads Issue Tracker

Use Beads (`bd`) for durable task tracking in repositories that include it. Use the `beads` skill at `.agents/skills/beads/SKILL.md` (project install) or `~/.agents/skills/beads/SKILL.md` (global install) for Beads workflow guidance, then use the `bd` CLI for issue operations.

### Quick Reference

```bash
bd ready                # Find available work
bd show <id>            # View issue details
bd update <id> --claim  # Claim work
bd close <id>           # Complete work
bd prime                # Refresh Beads context
```

### Rules

- Use `bd` for all task tracking; do not create markdown TODO lists.
- Run `bd prime` when Beads context is missing or stale. Codex 0.129.0+ can load Beads context automatically through native hooks; use `/hooks` to inspect or toggle them.
- Keep persistent project memory in Beads via `bd remember`; do not create ad hoc memory files.

**Architecture in one line:** issues live in a local Dolt DB; sync uses `refs/dolt/data` on your git remote; `.beads/issues.jsonl` is a passive export. See https://github.com/gastownhall/beads/blob/main/docs/core-concepts/sync-concepts.md for details and anti-patterns.
<!-- END BEADS CODEX SETUP -->
