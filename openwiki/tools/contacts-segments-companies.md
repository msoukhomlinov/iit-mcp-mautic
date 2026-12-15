---
type: feature
title: Contacts, segments, companies and read tools
description: Behaviour of the read tools, contact and company upserts, segment creation and membership changes, Do Not Contact handling, dry runs with live_effects, and insight tools such as duplicates and segment summary.
tags: [contacts, segments, companies, read-tools, dry-run]
verified:
  - by: openwiki/0.9.0
    at: 2026-12-15T17:29:21.312Z
sources:
  - id: openwiki-source-b0ee022fd73f8d5b24347cb4
    resource: repo://Config/config.php
  - id: openwiki-source-f6177d923840e64c3a84ba00
    resource: repo://Service/EmailTopics.php
  - id: openwiki-source-ebf7ea8a3de0c62b2477868b
    resource: repo://Service/McpServerFactory.php
  - id: openwiki-source-4fdf6cf53ea611d0725c0246
    resource: repo://Service/SegmentEffects.php
  - id: openwiki-source-3e5dbe31b922fedbe6d6bb49
    resource: repo://Service/TargetIds.php
  - id: openwiki-source-7166b78e9df319851b1d8d9d
    resource: repo://Tools/CompanyTools.php
  - id: openwiki-source-7b5e0c066a5b00da09e10f59
    resource: repo://Tools/ContactTools.php
  - id: openwiki-source-b7b1774f8a4a8ca37352b53d
    resource: repo://Tools/InsightTools.php
  - id: openwiki-source-b62789ed0a500ad97db89e1b
    resource: repo://Tools/ReadTools.php
  - id: openwiki-source-6146ad584335d3de58607fc3
    resource: repo://Tools/SegmentTools.php
generated: { by: "openwiki/0.9.0", at: "2026-12-15T17:29:21.312Z" }
---

# Contacts, segments, companies and read tools

Read tools need only `mcp:read`; contact, company and segment writes need `mcp:contacts:write` and the write switch. See [capability gating](../architecture/capability-gating.md) for the switches and scopes, and [server and request flow](../architecture/server-and-request-flow.md) for how permissions are applied per user.

## Reading

`Tools/ReadTools.php` provides search and get tools for contacts, segments, emails and campaigns, plus email topics, email statistics, the engagement report, contact activity and campaign step types.

