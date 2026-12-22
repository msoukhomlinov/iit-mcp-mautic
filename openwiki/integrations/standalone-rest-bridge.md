---
type: integration
title: Standalone REST MCP bridge
description: The independently deployed Node service in /standalone that exposes thirteen read-only Mautic tools over a stateless Streamable HTTP MCP endpoint, with per-call Basic or OAuth client-credentials handling, per-request timeouts, and classified failure reporting.
tags: [mcp, mautic, rest-bridge, standalone, docker, read-only, oauth]
verified:
  - by: openwiki/0.11.0
    at: 2026-12-22T18:06:09.183Z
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
generated: { by: "openwiki/0.9.0", at: "2026-12-22T18:06:09.183Z" }
---

# Standalone REST MCP bridge

The service in `standalone/` is a small Node package (`iit-mcp-mautic`) that runs independently of the PHP Mautic plugin. It exposes thirteen read-only tools over a stateless Streamable HTTP MCP endpoint at `POST /mcp`, proxies them as GET calls against the Mautic REST API at a single fixed HTTPS origin (`MAUTIC_ORIGIN`), and handles per-call credentials without storing or caching anything. Where the [README](../../standalone/README.md) and `server.js` disagree, the code in [server.js](../../standalone/server.js) is authoritative.

## Tool surface

