# Architecture

IntellectIT Mautic MCP server: a Mautic plugin that exposes Mautic as MCP tools over Streamable HTTP, forked from `kopexa-grc/mautic-mcp-bundle`. Decisions and exceptions are recorded in `SCOPING.md`; this file describes how the code implements them.

## Request flow

```
MCP client --POST /mcp--> McpController
   -> StreamableHttpTransport middleware: CORS, DNS-rebinding (Host = this instance),
      protected-resource metadata, bearer-token validation (JWT, RS256, offline with the
      authorization server's public key), scope policy (tool -> required scope)
   -> Server built per request by McpServerFactory (tools registered by tier)
   -> Tools/* run as the Mautic user of the token (McpUserContext), checking Mautic permissions
   -> audit entries to Mautic's audit log
```

Sessions are stored in the Mautic database (`<prefix>intellectit_mcp_sessions`), so several web replicas work.

On `/mcp`, the SDK CORS middleware returns `Access-Control-Allow-Origin` for exact HTTP(S) origins listed in `intellectit_mcp_allowed_origins` (empty by default). The SDK also rejects unlisted cross-origin requests before dispatch. At the bundle boundary, the transport answers `OPTIONS` without dispatching a tool. Stock Mautic 7.2.3 handles `OPTIONS` before that boundary, so deployments enabling cross-origin browser access need the MCP-specific proxy rule in [Operator settings](../README.md#operator-settings). Tool requests go through bearer-token validation and scope checks.

## Tiers (decided at server build time, per request)

| Tier | Parameter (default) | Tools registered | Scope |
|---|---|---|---|
| Read-only | always | the read, list and describe tools of every `Tools/*` class (contacts, companies, segments, emails, campaigns, scoring, stages, projects, layouts, insights) | `mcp:read` |
| Write | `intellectit_mcp_allow_write` (false) | create/update/upsert tools | `mcp:write`, `mcp:contacts:write` |
| Live edits | `intellectit_mcp_live_campaign_edits` (**false**, only with the Write tier) | step edits on running campaigns and changes to published point triggers | additionally `mcp:campaigns:live` |
| Send | `intellectit_mcp_allow_send` (false) | `mautic_preview_email_send`, `mautic_send_email` | `mcp:send` (opt-in) |
| Segment send | `intellectit_mcp_allow_segment_send` (false) | segment mode of the send tools | `mcp:send` |

Related tools are merged behind an `action` or `type` parameter (`mautic_change_segment_contacts`, `mautic_change_company_contacts`, `mautic_change_project_items`, `mautic_campaign_step_types`, `mautic_point_action_types`, `mautic_point_trigger_event_types`); each is a thin dispatcher over the original methods. `McpServerFactory::server()` filters the registration list by these switches. A tool that is not registered does not appear in `tools/list` and answers "Tool not found".

## Contact upserts (`Tools/ContactTools.php`)

Dry runs and writes share contact resolution. The resolver uses Mautic's normalized values for published unique contact fields. If those identifiers match multiple distinct contacts, the row fails before any changes are applied. When Mautic requires all identifiers to match for an update, the conflict check evaluates identifiers individually. The result uses the existing `failed` status and omits matched contact IDs.

## Approval preview contract

Successful, unblocked previews return `result._meta["intellectit-mautic/approvalPreview"]`.
The v1 envelope contains `v`, `plan`, `planHash`, `expiresAt` (`null` for these stateless previews),
`requiresApproval`, and `presentation`. The presentation uses StreamOne's v1 shape with
`origin: "connector_preview"`, a `question` and `effect`, `facts: [{label, value}]`,
`buttons: {approve, decline}`, and ordered `operations: [{op, kind: "write", meaning}]`.
Operations describe user-facing effects, including per-batch send and conditional queue cleanup
and the update and delete effects of a merge. The bundle executes Mautic model calls in-process,
so it omits HTTP `calls` and `request_json`. Operation entries are display descriptions.

| Preview tool | `plan` | `planHash` | Existing apply contract |
|---|---|---|---|
| `mautic_preview_email_send` or `mautic_send_email` with `confirm=false` | `mautic_send_email:<emailId>` | The legacy `targets_hash` | Call `mautic_send_email` with the same email and contact or segment selection, `confirm=true`, `expectedRecipientCount` from `recipient_count`, and `targetsHash` from `targets_hash`. |
| `mautic_delete_record` with `confirm=false` | `mautic_delete_record:<type>:<id>` | SHA-256 of the PHP JSON encoding of `[plan, name]` | Repeat the same type and ID with `confirm=true` and `expectedName` from `name` in the legacy result. |
| `mautic_merge_contacts` with `confirm=false` | `mautic_merge_contacts:<winnerId>:<loserId>` | SHA-256 of the PHP JSON encoding of `[plan, loser.id]` | Repeat the same winner and loser IDs with `confirm=true`, `expectedLoserId` from `loser.id` and `mergeHash` from `merge_hash`. |

Bind a card to the originating connector, connection, interaction and preview call, using both
`plan` and `planHash`. Read apply values from the original call and its legacy result.
Delete checks the name. Merge checks the loser ID and the hash of the ordered pair. Neither checks for changes to other fields. The dedicated send preview tool checks whether the caller can
view recipients. The send tool with `confirm=false` checks whether the caller can edit them.

The JSON result remains in `structuredContent` and `content[0].text`. A host that ignores
the metadata or sees an unknown version can show the same presentation from `content[1].text`.
Recipient samples contain IDs only. Blocked previews, apply refusals and successful applies
carry no approval card. Preview and refusal audit rows follow the existing audit policy.

In attended mode, the host handles confirmation before making the explicit apply call.
Declining or dismissing requires no tool call. There is no MCP elicitation request, response key
or elicitation capability requirement. In unattended mode `requiresApproval` is false,
the text omits the question and buttons, and callers still verify the preview and supply
the original confirmation arguments. The server rechecks scopes, operator settings, Mautic
permissions and existing apply safeguards in either mode.

## Sending (`Tools/SendTools.php`)

1. `plan()` builds the recipient list and blockers for either contacts or the email's own segments. Contacts must be viewable (preview) or editable (send) by the user; segments additionally need `lead:leads:viewother`/`editother`.
2. The plan excludes invalid addresses, prior sends, and Do Not Contact (the operator override applies only to direct sends). Segment planning uses Mautic's pending-leads query, which also applies exclusions such as topic opt-outs, excluded segments, and queued messages. Selection follows the requested segment order and ascending contact ID within each segment, with one cap across unique recipients.
3. `mautic_send_email` without `confirm=true` returns the preview. On confirmation, the server rebuilds the plan and checks the count and a hash of the email ID, revision, content, sender and header settings, category, effective DNC policy, selection, and all resolved recipient IDs and addresses. It calls Mautic's `EmailModel::sendEmail` with explicit recipient rows. Each segment batch rechecks current eligibility and addresses against those rows, so exclusions can shrink the batch without bringing in replacements. Delivery preserves segment attribution. The tool honors frequency limits with zero retry attempts and discards the resulting queue entries, since Mautic's frequency queue reloads the address at delivery time.
4. `mautic_send_email` carries `_meta["anthropic/requiresUserInteraction"]`, so Claude Code prompts a person on every call. Server-side checks above do not depend on the client.
5. Confirmed sends and sends blocked after `confirm=true` are audited (mode, `targets_hash`, ids, counts, cap, whether the DNC override was on). Previews and `confirm=false` calls are audited as `send_preview` rows (mode, capped target ids, `targets_hash`, count, blockers) and do not count against the hourly limit; permission refusals are audited as `refusal` rows. The `targets_hash` links a send to its preview.
6. The send result and audit account for each confirmed recipient. A surviving Mautic email stat counts as sent, a returned error counts as failed, and a frequency deferral counts as queued when the call created and removed the entry or Mautic already had an unsuccessful entry with retries left. Remaining confirmed recipients count as skipped, including recipients removed by delivery-time exclusions and those with exhausted or completed queue rows. Direct sends also report the preview's `excluded` contacts separately. The audit's `budget_count` charges recipients submitted to Mautic, excluding reported errors and deferrals discarded by this call. If delivery throws, the audit records the error and charges the full confirmed plan. Previews expose the hourly usage as `sent_last_hour`, using `sent` for audit rows that predate `budget_count`.

### Email outside the send tier

Campaign steps added to running campaigns, contacts entering running campaigns through segment membership, and published point triggers can also cause email. They are guarded by `dryRun` with `live_effects`, OAuth scopes and the live-edit switch (off by default), not by the send tier.

## Insight tools (`Tools/InsightTools.php`)

Read-only SQL: segment summary, duplicate finder (column whitelist, needs `lead:leads:viewother`), campaign health. Limits are clamped server-side.

The duplicate finder counts normalized values across the newest 500,000 contacts, selects groups by descending count then value, and ranks IDs in the selected groups in the same SQL statement. It returns the first 100 IDs per group as integers and sets `contact_ids_truncated` when the count exceeds that cap.

## Testing

`tests/functional/*.sh` install the plugin into a real Mautic 7.2 and drive it over HTTP: gating, scopes and roles, flows run by Mautic's cron, insights, sending (null mailer, delivery checked in `email_stats`), and the served surface (`surface.sh`). CI runs them on PHP 8.4 and 8.5.

`run.sh` covers session-based `2025-06-18` and stateless `2026-07-28` requests. `stateless.sh` lists tools, reads a synthetic contact, and checks that a read-only token gets a write-scope denial. It sends per-request protocol metadata without an initialization handshake or session ID.

## Deviations from the IntellectIT MCP server standard

See `SCOPING.md` section "Exceptions" (APPROVED and PENDING entries) and "Open gaps". Tool-surface size, tool-name prefix and stateful sessions are inherited from upstream and are pending the owner's decision.

## Caller mode and errors

`intellectit_mcp_caller_mode` (`attended` default, `unattended`) selects the instructions and whether `mautic_send_email` asks a person; policy is unchanged. Refusals are `[CODE] message (ref <id>)` from `Service/McpError.php`; the ref is also in the audit details of the same call. See SCOPING.md exceptions 9 and 10.
