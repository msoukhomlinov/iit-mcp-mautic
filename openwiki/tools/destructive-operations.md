---
type: concept
title: Destructive operations and approval previews
description: How mautic_delete_record and mautic_merge_contacts preview and confirm irreversible changes (expectedName, expectedLoserId, mergeHash) through the shared ApprovalPreview service with audit-after-success semantics, and how the brand email layout tools render theme block libraries (mcp/blocks.json) into MJML and HTML emails.
tags: [destructive, delete, merge, approval, preview, layouts, email, mjml]
verified:
  - by: openwiki/0.9.0
    at: 2026-12-15T17:29:21.312Z
sources:
  - id: openwiki-source-956f5a7fdd7f31c862242b7e
    resource: repo://Service/ApprovalPreview.php
  - id: openwiki-source-a2af3984c50b24fce6f0ca5e
    resource: repo://Service/EmailLayouts.php
  - id: openwiki-source-ebf7ea8a3de0c62b2477868b
    resource: repo://Service/McpServerFactory.php
  - id: openwiki-source-c278cb26005830daa0ce36b9
    resource: repo://tests/functional/approval.sh
  - id: openwiki-source-397e22eeb162baf6a2e4be04
    resource: repo://tests/functional/destructive.sh
  - id: openwiki-source-ee6046059a2dfa01454dd9df
    resource: repo://Tools/DestructiveTools.php
  - id: openwiki-source-75229f8d0d8ab099b1d24b9d
    resource: repo://Tools/LayoutTools.php
generated: { by: "openwiki/0.9.0", at: "2026-12-15T17:29:21.312Z" }
---

# Destructive operations and layouts

This page owns the confirmation protocol of the two irreversible tools and how their previews flow through the shared approval-preview service, plus the layout discovery and rendering mechanism. Registration switches, scopes and defaults live in [capability-gating.md](../architecture/capability-gating.md).

## Destructive operations

`Tools/DestructiveTools.php` holds `mautic_delete_record` and `mautic_merge_contacts`, registered only when the operator switch `intellectit_mcp_allow_destructive` is on and the token has scope `mcp:destructive` (see [capability-gating.md](../architecture/capability-gating.md)). Both follow a two-step protocol: a call without `confirm=true` changes nothing and returns a preview; the real call must repeat the call with `confirm=true` plus an echo of values taken from the preview — `expectedName` for delete, and `expectedLoserId` plus the preview's `mergeHash` for merge.

### Delete

`deleteRecord` accepts `type` (one of contact, company, segment, email, campaign) and an `id`. Per type it selects the Mautic model, the permission base (`lead:leads`, `lead:lists`, `email:emails`, `campaign:campaigns`) and an impact query. It then:

