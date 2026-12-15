---
type: integration
title: Standalone REST MCP bridge
description: The independently deployed Node service in /standalone that exposes thirteen read-only Mautic tools over a stateless Streamable HTTP MCP endpoint, with per-call Basic or OAuth client-credentials handling and no stored credentials or sessions.
tags: [mcp, mautic, rest-bridge, standalone, docker, read-only, oauth]
verified:
  - by: openwiki/0.9.0
    at: 2026-12-15T17:29:21.312Z
sources:
  - id: openwiki-source-1cefc521a248979b376c76c2
    resource: repo://.github/workflows/standalone.yml
  - id: openwiki-source-1b7b2e0b7fd236a2e2ecd8f9
    resource: repo://standalone/.dockerignore
  - id: openwiki-source-f2e54e7fbd191b31e9d044be
    resource: repo://standalone/Dockerfile
  - id: openwiki-source-b1d8a64a957b6d7487311b60
    resource: repo://standalone/package.json
  - id: openwiki-source-75f1debb919d61121122e40d
    resource: repo://standalone/server.js
  - id: openwiki-source-2350d4b0bac9439f80103931
    resource: repo://standalone/server.test.js
  - id: openwiki-source-f531766cf43242e3154ba6a6
    resource: repo://standalone/start.js
generated: { by: "openwiki/0.9.0", at: "2026-12-15T17:29:21.312Z" }
---

# Standalone REST MCP bridge

The service in `standalone/` is a small Node package (`iit-mcp-mautic`) that runs independently of the PHP Mautic plugin. It exposes thirteen read-only tools over a stateless Streamable HTTP MCP endpoint at `POST /mcp`, proxies them as GET calls against the Mautic REST API at a single fixed HTTPS origin (`MAUTIC_ORIGIN`), and handles per-call credentials without storing or caching anything. Where the [README](../../standalone/README.md) and `server.js` disagree, the code in `server.js` is authoritative.

## Tool surface

`serverFor()` in [server.js](../../standalone/server.js) generates twelve read tools from a `resources` table covering contacts, companies, segments, emails, campaigns, and forms, plus one hand-written comparison tool:

| Kind | Tools |
|---|---|
| Search/list per resource | `mautic_search_contacts`, `mautic_search_companies`, `mautic_list_segments`, `mautic_list_emails`, `mautic_list_campaigns`, `mautic_list_forms` |
| Get one record by ID | `mautic_get_contact`, `mautic_get_company`, `mautic_get_segment`, `mautic_get_email`, `mautic_get_campaign`, `mautic_get_form` |
| Comparison | `mautic_compare_email_counters` |

Every tool is registered with `readOnlyHint: true` and `openWorldHint: true`, and every tool name starts with `mautic_`. All list tools share one strict pagination schema: an optional Mautic `search` expression (max 256 chars), `limit` from 1 to 20 (default 10), and `offset` (default 0); get-by-ID tools accept only a positive integer `id`. List queries always send `orderBy=id` in ascending order to Mautic, and results report `total`, a `nextOffset` to reuse with the same search (null when exhausted), and the projected page.

Responses are projections, never raw Mautic payloads. `summary()` keeps the record ID plus a fixed field list per resource, truncates strings to 256 characters, drops everything else (for example an email's `html` body or a contact's hidden fields), and accepts values only from the top level, `fields.all`, or `fields.core.<key>.value`.

`mautic_compare_email_counters` takes 2–6 **distinct** email IDs, preserves input order, and computes `readsPer100Sent` per email from `sentCount`/`readCount` (null for missing counters or a zero denominator). Its result carries an explicit `scope: 'lifetime_per_email'` and a limitations string stating that the figures may include automated activity and repeated sends and support no human or delivery inference — engagement semantics that should be discussed per [Engagement Reporting](../tools/engagement-reporting.md).

## Per-call credentials

Credentials are attached per tool invocation via MCP request headers and never persisted or shared across requests:

- **`X-Mautic-Authorization` alone** — used as-is (`Bearer <token>` or `Basic <base64>`), validated against the pattern `^(Bearer|Basic) [a-zA-Z0-9._~+/=-]+$/i`.
- **`X-Mautic-Public-Key` + `X-Mautic-Secret-Key` together** — the bridge performs the OAuth client-credentials exchange itself: a form-encoded `POST /oauth/v2/token` at `MAUTIC_ORIGIN` with `grant_type=client_credentials`, then the returned `access_token` as `Authorization: Bearer ...` on the REST GET. **No token is cached or refreshed**; a single comparison tool call uses one grant for at most six sequential reads.

Validation happens before any outbound request. Key mode additionally requires that no `X-Mautic-Authorization` header is present (mixed credentials fail), and both keys must be printable ASCII without commas — Node joins duplicate custom headers with commas, so a comma is treated as tampering. Invalid credential shapes produce `AUTH_REQUIRED` locally; the test suite asserts that missing, partial, or mixed credentials never reach Mautic. The transport-level `Authorization` header is ignored entirely.

```mermaid
sequenceDiagram
    participant C as MCP Client
    participant B as Standalone Bridge
    participant M as Mautic (MAUTIC_ORIGIN)
    C->>B: POST /mcp with credential headers
    B->>B: validate credential shape locally
    alt partial, mixed, or malformed
        B-->>C: AUTH_REQUIRED (no outbound request)
    end
    alt public key + secret key provided
        B->>M: POST /oauth/v2/token (client_credentials form body)
        M-->>B: access_token (or failure maps to AUTH_REQUIRED / UPSTREAM_ERROR)
    end
    B->>M: GET /api/... with Bearer or Basic auth
    M-->>B: JSON body (8MB cap, 15s timeout window)
    B-->>C: projected summary as structuredContent
```

