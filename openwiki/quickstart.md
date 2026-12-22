---
type: guide
title: Quickstart
description: Orientation for the Mautic MCP plugin and the standalone REST bridge, plus a task-routing map from common questions to the wiki page that owns the answer.
tags: [quickstart, overview, navigation]
verified:
  - by: openwiki/0.11.0
    at: 2026-12-22T18:06:09.183Z
sources:
  - id: openwiki-source-30578edcd2199e7ded316a82
    resource: repo://IntellectItMcpBundle.php
  - id: openwiki-source-23775c3de52f3ab95a13cb8b
    resource: repo://README.md
  - id: openwiki-source-244cca204312d4b1a512ff62
    resource: repo://standalone/README.md
  - id: openwiki-source-75f1debb919d61121122e40d
    resource: repo://standalone/server.js
generated: { by: "openwiki/0.9.0", at: "2026-12-22T18:06:09.183Z" }
---

# Quickstart

This repository ships **two deployment surfaces**, both speaking MCP:

1. **The PHP plugin bundle** — `intellectit/mautic-mcp-bundle`, which requires Mautic 7.2+ with PHP 8.4+ over HTTPS and cron, installed via Composer with `mautic:plugins:reload` and keyed up by `mautic:mcp:setup` (see the [root README](../README.md)). The bundle class `IntellectItMcpBundle` is an empty `PluginBundleBase` subclass; all behavior lives in the plugin. It exposes Mautic as an MCP server over Streamable HTTP at `/mcp`. Tools are grouped into tiers (read, write, contact write, send, destructive, live campaign edits), each gated by operator switches in `config/local.php`, OAuth scopes and the Mautic role of the token's user; the server is read-only until you enable more.
2. **The standalone REST bridge** — a small Node package in [standalone/](../standalone/) (verified against `standalone/server.js` and `standalone/README.md`) that runs independently of the plugin, proxies the Mautic REST API over a stateless Streamable HTTP MCP endpoint, and exposes thirteen read-only tools with per-call credentials and no stored sessions. Use it when you want a read-only bridge without installing the plugin into Mautic.

When the README and `server.js` disagree about the bridge, the code is authoritative. Tool failures are reported as `isError` results whose text reads `CODE: what failed (target). next step` — a fixed error code (`AUTH_REQUIRED`, `TIMEOUT`, `NOT_FOUND`, `INVALID_RESPONSE`, `INTERNAL_ERROR`, and so on), a named target such as `email 12` or `contacts page offset 20`, and next-step guidance. Upstream body text, tokens and credentials are never echoed. Each upstream request gets its own timeout via `createApp`'s optional `timeout` parameter (default 15000 ms); `mautic_compare_email_counters` failures name the failing email and report how many emails were read before it. The full failure-code table and deployment details live on [integrations/standalone-rest-bridge.md](integrations/standalone-rest-bridge.md).

## Where to look

| If you need to... | Read |
|---|---|
| Follow a request from route to tool, understand OAuth validation, sessions, user context, errors and audit | [architecture/server-and-request-flow.md](architecture/server-and-request-flow.md) |
| Know which operator parameters, defaults, scopes and hidden groups control what is registered | [architecture/capability-gating.md](architecture/capability-gating.md) |
| Install the plugin, run `mautic:mcp:setup`, generate keys, set redirect hosts or check the setup status | [operations/setup.md](operations/setup.md); the upstream install and operator-settings tables are in the [root README](../README.md) |
| Run the tests, understand CI or release versioning | [operations/testing-and-release.md](operations/testing-and-release.md) |
| Understand read tools, contact/company upserts, segments and Do Not Contact handling | [tools/contacts-segments-companies.md](tools/contacts-segments-companies.md) |
| Work on email and campaign drafts or campaign flow editing and live-effect guards | [tools/campaign-flows.md](tools/campaign-flows.md) |
| Change how real emails are previewed, confirmed, capped and audited, or the test email | [tools/email-sending.md](tools/email-sending.md) |
| Change delete or merge confirmation, or the brand email layouts from theme block libraries | [tools/destructive-operations.md](tools/destructive-operations.md) |
| Change point groups, actions, triggers, contact points, stages or projects | [tools/scoring-stages-projects.md](tools/scoring-stages-projects.md) |
| Produce engagement reports, lifetime email stats or click attribution | [tools/engagement-reporting.md](tools/engagement-reporting.md) |
| Deploy or operate the independent read-only Node REST MCP service, or change its failure classification, per-request timeouts or credential handling | [integrations/standalone-rest-bridge.md](integrations/standalone-rest-bridge.md) |

## Reading order for a new contributor

1. [architecture/server-and-request-flow.md](architecture/server-and-request-flow.md) for the runtime shape.
2. [architecture/capability-gating.md](architecture/capability-gating.md) for the safety model that every tool page builds on.
3. The tool page for the area you are changing.
4. [operations/testing-and-release.md](operations/testing-and-release.md) before opening a change.

If your work is on the standalone bridge instead of the PHP plugin, start with [integrations/standalone-rest-bridge.md](integrations/standalone-rest-bridge.md) — the [root README](../README.md) points to it as the separate read-only HTTP service for Mautic REST access without the plugin, and it has its own test and CI surface.
