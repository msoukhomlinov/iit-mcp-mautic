---
type: architecture
title: Server and request flow
description: How an MCP request travels through routes, McpController, McpServerFactory (stateless Streamable HTTP transport, offline JWT validation and scopes, database-backed sessions) and the shared ApprovalPreview layer that renders approval cards, plus user context and error/audit-after-success handling.
tags: [architecture, http, oauth, sessions, cors, errors]
verified:
  - by: openwiki/0.9.0
    at: 2026-12-15T17:29:21.312Z
sources:
  - id: openwiki-source-b0ee022fd73f8d5b24347cb4
    resource: repo://Config/config.php
  - id: openwiki-source-3b59fd60021da0bcda671306
    resource: repo://Config/services.php
  - id: openwiki-source-c440d03c72892ab931dc4ae2
    resource: repo://Controller/McpController.php
  - id: openwiki-source-956f5a7fdd7f31c862242b7e
    resource: repo://Service/ApprovalPreview.php
  - id: openwiki-source-94e83ec8b97d1078b3010c2c
    resource: repo://Service/McpError.php
  - id: openwiki-source-b271fd9c45ffbd7441b7dd75
    resource: repo://Service/McpHttpTransport.php
  - id: openwiki-source-ebf7ea8a3de0c62b2477868b
    resource: repo://Service/McpServerFactory.php
  - id: openwiki-source-3a4b610f8deef9c04161a844
    resource: repo://Service/McpUserContext.php
  - id: openwiki-source-3e5dbe31b922fedbe6d6bb49
    resource: repo://Service/TargetIds.php
  - id: openwiki-source-c278cb26005830daa0ce36b9
    resource: repo://tests/functional/approval.sh
  - id: openwiki-source-ed9a28575fbdd8f8423c5473
    resource: repo://tests/functional/cors.sh
  - id: openwiki-source-2cb787f648b400dae444db1a
    resource: repo://tests/functional/stateless.sh
  - id: openwiki-source-ee6046059a2dfa01454dd9df
    resource: repo://Tools/DestructiveTools.php
  - id: openwiki-source-8efbf0a641c356ae48992661
    resource: repo://Tools/SendTools.php
generated: { by: "openwiki/0.9.0", at: "2026-12-15T17:29:21.312Z" }
---

# Server and request flow

The bundle is a Mautic plugin (`MauticPlugin\IntellectItMcpBundle`) that exposes an MCP server built on the official MCP PHP SDK. Services are autowired, autoconfigured and public; everything under the bundle root except Mautic's default excludes (`MauticCoreExtension::DEFAULT_EXCLUDES`), `Tests` and `DependencyInjection` is loaded as services, and controllers are tagged as service-argument controllers (`Config/services.php`).

## Routes

All routes are public (Mautic does not authenticate them; the MCP transport does) and are declared in `Config/config.php`:

| Route | Path | Methods |
|---|---|---|
| `intellectit_mcp_endpoint` | `/mcp` | GET, POST, DELETE, OPTIONS |
| `intellectit_mcp_resource_metadata` | `/.well-known/oauth-protected-resource` | GET, OPTIONS |
| `intellectit_mcp_resource_metadata_path` | `/.well-known/oauth-protected-resource/mcp` | GET, OPTIONS |

The two metadata routes both serve RFC 9728 protected-resource metadata, so clients find it at the plain and the path-inserted location. The metadata response is JSON with `Cache-Control: public, max-age=300` and `Access-Control-Allow-Origin: *`.

## Request handling

Every request to `/mcp` is a self-contained pipeline: the controller builds both the transport and the server from scratch.

```mermaid
sequenceDiagram
    participant C as MCP client
    participant K as McpController
    participant T as McpHttpTransport
    participant S as Server (per request)
    participant TL as Tools (Send/Destructive)
    participant AP as ApprovalPreview
    C->>K: POST /mcp (JSON-RPC)
    K->>K: 503 unless factory->isConfigured()
    K->>T: factory->transport(psr7 request)
    Note over T: CORS, DNS-rebinding,<br/>resource metadata, JWT + scopes
    T->>S: server()->run(transport)
    alt approval-capable tool without confirm
        S->>TL: handler call
        TL->>AP: send / delete / merge card
        AP-->>TL: CallToolResult with approval _meta
        TL-->>S: approval card, no change made
    else ordinary tool call
        S->>TL: handler runs as the token user
        TL-->>S: result or McpError refusal
    end
    S-->>K: PSR-7 response
    K-->>C: Symfony response (widenScopeChallenge, SSE streamed)
```

