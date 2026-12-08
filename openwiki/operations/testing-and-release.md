---
type: operations
title: Testing, CI and release
description: Package check script, functional shell test suites run against a real Mautic 7, the CI workflow triggers and the release-please versioning locations.
tags: [testing, ci, release, versioning]
verified:
  - by: openwiki/0.9.0
    at: 2026-12-08T17:22:49.390Z
sources:
  - id: openwiki-source-164e2da859b5277df81c7d94
    resource: repo://.github/workflows/ci.yml
  - id: openwiki-source-46fa34397e41ebf7491c7359
    resource: repo://.github/workflows/release-please.yml
  - id: openwiki-source-5e59f90a38f5bdf9ed76984b
    resource: repo://.release-please-manifest.json
  - id: openwiki-source-2b6d5f93fd221634433f5489
    resource: repo://bin/check.sh
  - id: openwiki-source-482fa4ca84f42b04ba025fc1
    resource: repo://release-please-config.json
  - id: openwiki-source-c278cb26005830daa0ce36b9
    resource: repo://tests/functional/approval.sh
  - id: openwiki-source-ed9a28575fbdd8f8423c5473
    resource: repo://tests/functional/cors.sh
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
generated: { by: "openwiki/0.9.0", at: "2026-12-08T17:22:49.390Z" }
---

# Testing, CI and release

There are no PHP unit tests in the repository. Verification is a static package check plus end-to-end shell tests that talk to the plugin over HTTP.

## `bin/check.sh`

A static check that needs `php` and `composer`. It:

- runs `php -l` on every PHP file (excluding `vendor`);
- requires `VERSION` to be `x.y.z`;
- fails if `composer.json` contains a `version` key (Packagist takes versions from git tags);
- requires a `CHANGELOG.md` heading for the current version;
- requires the `version` in `Config/config.php` to equal `VERSION`, and every `const VERSION = '...'` in PHP files to contain it;
- runs `composer validate --strict --no-check-lock --no-check-publish`.

## Functional tests

