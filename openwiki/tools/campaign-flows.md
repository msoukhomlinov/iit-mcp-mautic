---
type: feature
title: Campaign drafts, flows and email drafts
description: How the write tools create email and campaign drafts and edit campaign flows through CampaignFlowBuilder, including the per-campaign advisory lock, the running-campaign guard, live_effects, dry runs and the campaign health check.
tags: [campaigns, emails, write-tools, live-effects]
verified:
  - by: openwiki/0.9.0
    at: 2026-12-15T17:29:21.312Z
sources:
  - id: openwiki-source-98e77bc762b4edb67646cf7a
    resource: repo://Service/CampaignFlowBuilder.php
  - id: openwiki-source-d4a5553ac5ecda0adf437f1c
    resource: repo://Service/FormDescriber.php
  - id: openwiki-source-b9b32337beb078abd1aa2992
    resource: repo://tests/functional/core.sh
  - id: openwiki-source-b7b1774f8a4a8ca37352b53d
    resource: repo://Tools/InsightTools.php
  - id: openwiki-source-b62789ed0a500ad97db89e1b
    resource: repo://Tools/ReadTools.php
  - id: openwiki-source-c265c2fb8ccffcd324dccbfa
    resource: repo://Tools/WriteTools.php
generated: { by: "openwiki/0.9.0", at: "2026-12-15T17:29:21.312Z" }
---

# Campaign drafts, flows and email drafts

These tools sit behind the write tier and the `mcp:write` scope; see [../architecture/capability-gating.md](../architecture/capability-gating.md) for the switches and scopes. Draft tools live in `Tools/WriteTools.php`, flow logic in `Service/CampaignFlowBuilder.php`, and `Tools/ReadTools.php` exposes the flow in the same shape back to the assistant.

## Email drafts