*The per-request path from HTTP into the MCP SDK and back out; the approval-capable branch below shows the shared preview layer.*

`McpController::mcpAction`:

1. Returns HTTP 503 with a JSON error if the OAuth authorization server is not configured (`McpServerFactory::isConfigured`, delegating to the kopexa OAuth settings).
2. Converts the Symfony request to a PSR-7 request, builds a fresh `Server` and transport **per request**, and runs the transport.
3. Any `Throwable` is logged and returned as HTTP 500 with JSON-RPC error `-32603` "Internal error".
4. On a 403 `insufficient_scope` challenge, `widenScopeChallenge` rewrites the `WWW-Authenticate` scope to the regular scopes plus the scopes the call needs, because clients that re-authorize with only the needed scope would otherwise lose the scopes they already had. See [capability-gating.md](capability-gating.md) for scope names.
5. Event-stream responses are streamed in 8192-byte chunks with `X-Accel-Buffering: no`; everything else is buffered.

Because the server object is rebuilt on every request, nothing is held in PHP memory across calls; cross-request state lives in the session store (below) and the audit log.

## Stateless versus stateful request handling

The bundle runs the SDK's `StreamableHttpTransport` (via the `McpHttpTransport` subclass), so each `/mcp` request is one independent Streamable HTTP exchange — the mode `tests/functional/stateless.sh` pins: protocol version `2026-07-28`, no handshake and no session. Each request carries its own protocol metadata in `_meta` (protocol version, client capabilities, client info) plus `Mcp-Method` (and `Mcp-Name` for `tools/call`) headers. The functional test asserts that `tools/list` and `tools/call` succeed with HTTP 200 and **no** `mcp-session-id` response header, and that a read-only token calling a write tool still gets 403 with `www-authenticate: Bearer ... insufficient_scope` naming `mcp:write` — again without a session header.

The same code also accepts classic stateful clients: a client that completes the handshake gets an `Mcp-Session-Id` and may send it on follow-up requests; the session lives in the Mautic database (below), so any web replica can serve any request. Session storage is therefore an affordance for stateful clients, not a requirement for correct handling.