`tests/functional/run.sh` installs a real Mautic 7 (`install_mautic`), configures OAuth, then sets the parameters `intellectit_mcp_allow_write` and `intellectit_mcp_live_campaign_edits` to true (the other tests need writes; gating is covered separately) and `intellectit_mcp_allowed_origins` to two valid origins plus a `*` entry (used to show the wildcard grants nothing; see [server-and-request-flow.md](../architecture/server-and-request-flow.md#transport-middleware-and-token-validation)), starts a server and logs in. It first checks RFC 9728 metadata, that an unauthenticated call returns 401 with a `WWW-Authenticate` header containing `resource_metadata`, and that a forged token is rejected. It then initializes a session, asserts `tools/list` returns a single page (no `nextCursor`), and sources the topic scripts in order; later scripts reuse IDs created by earlier ones.

Order: `cors.sh` (browser preflight and bearer-token checks), `core.sh`, `scenarios.sh`, `contacts.sh`, `crm.sh`, `points.sh`, `stages.sh`, `topics.sh`, `insight.sh`, `send.sh`, `review.sh`, `destructive.sh`, `approval.sh`, `surface.sh`, `verify.sh`, `gating.sh`, and last `stateless.sh` (sessionless protocol requests, kept last so its contact fixture stays out of the session-based assertions). Tests use tokens with different scope sets (read only, contacts-write, campaigns:live, send, destructive) to exercise [scope enforcement](../architecture/capability-gating.md).

Newer suites in detail:

- `cors.sh` first sources nothing but uses `fixtures/McpPreflight.php`, which boots the Mautic kernel and calls `McpController::mcpAction` directly with an OPTIONS request (Mautic 7.2.3 handles OPTIONS outside the kernel). It asserts a 204 preflight with `Access-Control-Allow-Origin` echoing each configured origin, `Vary: Origin`, and allow-methods/allow-headers covering `Authorization`, `Content-Type`, `Mcp-Protocol-Version` and `Mcp-Session-Id`; that an unlisted origin gets no allow-origin header even with the `*` parameter entry; and that an allowed origin still needs a valid bearer token for `tools/call`.
- `approval.sh` (sourced after `destructive.sh`) enables `intellectit_mcp_allow_send`, `intellectit_mcp_allow_segment_send` and `intellectit_mcp_allow_destructive`, then builds local fixtures with `send.sh`'s `mk_email` helper and `send_token`/`dtoken`. It checks the shared approval card under `_meta["intellectit-mautic/approvalPreview"]` on read-preview, send, delete and merge responses: `planHash` matching the tool's `targets_hash`, display redaction (no `@example.com`, no `request_json`), a plain-text fallback mirroring the card, and segment batches whose operations follow delivery order. It also asserts the card set covers exactly the tools advertising `anthropic/requiresUserInteraction`, that refused confirmations (`confirm: true` without approval proof) fail without emitting a card, that previews and refusals leave database records untouched, and that `intellectit_mcp_caller_mode: unattended` keeps the preview without prompting. It ends by restoring the parameter set.
- `stateless.sh` drives the stateless MCP protocol version `2026-07-28`: each request carries its own `_meta` (protocolVersion, clientCapabilities, clientInfo) plus `Mcp-Method`/`Mcp-Name` headers, no handshake or session. It asserts `tools/list` and `mautic_get_contact` succeed with HTTP 200 and no `Mcp-Session-Id` response header, and that a read-only token calling a write tool gets 403 `insufficient_scope` naming `mcp:write` — all sessionless.

The server runs through `fixtures/NullTransport.php`, loaded as the `MCP_TEST_MAILER_FIXTURE` by the router script: an in-process Symfony transport that drops mail (and throws for the synthetic failure address `send-test-transport-failure@example.com`), so no test email is ever delivered.

Two scripts are separate entry points: `setup.sh` covers the [setup command and status tool](setup.md) on a fresh install (it also proves the default CORS policy sends no allow-origin header), and `inspector.sh` is manual only (needs `npx` to download the MCP Inspector CLI). Shared helpers live in `tests/functional/lib.sh`: `install_mautic`, `configure_oauth` (runs `mautic:mcp:setup`), `start_server` (PHP built-in server behind a `mcp-router.php`), `set_params` (merges JSON into `config/local.php` and clears caches), a full PKCE OAuth flow (`oauth_client`, `authorize`, `consent`, `token`, `access_token`), MCP JSON-RPC helpers (`mcp_init`, `mcp_post`, `tool`, `call`, `result`) and direct database helpers (`db`, `db_exec`).

## CI (`.github/workflows/ci.yml`)

CI is a post-release check, not a merge gate. It runs on:

- push of `v*` tags;
- manual dispatch;
- `workflow_call` (the release workflow calls it after creating a release);
- pull requests touching `.github/**`.

Release PRs get no checks, because release-please opens them with the default token, whose events do not trigger workflows. Jobs:

- `check`: runs `bin/check.sh` in a PHP 8.4 container (10 minute timeout).
- `functional`: a matrix of PHP 8.4 and 8.5 against `run.sh` and `setup.sh`, using MariaDB 11.4 and a Mautic created from `mautic/recommended-project:^7.2` with the checkout installed via a path repository (30 minute timeout).

## Releases and version locations

`.github/workflows/release-please.yml` runs only by manual dispatch: it calls `googleapis/release-please-action` with `release-please-config.json` and the manifest `.release-please-manifest.json` (currently `{"." : "0.9.0"}` for the root package), which opens a release PR from the conventional commits on main; merging it tags `v<version>` and creates the GitHub release. Because the tag is pushed with `GITHUB_TOKEN` (which does not trigger workflow events), the same job set then calls `ci.yml` via `workflow_call` with `ref` set to the new tag — the post-release check. The workflow notes that Settings > Actions > General must allow GitHub Actions to create and approve pull requests, or the run fails.

release-please (`release-type: simple`, package `intellectit/mautic-mcp-bundle`) tags `v<version>` without a component name and keeps the version in `VERSION` (currently `0.9.0`), plus generic `x-release-please-version` markers in `Config/config.php` and `Service/McpServerFactory.php` (the `VERSION` constant, see [../architecture/server-and-request-flow.md](../architecture/server-and-request-flow.md)). `bin/check.sh` fails if these drift. Changelog sections: features, bug fixes, performance and documentation are shown; chore, ci, test and refactor are hidden. The config sets `bump-minor-pre-major` to true (breaking changes bump the minor version while pre-1.0) and `bump-patch-for-minor-pre-major` to false.