One tool call's credential flow: local validation, optional uncached token exchange, then the fixed-origin REST GET, all under one abort signal.

## Upstream request hygiene

`withReader()` builds every upstream call defensively:

- **Fixed origin only.** All URLs are constructed as `new URL(path, origin)` from the validated `MAUTIC_ORIGIN`; `createApp` throws at startup unless it is an HTTPS origin with no embedded credentials and a bare root path (`href === origin + '/'`), e.g. rejecting `http://` and `https://user@host/`.
- **Redirects refused.** Every upstream request sets `redirect: 'error'`, and a 3xx response is an error, so credentials can only ever reach the configured origin.
- **15-second timeout via `AbortSignal.any`** of the MCP request signal, the response-close signal, and `AbortSignal.timeout(15000)`. The signal is shared across the whole tool call, so a token exchange plus its sequential reads run within one 15-second window. Aborting the HTTP response closes the server and aborts in-flight reads.
- **8 MB response cap.** `readBody()` accumulates the body and throws `Response too large` past 8 MiB.
- **Shape guards.** Token responses must contain a usable `access_token` (and, if present, a `bearer` `token_type`); list responses must have a safe-integer `total` and consistent, duplicate-free pages; get-by-ID and comparison rows must echo the requested ID, otherwise the result is `NOT_FOUND`. Inconsistencies surface as `UPSTREAM_ERROR`, never as invented data.

## Error codes

Tool-level failures are returned as `isError` results with a code prefix, and error text never echoes upstream bodies or credentials:

| Code | Trigger |
|---|---|
| `AUTH_REQUIRED` | Missing/partial/mixed local credentials; token endpoint rejects with 400/401/403; REST 401 |
| `PERMISSION_DENIED` | REST 403 |
| `NOT_FOUND` | REST 404, or a returned record whose ID differs from the requested one |
| `RATE_LIMITED` | REST 429 |
| `UPSTREAM_ERROR` | Any other non-OK status, invalid token response, unexpected collection shape, oversized or aborted/unreachable responses |

At the transport level, a body-parse failure (HTTP 400) becomes JSON-RPC error `-32700` and anything else becomes `-32603` with HTTP 500; strict Zod schemas reject unknown arguments with `-32602` before a tool runs.

## Transport: stateless Streamable HTTP

`createApp()` wires the MCP SDK's Express app:

- `StreamableHTTPServerTransport` is created with `sessionIdGenerator: undefined`, making the transport fully stateless — no sessions, no resumable SSE streams. Responses set `Cache-Control: no-store`.
- **Every `POST /mcp` builds a fresh `McpServer`** per request from that request's credential headers, so credentials cannot leak between requests or accumulate server state. When the response closes, the request is aborted and the server closed.
- **Origin-header rejection:** any `POST /mcp` carrying an `Origin` header gets `403`, blocking browser-originated calls.
- Non-POST methods on `/mcp` receive `405` with `Allow: POST`, consistent with the no-session design.
- `createMcpExpressApp` restricts `Host` to `localhost`, `127.0.0.1`, and `iit-mcp-mautic`, matching the intended private-network Docker deployment.
- `GET /health` returns the package name/version JSON and **checks the process only** — it never contacts Mautic.

## Deployment and runtime

[start.js](../../standalone/start.js) is the entire entrypoint: `createApp(process.env.MAUTIC_ORIGIN).listen(3000, '0.0.0.0')` plus a `SIGTERM` handler that closes the HTTP server. The package requires Node ≥ 24 (`engines` in [package.json](../../standalone/package.json)) and depends only on the MCP SDK, Express 5, and Zod.

The [Dockerfile](../../standalone/Dockerfile) builds `node:24-alpine`, installs with `npm ci --ignore-scripts --omit=dev`, copies only `server.js` and `start.js` (`.dockerignore` excludes everything else), drops to the unprivileged `node` user, exposes port 3000 without publishing host ports, and defines a health check that fetches `http://127.0.0.1:3000/health`. The README's deployment intent matches the code: name the service `iit-mcp-mautic`, keep it on a private network, and never expose it publicly.

## Tests and CI

The test suite in [server.test.js](../../standalone/server.test.js) runs against a `createApp` fixture with an injected upstream `fetch` stub, covering: discovery without credentials and the 13-tool `readOnlyHint` inventory; 403 on `Origin` headers; local rejection of missing/partial/mixed credentials with zero upstream requests; per-call form-encoded token exchange that never forwards key material to the REST call; fixed-origin GETs with `redirect: 'error'`; projection, string truncation, and pagination (`nextOffset` until null); error-code mapping without leaking upstream bodies; comparison ordering, one-grant-per-comparison, and refusal of invalid or duplicate IDs; and inconsistent-collection guards. The GitHub Actions workflow [standalone.yml](../../.github/workflows/standalone.yml) runs `npm ci --ignore-scripts && npm test` on Node 24 for any PR touching `standalone/**`. CI and release details are covered in [Testing and Release](../operations/testing-and-release.md); how the exposed tools interact with approval and capability policy is described in [Capability Gating](../architecture/capability-gating.md).