1. Loads the entity and fails with "not found" if missing.
2. Requires the `delete` permission on that entity via `McpUserContext::requireEntityAccess`.
3. Computes a display name (a contact's email, falling back to its full name; otherwise the entity name) and impact counts via direct `COUNT(*)` queries in the private `counts()` helper, honouring `MAUTIC_TABLE_PREFIX`. Impacts cover e.g. emails received and memberships for a contact, or campaigns and emails using a segment.
4. Computes blockers: a published email or campaign must be unpublished first; a segment used by a campaign or email cannot be deleted; an email used by a campaign step cannot be deleted (otherwise Mautic would leave the step pointing at nothing).

The preview contains `type`, `id`, `name`, `impact`, `blockers` and `can_delete` (`true` only when the blocker list is empty). With `confirm=true`:

- If blockers exist, a `delete_blocked` audit entry is written and the call fails with a message whose text classifies as `BLOCKED_BY_POLICY`.
- If `expectedName` is missing or differs from the preview `name`, the call fails with the `McpError::CONFIRM_REQUIRED` code and an error message that spells out the expected name.
- Otherwise the model's `deleteEntity` runs first, and a `delete` audit entry with name and impact is written afterwards via the non-fatal `auditAfter()` helper (see below).

### Merge

`mergeContacts(winnerId, loserId, confirm, expectedLoserId, mergeHash)` rejects identical ids, loads both contacts, and requires `edit` on the winner and `delete` on the loser. The preview lists a summary of both contacts, `points_after` (the sum of both), and `fields_differ`: fields where both sides are non-empty and differ (`id` and `points` are skipped). The preview also carries a `merge_hash`, computed by `ApprovalPreview::mergeHash($winnerId, $loserId)`, a SHA-256 pin over the plan string `mautic_merge_contacts:<winnerId>:<loserId>` and the loser id — it binds the confirmation to exactly this pair. The note states that Mautic keeps the value of the more recently modified contact. With `confirm=true`, `expectedLoserId` must equal `loserId` **and** the passed `mergeHash` must match the preview's `merge_hash` (compared with `hash_equals`); otherwise `CONFIRM_REQUIRED` is raised. The functional test proves the pair binding: reusing a merge hash from a different winner/loser pair, or omitting it, is refused and leaves all contacts untouched, and a stale hash whose loser has since been merged away is refused as `NOT_FOUND`. Once confirmed, `ContactMerger::merge($winner, $loser)` runs (the loser is deleted) and then a `merge` audit entry is written (naming the loser and its email).

### Audit-after-success semantics

Both tools call the irreversible step **before** writing their success audit row, and the audit write is deliberately non-fatal: `auditAfter()` catches any `\Throwable` from the audit insert, logs it, and appends `audit: failed` to the tool result instead of failing the call — a successful delete or merge must not turn into an error, because the client would then retry an operation that already happened. Conversely, a failed destructive step writes no delete audit row at all: `tests/functional/destructive.sh` installs a `BEFORE DELETE` trigger on `leads` that raises SQLSTATE `45000`, and asserts that the confirmed delete then fails with error code `-32603`, the contact survives, and the audit log contains zero delete rows for it (issue #47). A blocked delete behaves the same way on the audit side: the test for a published email asserts `BLOCKED_BY_POLICY`, the email survives, and no delete audit row is written.

## Shared approval previews

When a preview call without `confirm=true` has no blockers (`can_delete`) / is sendable (`can_send`), the destructive tools do not return the raw array: they hand it to `Service/ApprovalPreview.php`, which wraps it in a `CallToolResult` with the raw preview as `structuredContent` and a second text block plus a result meta card under the key `intellectit-mautic/approvalPreview`. The same service is used by `Tools/SendTools.php` (`mautic_preview_email_send` and `mautic_send_email`), so all three tools advertise the identical card shape; the shared mechanism itself is described in [server-and-request-flow.md](../architecture/server-and-request-flow.md) and [capability-gating.md](../architecture/capability-gating.md).

- **Plan id and pin.** Each card carries a `plan` string naming the operation and its targets: `mautic_delete_record:<type>:<id>`, `mautic_merge_contacts:<winnerId>:<loserId>`, or `mautic_send_email:<emailId>`. The `planHash` is a SHA-256 pin (`hashPin()`) over the plan plus a proof value: the previewed record `name` for delete, the loser id for merge (the same value the merge tool exposes as `merge_hash` in its preview). The send preview's `planHash` equals its `targets_hash` from the preview data, which is how [email-sending.md](email-sending.md) confirms a send against the preview it showed.
- **Presentation.** In attended mode the card includes a `presentation` block (`v: 1`, `origin: connector_preview`) with a yes/no question ("Delete contact?", "Merge contacts?"), the effect, fact rows and approve/decline buttons; the second text block reproduces the same lines as plain text. In unattended mode (`requiresApproval()` returns false) the card still ships, but with `requiresApproval: false`, without the question and options, and the tool's next-step message tells the caller to check the preview against its task instead of showing it to a person.
- **Declared operations.** Each card lists the writes it would perform. Merge lists `mautic_merge_contacts` (combine activity, profile values, tags and points into the winner) and then `mautic_delete_record` (delete the loser), in that order; delete lists one `mautic_delete_record` write. Send lists one `mautic_send_email` write plus a `mautic_discard_send_deferrals` write per delivery batch.
- **Display only.** ApprovalPreview never executes anything: it is explicitly display-only and the real calls still check the tool's own confirmation arguments (`expectedName` / `expectedLoserId` + `mergeHash` / `expectedRecipientCount` + `targetsHash`).
- **Blocked previews are not approval-eligible.** When blockers exist, the preview without `confirm` returns the raw array with a "resolve the blockers" message and no approval card, and `can_delete` is false.

<!-- openwiki: mermaid parse failed and this diagram was converted to a text fence so it does not break rendering. Fix the diagram source and restore the mermaid fence. Parser error: Heuristic: a semicolon inside a label breaks rendering; rephrase the label. -->
```text
flowchart TD
    A["call without confirm=true"] --> B{"entity loaded, delete permission, blockers computed"}
    B -->|"blockers exist"| C["raw preview, can_delete false, no approval card"]
    B -->|"no blockers"| D["ApprovalPreview::delete or merge wraps preview"]
    D --> E["CallToolResult: structured preview plus approval card meta"]
    E --> F["person approves, calls again with confirm=true and echo values"]
    F --> G{"expectedName matches, or expectedLoserId and mergeHash match"}
    G -->|"no"| H["CONFIRM_REQUIRED error, nothing changed"]
    G -->|"yes"| I["deleteEntity or ContactMerger::merge runs"]
    I --> J["audit entry written after success; a failed audit write only appends audit=failed"]
```

Both calls without confirm and the refused confirms stay display-only: the functional test asserts that previews and refusals leave the fixture contacts, emails and delivery queues unchanged.

### Approval-registry coverage

The functional test `tests/functional/approval.sh` asserts the cross-tool contract. The set of tools in `tools/list` whose meta has `anthropic/requiresUserInteraction == true` is exactly `mautic_send_email`, `mautic_delete_record` and `mautic_merge_contacts`, and the `operations[0].op` of the cards for `mautic_preview_email_send`, `mautic_send_email` and `mautic_delete_record` / `mautic_merge_contacts` covers that same set sorted, so every approval-capable tool has preview coverage. It also checks that `mautic_send_email` and `mautic_preview_email_send` produce byte-identical approval cards with `planHash == targets_hash`, that merge's write order is `["mautic_merge_contacts", "mautic_delete_record"]`, that no card, presentation or text leaks contact addresses (`@example.com`), that refused confirms (`isError` results) carry no card, and that in `unattended` mode the card has `requiresApproval == false` and its text starts with the effect without an "Options:" prompt.

The `anthropic/requiresUserInteraction` meta is dropped by `McpServerFactory` in unattended mode, matching `requiresApproval()`; the confirmation protocol is unchanged either way (see [capability-gating.md](../architecture/capability-gating.md#attended-and-unattended-mode)).

## Brand email layouts

The layout tools (`mautic_list_email_layouts`, `mautic_create_email_from_layout`, `mautic_update_email_layout`) are registered only when the GrapesJsBuilder plugin is installed (`class_exists(GrapesJsBuilder::class)`) **and** at least one theme ships `mcp/blocks.json`; `McpServerFactory` computes that gate as `hasLayouts` and hides all three tools otherwise — the registration-gating mechanism itself is described in [capability-gating.md](../architecture/capability-gating.md). `EmailLayouts::hasAny` globs `<themes path>/*/mcp/blocks.json` without parsing the files, so the check stays cheap. The tools also fail at runtime if the conditions disappear: `LayoutTools::theme()` refuses to run when the GrapesJsBuilder entity class is missing or no theme with layouts is installed.

### Library loading

`EmailLayouts::all()` parses each file once per service instance and keeps a library only if it is a JSON array with `version` equal to `1` and has `panels`, `mjml` and `html` keys. Libraries are keyed by theme directory name and sorted by name. `library($theme)` fails with a message listing available themes when the theme is unknown.

`describe($theme)` returns the theme description, `slot_types` (as `field_types`), each panel's description and its areas with element descriptions and slots (as `fields`), and `placeholder_images` with `{{asset:path}}` expanded to absolute theme asset URLs.

### Rendering

`render($theme, $layout)` takes a list of panels, each `{"type": <panel>, "<area>": [elements]}`:

- An empty layout is rejected. Unknown panel types, unknown areas and unknown element types are errors that name the valid choices.
- For each panel the library's MJML and HTML fragments are assembled from `parts` interleaved with element templates, with `mjml.gap` / `html.gap` between panels. Both outputs are built from the same layout so they stay equivalent. The HTML is needed because Mautic only compiles MJML in the browser.
- Element slots are validated: unknown fields are errors and every slot except `alt` is required. Values are escaped by slot type: `html` is sanitised, `url` and `image` are URL-checked, anything else is HTML-escaped. Templates are filled by replacing `{{name}}` placeholders.
- URL rules: links must be `https://`, `mailto:` or a Mautic token such as `{doi_link}`; images must be `https://` or start with the configured `site_url`.
- Inline HTML is parsed with DOM and rebuilt using an allow-list of tags (`b strong i em u a br p ul ol li span`). Other tags are dropped but their text is kept; `a` keeps only a valid `href`, otherwise only its content.
- The result has `mjml` (library open + panels + close), `html` (panel HTML substituted into the document at the `<!--kx:content-->` marker) and `text`, a plain-text rendition of the HTML with link targets in parentheses.

### Tools

`Tools/LayoutTools.php`: `mautic_create_email_from_layout` and `mautic_update_email_layout` require scope `mcp:write`, while `mautic_list_email_layouts` is not in the write list and so needs only `mcp:read` (see [capability-gating.md](../architecture/capability-gating.md#tool-to-scope-mapping)).

- `mautic_list_email_layouts` needs email view permission (own or other) and returns the `describe` output for every theme. It is gated only by `hasLayouts`, so it stays listed even when the operator switches are off; `tests/functional/layouts.sh` proves it lists the fixture theme with `intellectit_mcp_allow_send` and `intellectit_mcp_allow_destructive` both false.
- `mautic_create_email_from_layout` needs `email:emails:create`. `panels` is schema-limited to between 1 and 20 items, and name and subject to 1–191 characters. The theme defaults to the first available theme. The email is created **unpublished**, with the theme as its template, the rendered HTML as custom HTML, the plain-text part, language defaulting to the Mautic `locale` parameter, `type` `segment` mapped to a list email and `template` otherwise, and any given segments (each needing view access) attached. A topic is applied through `EmailTopics`. The email save and the MJML store run in one transaction: the MJML is stored in the GrapesJS builder entity so the email opens in Mautic's builder. An audit entry is written.
- `mautic_update_email_layout` requires edit access and refuses emails that are published or have been sent; it replaces the content, and optionally the subject, preheader and topic. The theme defaults to the email's current template if that theme has layouts.

Both write tools return the email id, subject, theme, published state, a Mautic view URL and a preview URL built from `site_url`, plus the email's topic fields from `EmailTopics::describe`.

`tests/functional/layouts.sh` also pins the sanitising behaviour end to end: a hostile slot payload (`<script>`, a `javascript:` link, quote-breaking text) is stripped or escaped in both stored outputs — the MJML in `bundle_grapesjsbuilder.custom_mjml` and the HTML in `emails.custom_html` — and `javascript:` or quote-breaking URLs are refused outright with a URL-validation error before anything is created.
