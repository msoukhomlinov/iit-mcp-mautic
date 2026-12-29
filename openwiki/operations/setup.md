---
type: operations
title: Setup and configuration
description: Installing the bundle, the mautic:mcp:setup console command (key generation, redirect hosts, --check), the operator parameters it reports, and the SetupStatus report shared with the mautic_setup_status tool.
tags: [setup, oauth, operations, cli, configuration]
verified:
  - by: openwiki/0.11.0
    at: 2026-12-29T17:23:39.794Z
sources:
  - id: openwiki-source-333dc11753c2e2523ef6a7fd
    resource: repo://Command/SetupCommand.php
  - id: openwiki-source-b0ee022fd73f8d5b24347cb4
    resource: repo://Config/config.php
  - id: openwiki-source-c440d03c72892ab931dc4ae2
    resource: repo://Controller/McpController.php
  - id: openwiki-source-23775c3de52f3ab95a13cb8b
    resource: repo://README.md
  - id: openwiki-source-ebf7ea8a3de0c62b2477868b
    resource: repo://Service/McpServerFactory.php
  - id: openwiki-source-5494b20fde06faa563875779
    resource: repo://Service/SetupStatus.php
  - id: openwiki-source-cb836bb9f3f73255863f8cd5
    resource: repo://tests/functional/setup.sh
  - id: openwiki-source-d4d4c93f00a08dddbb372734
    resource: repo://Tools/SetupTools.php
generated: { by: "openwiki/0.9.0", at: "2026-12-29T17:23:39.794Z" }
---

# Setup and configuration

## Installing the bundle

Needs **Mautic 7.2+** (Composer install) with **PHP 8.4+**, served over **https**, and cron running as for any Mautic.

```bash
composer config repositories.intellectit-mcp vcs https://github.com/msoukhomlinov/iit-mcp-mautic
composer require intellectit/mautic-mcp-bundle:dev-main
php bin/console mautic:plugins:reload

php bin/console mautic:mcp:setup
php bin/console cache:clear
php bin/console mautic:mcp:setup --check
```

Then add `https://<your-mautic>/mcp` as a custom connector in Claude or ChatGPT and sign in with a Mautic user. The server is read-only until more tiers are enabled. The reverse proxy must let `/mcp`, `/.well-known/*` and `/oauth2/*` through and forward the `Authorization` header; the Mautic Site URL must be the public https address (the token audience and OAuth issuer derive from it). Mautic's own "API enabled" setting is **not** needed, which `tests/functional/setup.sh` proves.