- `mautic_create_email_draft` requires the `email:emails:create` permission and either `html` or `copyFromId`. Name and subject are limited to 1 to 191 characters. Type is `segment` (stored as Mautic type `list`) or `template`; the default is the original's type for a copy, otherwise `template`. New emails use Mautic's `mautic_code_mode` template with the HTML as custom HTML, and the locale parameter as default language.
- Drafts are always created **unpublished**; a human publishes them in Mautic.
- A copy (`copyFromId`) needs view access to the source (any status). It is a shallow clone given fresh collections via reflection: **no segments or excluded segments are carried over**, attachments are kept, the publish window is cleared, and the topic is kept when `topic` is empty. Passing new `html` replaces the content and clears the copied plain text.
- `mautic_update_email_draft` only changes emails that are unpublished **and** never sent (`getSentCount(true)`); otherwise it refuses and points to copying. Omitted fields stay unchanged; `segmentIds` replaces the segment list.
- Topics are applied through `EmailTopics` (name or ID, see `mautic_list_email_topics`).
- `mautic_send_test_email` (self-only test send) is described in [email-sending.md](email-sending.md#test-email).

Real recipient sends are a separate tier: [email-sending.md](email-sending.md).

## Campaign drafts

`mautic_create_campaign_draft` requires `campaign:campaigns:create` and at least one segment (the campaign source); it creates an **unpublished** campaign with those segments and a canvas node showing the segment source. `mautic_update_campaign_draft` changes name, description and segments (a replace), and refuses any published campaign. A flow cannot be saved on a campaign without a source (segments or forms): a real save fails, while a dry run reports `save_blocked_because: no_source`.

## Flow tools

All four flow write tools (`mautic_set_campaign_steps`, `mautic_update_campaign_step`, `mautic_add_campaign_step`, `mautic_remove_campaign_step`) go through the private `WriteTools::applyFlow`, which:

1. Takes a MySQL advisory lock `GET_LOCK(name, 10)` whose name includes an md5 of the database name plus the table prefix and the campaign ID, so edits to one campaign are serialised and two Mautic instances sharing a server do not block each other. The lock is taken **before** the entity is read, so concurrent edits cannot build on stale steps; the lock is always released afterwards (a failed release is swallowed). If the lock is not obtained within 10 seconds it refuses with `BLOCKED_BY_POLICY` ("Another edit of this campaign is in progress").
2. Loads the campaign and requires edit access on it.
3. Reads the current flow via `CampaignFlowBuilder::currentSteps` and lets the tool's closure build the new step list (replace, patch one step, append one step, or remove one leaf step).
4. Verifies every email used by `email.send` and `email.send.to.user` steps exists, is viewable by the user, and is a **template** email (segment emails, stored as `list`, cannot be sent by campaigns).
5. Applies the running-campaign guard (below).
6. Calls `CampaignFlowBuilder::applySteps` and writes an audit row (added, changed and removed keys) unless it was a dry run.

| Tool | Behaviour |
|---|---|
| `mautic_set_campaign_steps` | Replaces the complete flow; steps left out are removed (`allowDeletions`, optional `redirects`) |
| `mautic_update_campaign_step` | Changes name, wait or properties of one step (other properties merge over the stored ones) |
| `mautic_add_campaign_step` | Adds one step; a numeric key is rejected up front (new steps need non-numeric keys) |
| `mautic_remove_campaign_step` | Removes a step with no children; `confirm` is passed as the deletion permission, `redirectTo` names where waiting contacts continue |

`mautic_get_campaign` (read tier) returns the flow through `currentSteps` in the format `mautic_set_campaign_steps` accepts, plus per-step executed/scheduled contact counts; the write tools strip `kind` and `contacts` from those steps before rebuilding, so the round trip changes nothing. `mautic_campaign_step_types` (read tier, `Tools/ReadTools.php`) lists the available step types grouped into actions/decisions/conditions, from Mautic's event collector so plugin-provided types appear; with a `type` it describes that type: its properties, which kinds may follow (`allowed_after`) and whether it has yes/no paths.

### Step model

A step has a `key`, `type`, optional `parent`, `path` (`yes`/`no` for decisions and conditions), `wait` (`{interval, unit}` with unit one of `i h d m y`, or `{at}`; not applicable to decisions) and `properties`. Keys of existing steps are their numeric Mautic event IDs; a numeric key that does not exist is an error, so new steps need non-numeric keys. The type of an existing step cannot change. Parents must be listed before their children. A flow has between 1 and 100 steps (`MAX_STEPS`).

Connection rules are enforced in `checkConnection` the way Mautic's campaign builder does: a step type's `connectionRestrictions` can forbid being a first step or being followed after certain kinds; a decision cannot directly follow a decision; `path` is required after a decision or condition and forbidden elsewhere; and the **"no" path of a decision requires a wait** (how long to wait for the contact to act). `wait.at` is interpreted in the signed-in user's timezone (else the Mautic default timezone).

### Building and validation

`CampaignFlowBuilder` applies a flow as a diff, as Mautic's API does: existing keys update in place and keep ID and contact history; new keys create steps; omitted steps are deleted. Each step is submitted through the step type's own Symfony form (`EventType`), so properties are validated and normalised as in the UI — including plugin-provided step types — and form errors are reported through `FormDescriber::errors()`. `FormDescriber` also describes a step type's property fields for `mautic_campaign_step_types`. Tag fields (`lead_tag`) accept tag **names**: the builder resolves them to IDs, creating missing tags on a real save and reporting them as `tags_to_create` in a dry run; reads map stored IDs back to names. Events and canvas layout are written with `CampaignModel::setEvents()` and `setCanvasSettings()` in one database transaction (rolled back on failure), with the tree laid out one row per depth so the result opens in Mautic's campaign builder. The result lists `changes` as added, changed, unchanged and removed (removed steps carry the scheduled/executed contact counts and redirect target), and returns the new `steps` after a real save.

```mermaid
flowchart TD
  SET["set/update/add/remove step tool"] --> LOCK["GET_LOCK per campaign (10 s)"]
  LOCK --> LOAD["load campaign, require edit"]
  LOAD --> BUILD["currentSteps + tool closure"]
  BUILD --> EMAIL["check step emails exist, viewable, template type"]
  EMAIL --> GUARD{"campaign published?"}
  GUARD -- "live edits off or no mcp:campaigns:live" --> DRY{"dry run?"}
  DRY -- yes --> NOTE["report live_effects.save_allowed=false"]
  DRY -- no --> REJECT["error (refusal message)"]
  GUARD -- allowed --> APPLY["applySteps: validate tree, submit step forms, diff"]
  NOTE --> APPLY
  APPLY --> BLOCK{"no source, or delete on published without allowDeletions?"}
  BLOCK -- "dry run" --> REASON["save_blocked_because"]
  BLOCK -- "real save" --> FAIL["error"]
  BLOCK -- ok --> TX["setEvents + setCanvasSettings in one transaction"]
  TX --> AUDIT["audit row unless dry run"]
```

*The applyFlow pipeline: the guard's refusal still produces a dry-run result with `save_allowed`, so an assistant can see what saving would need before retrying.*

### Running (published) campaigns

For a published campaign:

- Steps may be added and changed but **not moved** (parent or path change is refused): contacts are already on their way through the tree, and moving would change paths under their feet.
- Deleting steps needs `allowDeletions`; a dry run reports `save_blocked_because: needs_allow_deletions` instead of failing. `redirects` must name steps that are kept.
- A real save needs both the operator switch `intellectit_mcp_live_campaign_edits` and the token scope `mcp:campaigns:live` (checked in `applyFlowLocked`). Dry runs are always allowed and report `live_effects.save_allowed` and the reason when blocked.
- Contacts already scheduled on a changed step keep their scheduled time; the change applies from then on (the result carries a `note` when that situation exists).

`live_effects` contains the number of contacts in the campaign (not manually removed), the added or changed **outbound steps**, and a warning telling the assistant to confirm with the user before saving. Outbound types (`OUTBOUND_TYPES`) are email send, send-to-user, marketing message, webhook, plugin lead push, focus item, dynamic content push, SMS and the two notification types. Segment joins have an analogous report from `SegmentEffects` (see [contacts-segments-companies.md](contacts-segments-companies.md) on that page).

## Campaign health

`mautic_get_campaign_health` (`Tools/InsightTools.php`, view access required) runs read-only SQL for one campaign and returns contacts (not manually removed), live step count, scheduled steps, overdue steps (scheduled with trigger time more than one hour ago), steps run and failures in the last 24 hours, the last run time, total and 24-hour failure counts, and the top three failure reasons (first 200 characters, grouped). `status` is `ok` or `attention` depending on warnings: unpublished; published with no contacts; overdue steps (hinting that the `campaigns:trigger` cron may not be running); failures in 24 hours; or published with contacts but nothing run in 24 hours and nothing scheduled.

## Tests

`tests/functional/core.sh` is the focused end-to-end coverage: it saves a welcome-email flow with a yes/no decision and a waited reminder, checks the stored events and canvas through Mautic's own API, rejects flows without the required wait or with an un-followable first step (and asserts rejected flows leave the saved flow untouched), runs the campaign through Mautic's `campaigns:trigger`, then exercises the live-editing path: a token without `mcp:campaigns:live` is locked (dry run shows `save_allowed=false`), the `mautic_get_campaign` → `mautic_set_campaign_steps` round trip changes nothing, updating a wait on a running campaign keeps the step ID and reports `live_effects`, moving a step is refused, removing needs confirmation (dry run reports affected contacts) and redirects waiting contacts, and `intellectit_mcp_live_campaign_edits=false` locks running campaigns even with the scope.