`McpHttpTransport` overrides only `send()` with a narrow SDK workaround: when the SDK answers a syntactically valid JSON-RPC request whose `method` it does not know, the SDK returns `-32600` "Unknown method"; the override rewrites that one response (matched exactly against the incoming request's method, id and params shape) to the spec-correct `-32601` Method not found before delegating to the parent.

## Transport middleware and token validation

`McpServerFactory::transport` stacks, in order: CORS, DNS-rebinding protection, protected-resource-metadata handling, and authorization.

- **CORS (allowed MCP browser origins):** `CorsMiddleware` receives the origins listed in the `intellectit_mcp_allowed_origins` parameter from `Config/config.php`; the list is empty by default, which disables cross-origin browser access to `/mcp` entirely. Entries that are not strings starting with `https://` or `http://` are dropped in `transport()` before being passed to the middleware, so a wildcard entry grants nothing. The check applies to the Streamable HTTP transport on `/mcp`: it governs browser access only — `tests/functional/cors.sh` shows that preflights for listed `https://` and `http://` origins get HTTP 204 with `Access-Control-Allow-Origin` echoing that exact origin plus `Vary: Origin`, that `Mcp-Protocol-Version`, `Mcp-Session-Id`, `Authorization` and `Content-Type` are allowed request headers, and that an unlisted origin gets a 403 with no allow header even when a wildcard entry is configured. An allowed origin **still needs a valid bearer token**: a `tools/call` with a missing or bogus `Authorization` header returns 401 (with `www-authenticate: Bearer`) while still echoing the allow header, and only a valid token actually runs the tool; an unlisted cross-origin POST is rejected even with a valid token. The default value and full parameter semantics are documented in [capability-gating.md](capability-gating.md#operator-parameters).
- **DNS rebinding:** `DnsRebindingProtectionMiddleware` is built from the same origin list plus the issuer host, and enforces the same allowlist on the request before authentication: the allowed host is the host of the OAuth issuer; any `Origin` is allowed, on the stated reasoning that browsers never send bearer tokens on their own.
- **Token validation** is offline: a `JwtTokenValidator` checks RS256 signatures against the authorization server's public key (keyed by its key ID), the issuer, and the audience (the MCP resource URL), requires token type `at+jwt`, and allows 30 seconds of clock leeway.
- Per-tool scope checks come from the `ScopePolicy` (default scope `mcp:read`; per-tool entries for the write, contacts-write, send and destructive tool lists); the mapping is owned by [capability-gating.md](capability-gating.md#tool-to-scope-mapping).

## Server construction

`McpServerFactory::server()` (called by `McpController::mcpAction`, the only caller):

- Server info is `Mautic` with the version constant (`McpServerFactory::VERSION`, replaced at release; see [operations/testing-and-release.md](../operations/testing-and-release.md)).
- Pagination limit is 200 so all tools come in one page, because not every client follows `nextCursor`.
- Server instructions are assembled from sections that depend on caller mode, hidden groups and whether brand layouts exist (details in [capability-gating.md](capability-gating.md)).
- Tools are registered from a single table; which rows are registered is decided by the gating rules. The three approval-capable tools — `mautic_send_email`, `mautic_delete_record`, `mautic_merge_contacts` — carry the tool meta `anthropic/requiresUserInteraction` (a client prompts a person before the call) unless the operator runs unattended; that meta list is what the approval registry is checked against (see below).

### Sessions

MCP sessions are stored in the Mautic database through a Symfony `DoctrineDbalAdapter` wrapped as PSR-16, table `<MAUTIC_TABLE_PREFIX>intellectit_mcp_sessions`, with session key prefix `session-` and a TTL of 3600 seconds. This makes sessions shared across web replicas. Expired rows are only deleted by `prune()`, which is run on roughly 1% of requests (`random_int(1,100) === 1`) and whose failures are swallowed.

## Shared approval previews

`Service/ApprovalPreview.php` is one injected service (a single autowired instance, stateless apart from its injected `CoreParametersHelper`) that renders the confirmation card for every approval-capable tool, so all three tools emit the same `_meta["intellectit-mautic/approvalPreview"]` envelope instead of each tool hand-rolling its own presentation.

- **Who uses it.** `SendTools` (for `mautic_preview_email_send` and the `confirm=false` path of `mautic_send_email`) and `DestructiveTools` (for `mautic_delete_record` without `confirm` and for `mautic_merge_contacts`) receive it through their constructors and call its `send()`, `delete()` and `merge()` methods exactly where their preview results are returned.
- **What is shared versus per request.** Only the code and its one configuration input are shared: `requiresApproval()` reads `intellectit_mcp_caller_mode`, so `requiresApproval` on every card is true unless the operator set `unattended`. Everything on the card — the `plan` string, the `planHash`, the facts, the operations — is computed per request from the current preview data; nothing is cached between calls or across the preview and the later confirmed apply.
- **The envelope.** Each card's `_meta` entry has `v: 1`, a `plan` identifier (`mautic_send_email:<emailId>`, `mautic_delete_record:<type>:<id>`, `mautic_merge_contacts:<winnerId>:<loserId>`), a `planHash` (for sends the preview's `targets_hash`; for delete and merge a SHA-256 over JSON of the plan plus the echoed value — the record name or the loser id), `expiresAt: null` (the previews are stateless, matching the stateless request mode), `requiresApproval`, and a `presentation` with `v: 1`, `origin: "connector_preview"`, a question, effect, `facts` label/value list, `approve`/`decline` buttons and ordered `operations` entries of kind `write`. Because the bundle runs Mautic models in-process, operations carry no HTTP `calls`. The same JSON preview stays in `structuredContent` and `content[0]`, and `content[1]` is a plain-text rendition (question, effect, facts, numbered operations, options) so a host that ignores the `_meta` can still show the presentation; recipients are listed by ID only, never by address.
- **Display only.** The card never authorizes or executes anything: the apply calls (`confirm=true`) still re-check the tool's own confirmation arguments (`targetsHash`, `expectedRecipientCount`, `expectedName`, `expectedLoserId` and `mergeHash`), blockers, scopes and permissions. Blocked previews and apply refusals carry no card at all.
- **The registry invariant.** `tests/functional/approval.sh` enforces that the shared layer covers exactly the tools that promise human interaction: the set of tools whose `tools/list` entry carries `_meta["anthropic/requiresUserInteraction"]` must equal the set whose first card operation is an approval-capable op — checked from `tools/list` metadata rather than a duplicated list in code. It also pins the segment batch behavior: a segment send lists one `mautic_send_email` plus one `mautic_discard_send_deferrals` operation per segment in delivery order, that the preview card of `mautic_preview_email_send` is identical to that of `mautic_send_email` with `confirm=false` (same card `_meta`, same `planHash` as `targets_hash`), that the merge card lists `mautic_merge_contacts` before `mautic_delete_record` with a `planHash` equal to the preview's `merge_hash`, that no card or text ever leaks a recipient address, and that in `unattended` mode the card remains but the text starts with the effect and drops the question and options. For the tool-side confirmation protocols themselves see [tools/email-sending.md](../tools/email-sending.md) and [tools/destructive-operations.md](../tools/destructive-operations.md).

## User context and permissions

`McpUserContext` maps the validated token to a Mautic user so tools behave like the Mautic UI:

- The token's `sub` claim must be a numeric ID of an existing, published user, otherwise the call fails with "The Mautic user of this access token does not exist or is disabled." The user is cached for the request; a Symfony security token is set so Mautic's permission checks apply.
- `require()` checks one or more permission strings (match any) against the user's role.
- `requireEntityAccess()` checks own/other permissions for an entity (`<base>:<action>own` and `<base>:<action>other`, owner from `getPermissionUser` or `getCreatedBy`); bundles with only standard permissions (stages, projects) fall back to the plain permission.
- `canViewOther()` tells list tools whether to restrict results to the user's own items.

Destructive writes also refuse to act on IDs Mautic may have redirected: `TargetIds::contact()` resolves a contact but returns null unless the resolved entity's own ID equals the requested ID, because Mautic resolves a merged-away contact ID to the survivor and a write must never follow that redirect.

## Errors and audit

`McpError::from` produces a `ToolCallException` whose message is `[CODE] message (ref xxxxxxxx)`. The ref is an 8-hex-character correlation ID, one per PHP request (one per MCP call), and also stored in audit rows of that call.

Codes: `PERMISSION_DENIED`, `NOT_FOUND`, `BLOCKED_BY_POLICY`, `CONFIRM_REQUIRED`, `UPSTREAM_ERROR`, `INVALID_INPUT`. If the caller does not pass a code, it is inferred from the message by regex rules checked in this order: confirm-required, permission, upstream, not-found, blocked-by-policy; anything unmatched is `INVALID_INPUT`. Because the classification is text-based, message wording in tools matters for the code a client sees.

Refusals with the codes `PERMISSION_DENIED`, `BLOCKED_BY_POLICY` and `CONFIRM_REQUIRED` are written to Mautic's audit log (bundle `intellectit_mcp`, object `refusal`, action `refused`); a failing audit write never hides the refusal. Tools write their own audit rows through `McpUserContext::audit`, which adds `via: MCP`, the OAuth `client_id` and the `ref` to the details. The hourly send cap reads these rows (see [tools/email-sending.md](../tools/email-sending.md)).

### Audit after success

Irreversible operations record their audit row only after the business change succeeded, and a failing audit write never turns a completed operation into an error (a client would otherwise retry an irreversible action):

- `DestructiveTools::auditAfter()` runs after `deleteEntity()` (action `delete`) or after the contact merge (action `merge`); if the audit write throws, the exception is logged and the tool result simply gains `audit: "failed"` while `deleted: true` / `merged: true` stays.
- `SendTools::sendPlanned()` follows the same rule for the send audit row, which the hourly cap counts: after a delivery error it still tries to write the row so the cap sees the send, and after a successful delivery a failed write is logged and reported as `audit: "failed"` on the result rather than an exception.

The audit trail is also what a client can rely on to know a destructive call happened at all: since the row is written after the fact, an operation and its audit entry can disagree only when the audit write itself failed — which the `audit: "failed"` marker in the result makes visible.
