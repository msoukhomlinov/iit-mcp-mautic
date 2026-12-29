---
type: operations
title: Testing, CI and release
description: The engagement-report check script, functional shell test suites run against a real Mautic 7, the PHP CI and standalone Node CI workflow triggers, and release-please versioning.
tags: [testing, ci, release, versioning, engagement, standalone]
verified:
  - by: openwiki/0.11.0
    at: 2026-12-29T17:23:39.794Z
sources:
  - id: openwiki-source-164e2da859b5277df81c7d94
    resource: repo://.github/workflows/ci.yml
  - id: openwiki-source-46fa34397e41ebf7491c7359
    resource: repo://.github/workflows/release-please.yml
  - id: openwiki-source-1cefc521a248979b376c76c2
    resource: repo://.github/workflows/standalone.yml
  - id: openwiki-source-5e59f90a38f5bdf9ed76984b
    resource: repo://.release-please-manifest.json
  - id: openwiki-source-2b6d5f93fd221634433f5489
    resource: repo://bin/check.sh
  - id: openwiki-source-482fa4ca84f42b04ba025fc1
    resource: repo://release-please-config.json
  - id: openwiki-source-b1d8a64a957b6d7487311b60
    resource: repo://standalone/package.json
  - id: openwiki-source-75f1debb919d61121122e40d
    resource: repo://standalone/server.js
  - id: openwiki-source-2350d4b0bac9439f80103931
    resource: repo://standalone/server.test.js
  - id: openwiki-source-f07a8023b36efc1106a6efe7
    resource: repo://tests/engagement.php
  - id: openwiki-source-c278cb26005830daa0ce36b9
    resource: repo://tests/functional/approval.sh
  - id: openwiki-source-ed9a28575fbdd8f8423c5473
    resource: repo://tests/functional/cors.sh
  - id: openwiki-source-2463f7b8d987e6c266e83ab4
    resource: repo://tests/functional/engagement.sh
  - id: openwiki-source-3abb0910bc6c3e28d51738f2
    resource: repo://tests/functional/fixtures/McpPreflight.php
  - id: openwiki-source-02f90e45ed63c1f173a3f53d
    resource: repo://tests/functional/fixtures/NullTransport.php
  - id: openwiki-source-276745aa6bd1396b4845efa8
    resource: repo://tests/functional/lib.sh
  - id: openwiki-source-b5cc96a24e4e1972c0672ff6
    resource: repo://tests/functional/run.sh
  - id: openwiki-source-2cb787f648b400dae444db1a
    resource: repo://tests/functional/stateless.sh
generated: { by: "openwiki/0.9.0", at: "2026-12-29T17:23:39.794Z" }
---

# Testing, CI and release

There are no PHP unit tests in the repository. Verification is a static package check, an in-process engagement-report check script, and end-to-end shell tests that talk to the plugin over HTTP.

## `bin/check.sh`

A static check that needs `php` and `composer`. It:

- runs `php -l` on every PHP file (excluding `vendor`);
- requires `VERSION` to be `x.y.z`;
- fails if `composer.json` contains a `version` key (Packagist takes versions from git tags);
- requires a `CHANGELOG.md` heading for the current version;
- requires the `version` in `Config/config.php` to equal `VERSION`, and every `const VERSION = '...'` in PHP files to contain it;
- runs `composer validate --strict --no-check-lock --no-check-publish`.

## Functional tests