`serverFor()` in [server.js](../../standalone/server.js#L95) generates twelve read tools from a `resources` table ([L8-L15](../../standalone/server.js#L8-L15)) covering contacts, companies, segments, emails, campaigns, and forms, plus one hand-written comparison tool:

| Kind | Tools |
|---|---|
| Search/list per resource | `mautic_search_contacts`, `mautic_search_companies`, `mautic_list_segments`, `mautic_list_emails`, `mautic_list_campaigns`, `mautic_list_forms` |
| Get one record by ID | `mautic_get_contact`, `mautic_get_company`, `mautic_get_segment`, `mautic_get_email`, `mautic_get_campaign`, `mautic_get_form` |
| Comparison | `mautic_compare_email_counters` |

Every tool is registered with `readOnlyHint: true` and `openWorldHint: true`, and every tool name starts with `mautic_`. All list tools share one strict pagination schema ([L16-L21](../../standalone/server.js#L16-L21)): an optional Mautic `search` expression (max 256 chars), `limit` from 1 to 20 (default 10), and `offset` (default 0); get-by-ID tools accept only a positive integer `id`. List queries always send `orderBy=id` in ascending order to Mautic, and results report `total`, a `nextOffset` to reuse with the same search (null when exhausted), and the projected page.

Responses are projections, never raw Mautic payloads. `summary()` keeps the record ID plus a fixed field list per resource, truncates strings to 256 characters, drops everything else (for example an email's `html` body or a contact's hidden fields), and accepts values only from the top level, `fields.all`, or `fields.core.<key>.value`. Counters go through the shared `toCount()` helper ([L31-L34](../../standalone/server.js#L31-L34)), which coerces digit-only strings, requires a safe non-negative integer, and yields `null` otherwise — so `sentCount`/`readCount` values that Mautic reports as unusable (for example `false` or `""`) are **omitted from the row rather than invented**, and the same helper parses collection `total` and the record ID ([L262](../../standalone/server.js#L262), [L37](../../standalone/server.js#L37)).

`mautic_compare_email_counters` takes 2–6 **distinct** email IDs, preserves input order, fetches each email with its own GET, and computes `readsPer100Sent` per email from lifetime `sentCount`/`readCount` (null for missing counters or a zero denominator). Its result carries an explicit `scope: 'lifetime_per_email'` and a limitations string stating that the figures may include automated activity and repeated sends and support no human or delivery inference — engagement semantics that should be discussed per [Engagement Reporting](../tools/engagement-reporting.md). Any failure of this tool — duplicate-ID input, credential validation, the token exchange, an HTTP error, or a mismatched record — names the failing email (for example `(email 2)`) and appends a progress sentence: `No partial rows were returned; N of M emails were read successfully before this failure.` No partial `rows` are ever returned as `structuredContent` ([L204-L228](../../standalone/server.js#L204-L228); verified by the "comparison refuses invalid IDs and suppresses partial rows on denial" test at [server.test.js L164-L184](../../standalone/server.test.js#L164-L184)).

## Per-call credentials

Credentials are attached per tool invocation via MCP request headers and never persisted or shared across requests:

- **`X-Mautic-Authorization` alone** — used as-is (`Bearer <token>` or `Basic <base64>`), validated against the pattern `^(Bearer|Basic) [a-zA-Z0-9._~+/=-]+$/i`.
- **`X-Mautic-Public-Key` + `X-Mautic-Secret-Key` together** — the bridge performs the OAuth client-credentials exchange itself: a form-encoded `POST /oauth/v2/token` at `MAUTIC_ORIGIN` with `grant_type=client_credentials`, then the returned `access_token` as `Authorization: Bearer ...` on the REST GET. **No token is cached or refreshed**; a single comparison tool call uses one grant for at most six sequential reads.

Validation happens before any outbound request ([L100-L106](../../standalone/server.js#L100-L106)). Key mode additionally requires that no `X-Mautic-Authorization` header is present (mixed credentials fail), and both keys must be printable ASCII without commas ([L91-L93](../../standalone/server.js#L91-L93)) — Node joins duplicate custom headers with commas, so a comma is treated as tampering. Invalid credential shapes produce `AUTH_REQUIRED` locally, naming `(credentials)` as the target; the test suite asserts that missing, partial, or mixed credentials never reach Mautic. The transport-level `Authorization` header is ignored entirely.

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
    opt public key + secret key provided
        B->>M: POST /oauth/v2/token (client_credentials form body)
        M-->>B: access_token (failures map to AUTH_REQUIRED, INVALID_RESPONSE, or HTTP codes)
    end
    B->>M: GET /api/... with Bearer or Basic auth
    M-->>B: JSON body (8 MiB cap, per-request timeout)
    B-->>C: projected summary as structuredContent
```

One tool call's credential flow: local validation, optional uncached token exchange, then fixed-origin REST GETs — every upstream request under its own timeout signal, while a client cancel or disconnect aborts the whole call.

## Upstream request hygiene

`withReader()` builds every upstream call defensively ([L99-L195](../../standalone/server.js#L99-L195)):

- **Fixed origin only.** All URLs are constructed as `new URL(path, origin)` from the validated `MAUTIC_ORIGIN`; `createApp` throws at startup unless it is an HTTPS origin with no embedded credentials and a bare root path (`href === origin + '/'`), e.g. rejecting `http://` and `https://user@host/`.
- **Redirects refused.** Every upstream request sets `redirect: 'error'`, so credentials can only ever reach the configured origin.
- **Two-level timeout.** Cancellation and disconnect are handled by one whole-call signal, `AbortSignal.any([request signal, response-close signal])` ([L107-L108](../../standalone/server.js#L107-L108)), while **each upstream request — the token POST and every GET — gets its own** `AbortSignal.timeout(timeout)` ([L112](../../standalone/server.js#L112)). `createApp` takes an optional third parameter `timeout` defaulting to 15000 ms ([L282](../../standalone/server.js#L282)), so a token exchange plus six sequential reads do not share a single budget: a comparison whose seven requests each take 80 s still succeeds with a 200 ms per-request limit (see the test at [server.test.js L216-L227](../../standalone/server.test.js#L216-L227)). A timed-out request reports `TIMEOUT` with the configured seconds and kind-specific retry advice; a client abort instead propagates and is never reported as an upstream failure ([L114-L116](../../standalone/server.js#L114-L116), regression-guard test at [server.test.js L365-L389](../../standalone/server.test.js#L365-L389)).
- **8 MiB response cap.** `readChunks()` stops accumulating and returns `null` once a body exceeds 8 MiB ([L50-L59](../../standalone/server.js#L50-L59)); the bridge turns that into a `RESPONSE_TOO_LARGE` failure whose advice depends on the request kind — "retry with a smaller limit" for pages, "this record cannot be made smaller; do not retry" for a single record or comparison row, and endpoint/proxy guidance for the token response ([L150-L152](../../standalone/server.js#L150-L152), advice maps at [L63-L71](../../standalone/server.js#L63-L71)).
- **Shape guards.** Token responses must contain a usable `access_token` (and, if present, a `bearer` `token_type`); list responses must have a usable `total`, consistent, duplicate-free pages; get-by-ID and comparison rows must echo the requested ID, otherwise the result is `NOT_FOUND`. Inconsistencies surface as `INVALID_RESPONSE`, never as invented data.

## Failure classification

Every tool-level failure is an `isError` result with text shaped `CODE: what failed (target). next step`, and the text never echoes upstream bodies or credentials. Each failure names its **target**: `credentials` (local header check), `emailIds` (input check), `OAuth token`, a record such as `email 12`, or a collection page such as `contacts page offset 20`. The **kind** of the request — `page`, `record`, `comparison`, or `token` — selects the retry and oversize advice from fixed maps ([L63-L88](../../standalone/server.js#L63-L88)), and the server instructions repeat the contract so clients know to follow the next step and never retry `NOT_FOUND`, `PERMISSION_DENIED`, `AUTH_REQUIRED`, `INTERNAL_ERROR` or an oversized single record ([L96-L97](../../standalone/server.js#L96-L97)).

| Code | Trigger |
|---|---|
| `AUTH_REQUIRED` | Local credential validation failure (target `credentials`); token endpoint 400/401/403, with advice to check that the client permits `client_credentials` and the key pair is correct; REST 401 |
| `PERMISSION_DENIED` | Mautic HTTP 403 |
| `NOT_FOUND` | Mautic HTTP 404, or a returned record whose ID differs from the requested one. A 404 on the **token endpoint** gets origin-specific advice instead — "check that MAUTIC_ORIGIN is a Mautic instance with the API enabled" ([L82-L85](../../standalone/server.js#L82-L85)) |
| `RATE_LIMITED` | Mautic HTTP 429 |
| `UPSTREAM_ERROR` | Any other non-OK HTTP status on the REST call or the token endpoint |
| `INVALID_RESPONSE` | Non-JSON body (including an empty 204), an unexpected response shape, an unusable token response, or a record/page the bridge cannot read consistently |
| `TIMEOUT` | One upstream request exceeded its own `timeout` window; the message includes the configured seconds and kind-specific retry advice |
| `NETWORK_ERROR` | Connection, TLS or redirect-level failure before a response |
| `RESPONSE_TOO_LARGE` | Response body over 8 MiB; advice varies by kind (see above) |
| `INVALID_INPUT` | Duplicate email IDs in a comparison, target `emailIds` |
| `INTERNAL_ERROR` | A thrown non-I/O failure while handling a response — a bug in the bridge, not a Mautic problem; the message says so and tells the client not to retry |

HTTP status mapping is a single table, `{401: AUTH_REQUIRED, 403: PERMISSION_DENIED, 404: NOT_FOUND, 429: RATE_LIMITED}`, with everything else mapping to `UPSTREAM_ERROR` ([L72](../../standalone/server.js#L72), [L80-L86](../../standalone/server.js#L80-L86)). The token endpoint adds one status override — 400/401/403 become `AUTH_REQUIRED` with client-credentials advice ([L170-L174](../../standalone/server.js#L170-L174)) — and one advice override, the origin-specific `NOT_FOUND` text above.

`INTERNAL_ERROR` deserves special care: only `fetchJson`'s I/O (the request itself and body-stream reads) is caught as upstream failure; anything else thrown — property access, `Buffer` handling — is treated as a bridge bug ([L113](../../standalone/server.js#L113), [L130](../../standalone/server.js#L130), [L190-L194](../../standalone/server.js#L190-L194)). Exception messages and stacks can contain vendor body text, so the server log line records only the target plus the exception's `constructor.name` from a fixed allowlist (`TypeError`, `RangeError`, `SyntaxError`, `ReferenceError`, else `Error`) via `errorType()` ([L88-L89](../../standalone/server.js#L88-L89)); tests confirm hostile `name` values, messages and stacks never reach the log or the tool result ([server.test.js L314-L357](../../standalone/server.test.js#L314-L357)).

At the transport level, a body-parse failure (HTTP 400) becomes JSON-RPC error `-32700` and anything else becomes `-32603` with HTTP 500; strict Zod schemas reject unknown arguments with `-32602` before a tool runs.

## Transport: stateless Streamable HTTP

`createApp()` wires the MCP SDK's Express app ([L282-L314](../../standalone/server.js#L282-L314)):

- `StreamableHTTPServerTransport` is created with `sessionIdGenerator: undefined`, making the transport fully stateless — no sessions, no resumable SSE streams. Responses set `Cache-Control: no-store`.
- **Every `POST /mcp` builds a fresh `McpServer`** per request from that request's credential headers, so credentials cannot leak between requests or accumulate server state. When the response closes, the request is aborted (via the whole-call signal) and the server closed.
- **Origin-header rejection:** any `POST /mcp` carrying an `Origin` header gets `403`, blocking browser-originated calls.
- Non-POST methods on `/mcp` receive `405` with `Allow: POST`, consistent with the no-session design.
- `createMcpExpressApp` restricts `Host` to `localhost`, `127.0.0.1`, and `iit-mcp-mautic`, matching the intended private-network Docker deployment.
- `GET /health` returns the package name/version JSON and **checks the process only** — it never contacts Mautic.

## Deployment and runtime

[start.js](../../standalone/start.js) is the entire entrypoint: `createApp(process.env.MAUTIC_ORIGIN).listen(3000, '0.0.0.0')` plus a `SIGTERM` handler that closes the HTTP server, so the default 15-second per-request timeout applies in production. The package requires Node ≥ 24 (`engines` in [package.json](../../standalone/package.json#L15-L17)) and depends only on the MCP SDK, Express 5, and Zod.

The [Dockerfile](../../standalone/Dockerfile) builds `node:24-alpine`, installs with `npm ci --ignore-scripts --omit=dev`, copies only `server.js` and `start.js` (`.dockerignore` excludes everything else), drops to the unprivileged `node` user, exposes port 3000 without publishing host ports, and defines a health check that fetches `http://127.0.0.1:3000/health`. The README's deployment intent matches the code: name the service `iit-mcp-mautic`, keep it on a private network, and never expose it publicly.

## Tests and CI

The test suite in [server.test.js](../../standalone/server.test.js) runs against a `fixture(t, upstream, timeout)` helper ([L6-L18](../../standalone/server.test.js#L6-L18)) that calls `createApp` with an injected upstream `fetch` stub and an optional per-request timeout, covering: discovery without credentials and the 13-tool `readOnlyHint` inventory; 403 on `Origin` headers; local rejection of missing/partial/mixed credentials with zero upstream requests; per-call form-encoded token exchange that never forwards key material to the REST call and uses a distinct signal per request; fixed-origin GETs with `redirect: 'error'`; projection, string truncation, counter omission via `toCount`, and pagination (`nextOffset` until null); the full failure classification with target and next-step assertions for list, get, token and comparison paths — including `TIMEOUT` message seconds, `RESPONSE_TOO_LARGE` per-kind advice, `INVALID_RESPONSE` shapes, and no leakage of upstream bodies; comparison ordering, one-grant-per-comparison, refusal of invalid or duplicate IDs, and the progress sentence with suppressed partial rows; `INTERNAL_ERROR` for bridge bugs with allowlisted log output; and a disconnect regression guard proving a client abort reaches the upstream request as a client abort, not a timeout. The GitHub Actions workflow [standalone.yml](../../.github/workflows/standalone.yml) runs `npm ci --ignore-scripts && npm test` on Node 24 for any PR touching `standalone/**` or the workflow itself. CI and release details are covered in [Testing and Release](../operations/testing-and-release.md); how the exposed tools interact with approval and capability policy is described in [Capability Gating](../architecture/capability-gating.md).
