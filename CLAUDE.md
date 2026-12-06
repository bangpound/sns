# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
# Run all tests
vendor/bin/phpunit

# Run a single test file
vendor/bin/phpunit tests/Webhook/RequestParserTest.php

# Run a single test method
vendor/bin/phpunit --filter testMethodName tests/Webhook/RequestParserTest.php

# Install dependencies
composer install

# Fix code style
vendor/bin/php-cs-fixer fix
```

PHPUnit is configured strictly: `requireCoverageMetadata=true`, `failOnRisky=true`, `failOnWarning=true`. New test classes need coverage attributes.

## Development Process

**TDD is mandatory.** Every new feature or bug fix must follow red-green-refactor:
1. Write a failing test first and confirm it fails for the right reason
2. Write the minimal source code to make it pass
3. Refactor if needed, keeping tests green

Never write production code without a failing test already in place. This project enforces coverage metadata, so every new class needs a corresponding test with `#[CoversClass]` before implementation begins.

**Never commit directly to `main`.** All changes — features, bug fixes, and refactors — must go through a pull request. Create a branch, open a PR, and get it reviewed before merging.

## Architecture

This is a PHP library integrating AWS SNS webhooks with Symfony's Webhook and RemoteEvent components. The flow:

1. **Incoming HTTP request** → `SnsHeaderRequestMatcher` validates required `x-amz-sns-*` headers
2. **`Webhook/RequestParser`** parses the request body into a `Message`, validates the AWS signature via `CertificateClient`, then delegates to `RemoteEvent/PayloadConverter`
3. **`PayloadConverter`** maps SNS `Type` field to one of three `RemoteEvent` subclasses: `Notification`, `SubscriptionConfirmation`, or `UnsubscribeConfirmation`
4. **`RemoteEvent/Consumer`** routes events to registered handlers via a PSR-11 service locator keyed by event name
5. **`Messenger/MessageDecoder`** (optional) routes `Notification` events to Symfony Messenger message factories, matched by topic ARN and subject regex patterns

### Key design points

- `Message` extends the AWS SDK `BaseMessage` and adds `fromJson()` and `fromRequest()` factory methods
- `CertificateClient` wraps a Symfony HTTP client; `FakeCacheHeaderClient`/`FakeCacheHeaderResponse` inject cache headers on certificate responses (AWS SNS certificates don't always return proper cache headers)
- Traits (`SignedMessage`, `Subscribable`, `Unsubscribable`) compose shared fields onto the three event types
- The `SubscriptionConfirmation` event has two consumer implementations: `SubscriptionConfirmationApiConsumer` (calls the subscribe URL via HTTP) and one that handles HTTP GET confirmation

### Test fixtures

`tests/fixtures/sns/` contains PHP files returning arrays with sample SNS payloads for all three message types. Tests use these fixtures directly rather than mocking the AWS validator.


<!-- BEGIN BEADS INTEGRATION v:1 profile:minimal hash:1105d646 -->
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
   git push
   git status
   ```
5. **Hand off** - Summarize changes, validation, issue status, and any blocked sync/commit/push step

**Critical rules:**
- Explicit user or orchestrator instructions override this Beads block.
- Do not commit or push without clear authority from the active profile or the current user request.
- If a required sync or push is blocked, stop and report the exact command and error.
<!-- END BEADS INTEGRATION -->