Setting the OAuth keys by hand or from the environment (`MAUTIC_OAUTH_PRIVATE_KEY`, `MAUTIC_OAUTH_ENCRYPTION_KEY`) also works; they belong to the kopexa OAuth bundle, see [kopexa/mautic-oauth-bundle](https://github.com/kopexa-grc/mautic-oauth-bundle).

The Node service in `standalone/` is a separate deployment with its own configuration and is not covered here: see [../integrations/standalone-rest-bridge.md](../integrations/standalone-rest-bridge.md).

## `mautic:mcp:setup`

Options:

| Option | Effect |
|---|---|
| `--force` | Replace existing keys (signs every client out) |
| `--redirect-host=<host>` | Add a host clients may redirect to; repeatable |
| `--check` | Report only, change nothing |

Without `--check` the command:

1. Generates a 3072-bit RSA private key when `kopexa_oauth_private_key` is empty (or with `--force`); fails with an error if OpenSSL cannot create one.
2. Generates a 64-hex-character encryption key (32 random bytes) for `kopexa_oauth_encryption_key` when empty (or with `--force`).
3. Merges each `--redirect-host` (lower-cased, trimmed, de-duplicated) into `kopexa_oauth_redirect_hosts`, preserving existing hosts.
4. If anything changed, writes it to Mautic's local configuration file and **returns immediately** after telling the operator to run `cache:clear` and then `--check`, because the running process still holds the old values. If nothing changed it says keys are already set and falls through to the report.

```mermaid
flowchart TD
    A["mautic:mcp:setup"] --> B{"--check given"}
    B -->|yes| R["SetupStatus::report()"]
    B -->|no| C{"Key or encryption key empty, or --force"}
    C -->|yes| D["Generate RSA and encryption keys"]
    C -->|no| E{"--redirect-host given"}
    D --> E
    E -->|yes| F["Merge hosts into kopexa_oauth_redirect_hosts"]
    E -->|no| G{"Any change"}
    F --> G
    G -->|yes| H["writeLocal: config/local.php, mode 0640"]
    H --> I["Print changed parameters and next steps, then exit success"]
    G -->|no| J["Keys already set, nothing changed"]
    J --> R
    R --> K["Exit failure if any check failed"]
```

The command prints the changed parameter names but never their values, and the report never carries key material.

The parameter names are those of the kopexa OAuth bundle, which owns the authorization server; this bundle only provisions them. Until they are set, `McpServerFactory::isConfigured()` returns false and `McpController` answers both `/mcp` and the resource-metadata routes with HTTP 503.

### How `config/local.php` is written

The existing file is included, the changed parameters are merged over it, and the result is written as `$parameters = var_export(...)`. The write is atomic where possible: a temp file next to the original, mode `0640` (it holds the keys, never world-readable), same owner and group as the original, then renamed over it. If the config directory is not writable the command writes in place with an exclusive lock and mode `0640`. OPcache for the file is invalidated afterwards. Failure throws a `RuntimeException`.

### Output and exit code

Each check prints as `STATUS check detail -> fix`. The exit code is success unless any check has status `fail`; `warn` and `info` do not fail the command.

## Checks reported (`SetupStatus`)

| Check | fail | warn | ok / info |
|---|---|---|---|
| `site_url` | empty | not https and host not `localhost`/`127.0.0.1` | the URL |
| `oauth signing key` | empty, or not a valid RSA key | RSA key under 2048 bits | bits reported |
| `oauth encryption key` | empty | shorter than 32 characters | set |
| `oauth redirect hosts` | none configured | - | list of hosts |
| `operator tiers` | - | - | info: on/off for write, live campaign edits, send, segment send, destructive; caller mode; hidden groups |
| `cron` | - | newest rebuild of a published dynamic segment is over a day old | info if no dynamic segment was ever rebuilt or the query fails |

Secrets are never returned, only whether they are usable. The report also carries `endpoint` (`<site_url>/mcp`) and an overall `ok` flag that is false iff any check failed.

## Operator parameters

All bundle parameters are declared with defaults in `Config/config.php` and are overridden per install in `config/local.php`; the full table with defaults and scope mapping lives in [../architecture/capability-gating.md](../architecture/capability-gating.md). The setup command reads only the three kopexa parameters below; the `intellectit_mcp_*` values are what the `operator tiers` check echoes.

| Parameter | Default | Read by |
|---|---|---|
| `kopexa_oauth_private_key` | empty | `SetupCommand` (generate), `SetupStatus` (validate RSA, >= 2048 bits), the kopexa bundle |
| `kopexa_oauth_encryption_key` | empty | `SetupCommand` (generate), `SetupStatus` (length >= 32), the kopexa bundle |
| `kopexa_oauth_redirect_hosts` | empty | `SetupCommand` (merge), `SetupStatus` (must be non-empty) |
| `intellectit_mcp_allow_write` | `false` | tool registration; echoed by the status report |
| `intellectit_mcp_live_campaign_edits` | `false` | campaign and point-trigger edit tools; echoed by the report |
| `intellectit_mcp_allow_send` | `false` | send tools; echoed by the report |
| `intellectit_mcp_allow_segment_send` | `false` | whole-segment sends; echoed by the report |
| `intellectit_mcp_allow_destructive` | `false` | delete and merge tools; echoed by the report |
| `intellectit_mcp_caller_mode` | `attended` | instructions and human prompts; echoed by the report |
| `intellectit_mcp_hidden_groups` | `[]` | hidden tool groups (`points`, `stages`, `projects`, `companies`), parsed by `McpServerFactory::parseHiddenGroups` and echoed by the report |

## `mautic_setup_status` tool

`SetupTools::getSetupStatus` is always registered (it is not in a gated list, see [../architecture/capability-gating.md](../architecture/capability-gating.md)) and needs only the read scope, but throws an error ("Permission denied: only Mautic administrators may check the server setup.") unless the token's Mautic user is an administrator (`isAdmin()`). That message matches none of the `McpError` permission patterns, so its code is inferred as `INVALID_INPUT` and the refusal is not audited. It returns the same report and changes nothing. Its tests live in `tests/functional/setup.sh` (see [testing-and-release.md](testing-and-release.md)): they check that a fresh `--check` fails and names the missing key, that `config/local.php` ends up mode `0640` with a valid key and the added host, that a second run without `--force` leaves the file unchanged, and that the tool works for an administrator with Mautic's API setting off and never leaks key material.

The request path that these keys feed is described in [../architecture/server-and-request-flow.md](../architecture/server-and-request-flow.md).