`tests/functional/run.sh` first runs `php -d zend.assertions=1 tests/engagement.php` against the installed Mautic directory, then installs a real Mautic 7 (`install_mautic`), configures OAuth, and sets the parameters `intellectit_mcp_allow_write` and `intellectit_mcp_live_campaign_edits` to true (the other tests need writes; gating is covered separately) and `intellectit_mcp_allowed_origins` to two valid origins plus a `*` entry (used to show the wildcard grants nothing; see [server-and-request-flow.md](../architecture/server-and-request-flow.md#transport-middleware-and-token-validation)), starts a server and logs in. It first checks RFC 9728 metadata, that an unauthenticated call returns 401 with a `WWW-Authenticate` header containing `resource_metadata`, and that a forged token is rejected. It then initializes a session, asserts `mautic_report_engagement` is discoverable with `readOnlyHint: true`, and that `tools/list` returns at least 55 tools on a single page (no `nextCursor`), and sources the topic scripts in order; later scripts reuse IDs created by earlier ones.

Order: `cors.sh` (browser preflight and bearer-token checks), `core.sh`, `targets.sh`, `scenarios.sh`, `contacts.sh`, `crm.sh`, `points.sh`, `stages.sh`, `topics.sh`, `insight.sh`, `send.sh`, `review.sh`, `layouts.sh`, `destructive.sh`, `approval.sh`, `surface.sh`, `verify.sh`, `gating.sh`, `stateless.sh` (sessionless protocol requests, kept last so its contact fixture stays out of the session-based assertions), and finally `engagement.sh`. Tests use tokens with different scope sets (read only, contacts-write, campaigns:live, send, destructive) to exercise [scope enforcement](../architecture/capability-gating.md).

Suites in detail:

- `cors.sh` first sources nothing but uses `fixtures/McpPreflight.php`, which boots the Mautic kernel and calls `McpController::mcpAction` directly with an OPTIONS request (Mautic 7.2.3 handles OPTIONS outside the kernel). It asserts a 204 preflight with `Access-Control-Allow-Origin` echoing each configured origin, `Vary: Origin`, and allow-methods/allow-headers covering `Authorization`, `Content-Type`, `Mcp-Protocol-Version` and `Mcp-Session-Id`; that an unlisted origin is rejected with 403 and no allow-origin header even with the `*` parameter entry; that an allowed origin still needs a valid bearer token for `tools/call` (401 with `WWW-Authenticate` plus CORS headers, both without and with a forged token); that an allowed origin with a valid token can call a tool; and that unlisted cross-origin POSTs are rejected with 403 while same-origin POSTs succeed.
- `approval.sh` (sourced after `destructive.sh`) enables `intellectit_mcp_allow_send`, `intellectit_mcp_allow_segment_send` and `intellectit_mcp_allow_destructive`, then builds local fixtures with `send.sh`'s `mk_email` helper and `send_token`/`dtoken`. It checks the shared approval card under `_meta["intellectit-mautic/approvalPreview"]` on read-preview, send, delete and merge responses: `planHash` matching the tool's `targets_hash` (for merge, `structuredContent.merge_hash`), display redaction (no `@example.com`, no `request_json`), approve/decline button labels, and a plain-text fallback mirroring the card. Segment batches list every send with its `mautic_discard_send_deferrals` cleanup in delivery order. It also asserts the card set covers exactly the tools advertising `anthropic/requiresUserInteraction`, that a blocked delete advertises approval (`can_delete == false`) with a card, that refused confirmations (`confirm: true` without approval proof) return `isError` without emitting a card, that previews and refusals leave database records untouched (points, emails, `email_stats`, `message_queue`), and that `intellectit_mcp_caller_mode: unattended` keeps the preview without prompting. It ends by restoring the parameter set.
- `stateless.sh` drives the stateless MCP protocol version `2026-07-28`: each request carries its own `_meta` (protocolVersion, clientCapabilities, clientInfo) plus `Mcp-Method`/`Mcp-Name` headers, no handshake or session. It asserts `tools/list` and `mautic_get_contact` succeed with HTTP 200 and no `Mcp-Session-Id` response header, and that a read-only token calling a write tool gets 403 `insufficient_scope` naming `mcp:write` — all sessionless.

The server runs through `fixtures/NullTransport.php`, loaded as the `MCP_TEST_MAILER_FIXTURE` by the router script: an in-process Symfony transport that drops mail (and throws for the synthetic failure address `send-test-transport-failure@example.com`), so no test email is ever delivered.

Two scripts are separate entry points: `setup.sh` covers the [setup command and status tool](setup.md) on a fresh install (it also proves the default CORS policy sends no allow-origin header), and `inspector.sh` is manual only (needs `npx` to download the MCP Inspector CLI). Shared helpers live in `tests/functional/lib.sh`: `install_mautic`, `configure_oauth` (runs `mautic:mcp:setup`), `start_server` (PHP built-in server behind a `mcp-router.php`), `set_params` (merges JSON into `config/local.php` and clears caches), a full PKCE OAuth flow (`oauth_client`, `authorize`, `consent`, `token`, `access_token`), MCP JSON-RPC helpers (`mcp_init`, `mcp_post`, `tool`, `call`, `result`) and direct database helpers (`db`, `db_exec`). The other fixtures are `McpPreflight.php` (OPTIONS requests at the controller boundary) and `NullTransport.php`.

## Engagement-report tests

`tests/engagement.php` is a database-free check of the [engagement report](../tools/engagement-reporting.md): it builds an in-memory SQLite schema (leads, `email_stats`, `page_hits`, `page_redirects`, campaign events, do-not-contact, form submissions), instantiates the real `Service/EngagementReport` against it, and asserts with `assert()` — enabled by `zend.assertions=1` in `run.sh` — that all groupings (email, mailout, send, contact, company, audience, url, domain, day, week, month, step, send_list, frequency, conversion), cohorts, dimension filters, previous-period comparisons, timezone handling and pagination reconcile correctly. It also asserts that invalid inputs (injection-style dimensions, unknown cohorts, bad dates, over-long limits) throw `ToolCallException`, that operational unsubscribe links are flagged and normalized, and that result sets above the 20000-row cap fail loudly instead of returning partial results.

`tests/functional/engagement.sh` (sourced last by `run.sh`) covers the same report end-to-end against the live Mautic database: it inserts a page redirect and page-hit fixtures tied to the campaign send from `scenarios.sh`, then calls `mautic_report_engagement` for all 15 groupings and checks the reconciled summary (sent, openers, clicks, clickers, CTR, click-to-open), then cross-checks the same mailout's counters against Mautic's REST `sentCount`/`readCount` and the lifetime `mautic_get_email_stats` tool.

## CI (`.github/workflows/ci.yml`)

CI is a post-release check, not a strict merge gate. It runs on:

- every pull request;
- push of `v*` tags;
- manual dispatch;
- `workflow_call` (the release workflow calls it after creating a release, with an optional `ref` input naming the ref to check out).

Release PRs get no checks, because release-please opens them with the default token, whose events do not trigger workflows. Jobs:

- `check`: runs `bin/check.sh` in a PHP 8.4 container (10 minute timeout).
- `functional`: a matrix of PHP 8.4 and 8.5 against `run.sh` and `setup.sh`, using MariaDB 11.4 and a Mautic created from `mautic/recommended-project:^7.2` with the checkout installed via a path repository (30 minute timeout). The plugin is packaged with `git archive HEAD` into `bundle-package` and required by name and `VERSION`; `COMPOSER_NO_SECURITY_BLOCKING=1` is set because Mautic 7.3.0 pins a guzzle version that Composer blocks over published advisories.

## Standalone CI (`.github/workflows/standalone.yml`)

The standalone REST bridge has its own workflow: on pull requests touching `standalone/**` (or the workflow file itself), it runs `npm ci --ignore-scripts` followed by `npm test` (`node --test` over `standalone/server.test.js`) on Node 24 in `ubuntu-24.04`, with a 5 minute timeout and read-only permissions. Node 24 matches the package's `engines` floor (`node: ">=24"`), and because `standalone/` has no lockfile, the install is `npm ci --ignore-scripts` rather than a locked install.

The suite starts each test by booting the real app (`createApp` from `server.js`) against an in-test upstream fake on `127.0.0.1`, and it pins the bridge behavior changed by the recent bridge fixes: the per-request timeout signal (`createApp(base, request, timeout)` with a 200 ms per-request limit under which a seven-request comparison of 80 ms replies still succeeds, while a hung request reports `TIMEOUT` naming the OAuth token step, its advice, and progress); failure classification that names the failing target — `(email 2)`, `contacts page offset 20`, `(OAuth token)` — with kind-specific next steps and, for comparison failures, the progress sentence `No partial rows were returned; N of M emails were read successfully` and no partial rows in `structuredContent`; and the shared `toCount()` count parsing, verified with mixed-string counters (`sentCount: '7'`, `readCount: false`) and a collection `total` arriving as `false`, `''`, `0`, `'2'` or with duplicate IDs. All error results are also asserted not to echo upstream body text or credentials. See [standalone-rest-bridge.md](../integrations/standalone-rest-bridge.md) for what the bridge does and owns the failure-classification detail.

## Releases and version locations

`.github/workflows/release-please.yml` runs only by manual dispatch: it calls `googleapis/release-please-action` with `release-please-config.json` and the manifest `.release-please-manifest.json` (currently `{"." : "0.9.0"}` for the root package), which opens a release PR from the conventional commits on main; merging it tags `v<version>` and creates the GitHub release. Because the tag is pushed with `GITHUB_TOKEN` (which does not trigger workflow events), the same job set then calls `ci.yml` via `workflow_call` with `ref` set to the new tag — the post-release check. The workflow notes that Settings > Actions > General must allow GitHub Actions to create and approve pull requests, or the run fails.

release-please (`release-type: simple`, package `intellectit/mautic-mcp-bundle`) tags `v<version>` without a component name and keeps the version in `VERSION` (currently `0.9.0`), plus generic `x-release-please-version` markers in `Config/config.php` and `Service/McpServerFactory.php` (the `VERSION` constant, see [../architecture/server-and-request-flow.md](../architecture/server-and-request-flow.md)). `bin/check.sh` fails if these drift. Changelog sections: features, bug fixes, performance and documentation are shown; chore, ci, test and refactor are hidden. The config sets `bump-minor-pre-major` to true (breaking changes bump the minor version while pre-1.0) and `bump-patch-for-minor-pre-major` to false.
