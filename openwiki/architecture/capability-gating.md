---
type: "Reference"
title: "Capability gating, scopes and operator settings"
openwiki_generated: true
verified:
  - by: openwiki/0.9.0
    at: 2026-12-15T17:29:21.312Z
sources:
  - id: openwiki-source-b0ee022fd73f8d5b24347cb4
    resource: repo://Config/config.php
  - id: openwiki-source-956f5a7fdd7f31c862242b7e
    resource: repo://Service/ApprovalPreview.php
  - id: openwiki-source-a2af3984c50b24fce6f0ca5e
    resource: repo://Service/EmailLayouts.php
  - id: openwiki-source-a7de9e38c7aea9f08224a222
    resource: repo://Service/McpScopes.php
  - id: openwiki-source-ebf7ea8a3de0c62b2477868b
    resource: repo://Service/McpServerFactory.php
  - id: openwiki-source-7b5e0c066a5b00da09e10f59
    resource: repo://Tools/ContactTools.php
  - id: openwiki-source-0f41fe64ef5e38b0983ba682
    resource: repo://Tools/PointTools.php
  - id: openwiki-source-b62789ed0a500ad97db89e1b
    resource: repo://Tools/ReadTools.php
  - id: openwiki-source-c265c2fb8ccffcd324dccbfa
    resource: repo://Tools/WriteTools.php
generated: { by: "openwiki/0.9.0", at: "2026-12-15T17:29:21.312Z" }
---


# Capability gating, scopes and operator settings

This page owns the gating facts (parameter names, defaults, hidden-group mapping, scope mapping and registration conditions); the [destructive operations](../tools/destructive-operations.md) and [engagement reporting](../tools/engagement-reporting.md) pages link here instead of restating them.

Access to a tool is decided by three independent layers, all of which must allow it:

1. **Operator switches** (Mautic parameters): decide which tools are *registered* at all. A tool that is not registered is absent from `tools/list` and cannot be called.
2. **OAuth scopes** on the access token: enforced per tool by the transport (see [server-and-request-flow.md](server-and-request-flow.md)).
3. **The Mautic role** of the token's user, checked inside each tool (see [server-and-request-flow.md](server-and-request-flow.md#user-context-and-permissions)).

## Operator parameters

Defaults are declared in `Config/config.php`; operators override them in `config/local.php`.