- **Search syntax:** `mautic_search_contacts` takes free text or Mautic search syntax (for example `tag:customer`, `segment:newsletter`). The additional terms `email_sent:<emailId>` and `email_read:<emailId>` list the contacts who were sent an email or opened it (the recipients and openers of that email; the tool description and the server instructions point there instead of duplicating reporting). `includeFields` returns every filled profile field per contact; contact activity events carry the Mautic event label (text and link) when it exists. List tools take `limit` (schema range 1 to 100) and `offset`.
- **Page limit:** the contact, segment, email and campaign list and search tools are additionally capped by the `intellectit_mcp_page_limit` parameter (default 50, see the [operator parameters](../architecture/capability-gating.md#operator-parameters)): the effective limit is `min(max(1, limit), page_limit)`, applied in `ReadTools::list`. Company search (capped at 100), contact activity (`limit` 1 to 100) and the engagement report do not read it.
- **Ownership filtering:** when the user lacks the "view others" permission, lists are forced to own items. Contacts count as own when the user is the owner, or when there is no owner and the user created them; other objects use the creator. The same rule as the single-item check applies.
- **Email statistics** (`mautic_get_email_stats`) are lifetime totals across all uses of the email, without a date range: sent, read, read rate, unique clickers, bounced, unsubscribed, last sent, clicks per link and (for segment emails) pending recipients. Its docstring sends readers to `mautic_search_contacts` with `email_sent:<id>` / `email_read:<id>` to list who received or opened it.
- **Engagement report** (`mautic_report_engagement`, up to 50 email IDs, grouped and filtered reporting over date windows) is the reporting tool; its behaviour is owned by the [engagement reporting](engagement-reporting.md) page.
- **Contact activity** takes optional `types`, a search string, `page` and `limit` (1 to 100).
- Campaign step type tools return the catalogue and per-type property descriptions (see [campaign flows](campaign-flows.md)).

## Contact upsert

`mautic_upsert_contacts` creates or updates up to 100 contacts per call (`MAX_CONTACTS`), matching on email and the other unique contact fields.

<!-- openwiki: mermaid parse failed and this diagram was converted to a text fence so it does not break rendering. Fix the diagram source and restore the mermaid fence. Parser error: Heuristic: a semicolon inside a label breaks rendering; rephrase the label. -->
```text
flowchart TD
    R["Row: email, fields, tags, points, stage, unsubscribe"] --> D{"Duplicate email in this batch?"}
    D -- yes --> F1["row fails"]
    D -- no --> M["resolveUpsertContact by unique fields"]
    M --> C{"Matches multiple contacts?"}
    C -- yes --> F2["row fails: Contact match conflict"]
    C -- no --> P["Per-row permission check, dry run short-circuit"]
    P --> TX{"Save and not unchanged?"}
    TX -- yes --> DB["One transaction per row: fields, points, stage, tags, DNC add, segment joins"]
    TX -- no --> RES["Per-row result"]
    DB -- error --> F3["row failed; later rows continue, skipped if the entity manager closed"]
    DB -- ok --> RES
```

Row-by-row flow of `mautic_upsert_contacts`: every row is classified and (on real saves) written independently.

- **Ambiguous matches fail.** `resolveUpsertContact` looks up at most two contacts by the row's non-empty unique identifiers. If they match more than one contact, the row fails with "Contact match conflict: unique identifiers match multiple contacts." This applies to dry runs and writes. When Mautic combines identifiers with AND, each identifier is also looked up on its own so conflicting identifiers on separate contacts are caught. Rows may repeat an email already seen in the same call ("Duplicate of entry"). A row needs an email address or at least one other filled field.
- **Permissions are per row.** New contacts need `lead:leads:create`; existing ones need edit access on that contact.
- `overwrite=false` fills only empty fields on existing contacts; it also keeps an existing non-zero score and an existing stage.
- Rows may carry `email`, `fields`, `tags` (a `-` prefix marks a removal), `points`, `stage` and `unsubscribe`; the call-level `segmentIds` adds every row's contact to those segments. Membership is checked with `manually_removed = 0`, so previously removed members are joined again. The `points` and `stage` fields are refused with `BLOCKED_BY_POLICY` if the matching tool group is hidden.
- **Do Not Contact is add-only.** `unsubscribe: true` adds an email Do Not Contact entry unless the contact is already not contactable (reported as "already on the list, unchanged"); it never removes or alters entries. A non-boolean value is rejected.
- Each non-unchanged row is saved in its own transaction; a failing row is reported as failed and the remaining rows are still processed, unless the failure closed the entity manager, in which case the later rows are reported as `skipped`.
- `dryRun` validates and reports per-row status (created, updated, unchanged, failed) without saving. Per-row results carry `joins_segments`, `triggers` (point triggers that would fire) and, for stage moves, `live_effects`; when `segmentIds` is given the response also has a top-level `live_effects` for those segments.
- Contact fields can be listed with `mautic_list_contact_fields` (for contacts or companies) and created with `mautic_create_contact_field`. Aliases become database columns: at most 25 characters, letters, digits and underscores, starting with a letter; the fixed type list covers text, textarea, number, boolean, select/multiselect (options required), date, datetime, email, url, tel, country, region, locale and timezone. An existing alias of the same object is returned unchanged; if Mautic defers the column creation, the response says the background job will add it.

## Segments

`Tools/SegmentTools.php`:

- A segment without filters is **static**; with filters it is **dynamic** and filled by Mautic's segment cron job. Filters are validated through Mautic's own segment form, and tags in filters are resolved to IDs (a missing tag is created on a real save; dry runs never create tags, and a missing one resolves to `-1`, which matches nobody). The tools set the segment route context so Mautic also offers the behaviour filters (email opens, page visits).
- `dryRun` on create validates the filters and returns `matching_contacts` (a count of unsaved matches) without saving. On update it also returns `live_effects` (newly matching contacts can enter campaigns and segment emails). New filters replace the old ones.
- `mautic_list_segment_filter_fields` lists usable filter fields with their operators and choices.

### Membership changes

`mautic_change_segment_contacts` (action `add` or `remove`, 1 to 100 contact IDs, `dryRun`) delegates to add and remove handlers in `ContactTools`. IDs are de-duplicated and merged-away contact IDs are never followed (`TargetIds::contact` refuses an ID whose resolved entity has a different ID; such a row fails as "Contact not found"). Already-members and non-members are reported per row (`already_member` / `not_member`) without a save. Adding can make contacts enter running campaigns that use the segment and receive published segment emails, so dry run first and inspect `live_effects`. Only adding returns `live_effects`. The tool description says removed contacts leave campaigns that use the segment only if those campaigns are set to remove contacts; Do Not Contact is not changed.

### live_effects for segments

`SegmentEffects` queries, for the given segments, **published, non-deleted campaigns** using them and **published segment emails** (type `list`, not past their publish-down date). Its note says new members enter campaigns on the next campaign run and receive segment emails on the next broadcast run (cron), unless they are Do Not Contact. The equivalent report for campaign flows is described in [campaign flows](campaign-flows.md).

## Companies

`Tools/CompanyTools.php`: `mautic_search_companies`, `mautic_get_company` (with up to 100 contacts), `mautic_upsert_companies` (up to 100 per call, matched through Mautic's `IdentifyCompanyHelper::findCompany` on its unique company fields, company name by default, required for new companies, optional `contactIds` links, `dryRun`) and `mautic_change_company_contacts` (add or remove, up to 100 contacts). Every upsert row is saved in its own transaction with a rollback on failure; when a failure closes the entity manager, the loop stops and the remaining rows are reported as `skipped` (failed). When the user cannot view other contacts, `mautic_get_company` lists only the linked contacts they may view. Adding a contact (via upsert or `mautic_change_company_contacts`) makes the company their primary company and sets their company field; unlinking checks access on all contacts before removing any. Mautic guards companies with the contact permissions (`lead:leads:*`). This group can be hidden (see [capability gating](../architecture/capability-gating.md)).

## Insight tools

- `mautic_get_segment_summary` (view access to the segment): member count excluding manually removed members, static or dynamic, filters (field and operator only), last rebuild, and `sampleSize` sample contacts, clamped to 0 to 10 server-side. Samples are only shown to users who may view contacts of others.
- `mautic_find_duplicate_contacts`: needs permission to view other users' contacts; the field must be `email`, `phone` or `mobile`; `limit` is clamped to 1 to 100. To stay cheap on large databases it scans only the newest 500,000 contacts and caps the statement at 10 seconds (the time cap is a MySQL optimizer hint that MariaDB ignores; a timeout is reported as a retryable error). Groups are returned largest first, each with its full count within the scan and up to 100 ascending contact IDs; `contact_ids_truncated` is true when a group has more than 100 contacts.
- `mautic_get_campaign_health` is described in [campaign flows](campaign-flows.md).

## Email topics

`EmailTopics` maps a topic given by name (case-insensitive) or ID to a published Mautic category of bundle `global` or `email`; an unknown topic is an error listing the valid ones, and an empty string clears it. Emails without a topic carry a `topic_warning`. `mautic_list_email_topics` lists them. Creation and update of emails (owned by [campaign flows](campaign-flows.md)) apply the topic through it.