| Parameter | Default | Meaning |
|---|---|---|
| `intellectit_mcp_allow_write` | `false` | Register the write and contact-write tools |
| `intellectit_mcp_caller_mode` | `attended` | `unattended` changes instructions and removes the human-prompt hint (see below) |
| `intellectit_mcp_allow_destructive` | `false` | Register delete and merge |
| `intellectit_mcp_allow_send` | `false` | Register the two send tools |
| `intellectit_mcp_allow_segment_send` | `false` | Allow segment targets in sends |
| `intellectit_mcp_send_max_recipients` | `100` | Per-call recipient cap |
| `intellectit_mcp_send_max_per_hour` | `500` | Rolling hourly recipient cap, `0` = no limit |
| `intellectit_mcp_send_ignore_dnc` | `false` | Also email Do Not Contact contacts on direct contact sends |
| `intellectit_mcp_page_limit` | `50` | Maximum items returned by the contact, segment, email and campaign list and search tools |
| `intellectit_mcp_live_campaign_edits` | `false` | Allow edits of running campaigns and published point triggers |
| `intellectit_mcp_hidden_groups` | `[]` | Tool groups to hide |
| `intellectit_mcp_allowed_origins` | `[]` | Exact `http://` or `https://` browser origins allowed by CORS on `/mcp`; empty disables cross-origin browser access (see [server-and-request-flow.md](server-and-request-flow.md#transport-middleware-and-token-validation)) |

Enforcement of the send parameters is described in [tools/email-sending.md](../tools/email-sending.md). The page limit is read only in `Tools/ReadTools.php` (see [tools/contacts-segments-companies.md](../tools/contacts-segments-companies.md#reading) for the tools it caps). The live-edit switch is checked in `Tools/WriteTools.php` (campaign flows, see [tools/campaign-flows.md](../tools/campaign-flows.md)) and `Tools/PointTools.php` (published triggers, see [tools/scoring-stages-projects.md](../tools/scoring-stages-projects.md)).

Boolean parameters are parsed with `FILTER_VALIDATE_BOOLEAN`, so environment-style strings such as `"true"` work.

## Scopes

`McpScopes` declares the scopes to the authorization server (the kopexa OAuth bundle):

| Scope | Opt-in | Purpose |
|---|---|---|
| `mcp:read` | no (default scope) | Read tools |
| `mcp:write` | no | Drafts and campaign flows, point groups/actions/triggers, stages, projects |
| `mcp:contacts:write` | no | Contacts, companies, segments, contact fields, contact points and stage |
| `mcp:send` | yes | Send tools |
| `mcp:destructive` | yes | Delete and merge |
| `mcp:campaigns:live` | yes | Changes to running campaigns |

`McpScopes::REGULAR` is read, write and contacts-write: the scopes a client normally holds (the opt-in ones are excluded).

### Tool to scope mapping

`McpServerFactory` builds a `ScopePolicy` whose default is `mcp:read`. Tools in its `WRITE_TOOLS` list require `mcp:write`, `CONTACT_TOOLS` require `mcp:contacts:write`, `SEND_TOOLS` (`mautic_preview_email_send`, `mautic_send_email`) require `mcp:send`, and `DESTRUCTIVE_TOOLS` (`mautic_delete_record`, `mautic_merge_contacts`) require `mcp:destructive`. Note that `mautic_preview_email_send` needs the send scope even though it only reads. `mcp:campaigns:live` is not part of the transport policy: it is checked inside the tools that edit running campaigns or published triggers via `McpUserContext::hasScope`.

## Registration rules

`McpServerFactory::server()` walks one table of tool rows and computes, per tool, an `$enabled` flag from the following ordered conditions:

```mermaid
flowchart TD
    D["Is the tool in DESTRUCTIVE_TOOLS"]
    S["Is the tool in SEND_TOOLS"]
    G["allow_write on, or the tool is outside WRITE_TOOLS and CONTACT_TOOLS"]
    L["GrapesJsBuilder class exists and EmailLayouts::hasAny"]
    H["Tool not in any hidden GROUPS list"]
    R["Tool registered, with requiresUserInteraction meta unless unattended"]
    X["Tool not registered and not listed"]
    D -->|no| S
    D -->|"yes, allow_destructive off"| X
    D -->|"yes, allow_destructive on"| H
    S -->|no| G
    S -->|"yes, allow_send off"| X
    S -->|"yes, allow_send on"| H
    G -->|no| X
    G -->|yes| L
    L -->|"no, and the tool is a LAYOUT_TOOLS member"| X
    L -->|yes| H
    H -->|no| X
    H -->|yes| R
```

*Each tool row passes through the destructive, send, write, layout-presence and hidden-group checks in order; any failing check keeps the tool out of `tools/list`.*

- Destructive tools: only if `intellectit_mcp_allow_destructive`.
- Send tools: only if `intellectit_mcp_allow_send`.
- Every other tool in `WRITE_TOOLS` or `CONTACT_TOOLS` (the `$gated` list): only if `intellectit_mcp_allow_write`. All read tools — including the reporting tools `mautic_report_engagement` and `mautic_get_email_stats`, now plain read-only rows — are always registered.
- Layout tools (`mautic_list_email_layouts`, `mautic_create_email_from_layout`, `mautic_update_email_layout`) are additionally dropped unless the GrapesJsBuilder entity class exists (`class_exists(GrapesJsBuilder::class)`) **and** at least one installed theme ships `mcp/blocks.json` (`EmailLayouts::hasAny`, a cheap glob check without parsing). See [tools/destructive-operations.md](../tools/destructive-operations.md).
- Tools of a hidden group are dropped.

`mautic_setup_status` is always registered; it is restricted by role instead (see [operations/setup.md](../operations/setup.md)).

Because the send and destructive switches are tested separately from `allow_write`, enabling sending does not enable the write tools, and vice versa. `intellectit_mcp_caller_mode` plays no part in registration; it only changes presentation (below).

## Hidden groups

`intellectit_mcp_hidden_groups` accepts an array or a string split on commas and whitespace; names are lower-cased and unknown ones ignored (`parseHiddenGroups`). The `GROUPS` constant maps the four known groups to their tool lists: `points` (12 point-group, point-action, point-trigger and point-adjustment tools), `stages` (4 stage tools), `projects` (5 project tools) and `companies` (4 company tools). A hidden group removes its tools from the list and the corresponding sentences from the server instructions (the companies group also removes the mention from the reading and contacts lines, and `mautic_report_engagement` refuses company reporting dimensions with `BLOCKED_BY_POLICY` — see [tools/engagement-reporting.md](../tools/engagement-reporting.md)). Hiding is also enforced past registration: `mautic_upsert_contacts` rejects rows carrying `points` or `stage` when those groups are hidden, even if a different tool could reach the same data.

## Attended and unattended mode

`intellectit_mcp_caller_mode` equal to `unattended` has two effects:

- The server instructions are different: the approval sentence ("Obtain user approval of the preview before applying changes") is replaced with "Unattended: never ask a person. Check previews against your task."
- The `anthropic/requiresUserInteraction` tool meta, otherwise attached to `mautic_delete_record`, `mautic_merge_contacts` and `mautic_send_email`, is passed as `null` at `addTool`, so clients do not prompt a person.

`ApprovalPreview::requiresApproval()` inverts the same parameter for result rendering: in attended mode, destructive and send previews embed an approval question alongside the effect summary.

It does not relax any switch, scope, role or confirmation requirement: the confirmation arguments (`confirm`, `expectedRecipientCount` and the rest) are still checked by the tools in both modes (see [destructive operations](../tools/destructive-operations.md) and [email sending](../tools/email-sending.md)).

## Tool annotations

Read tools are annotated read-only and closed-world; create tools are non-destructive; tools that replace or remove state (for example segment update, set campaign steps, remove step) carry `destructiveHint`. Tools that can reach contacts or trigger mail carry `openWorldHint`. These annotations are hints to the client, not enforcement.
