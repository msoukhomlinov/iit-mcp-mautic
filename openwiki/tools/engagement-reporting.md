---
type: tool-reference
title: Engagement reporting
description: The read-only reporting subsystem of the IntellectIT MCP bundle — mautic_report_engagement (windowed sends, cohorts, grouping, click attribution and ambiguity rules via Service/EngagementReport) and mautic_get_email_stats lifetime totals — and how it differs from the standalone bridge's counter comparison.
tags: [reporting, engagement, email-stats, read-only, attribution, mcp]
verified:
  - by: openwiki/0.11.0
    at: 2026-12-29T17:23:39.794Z
sources:
  - id: openwiki-source-0c9ad46a82f827c23b39e9a1
    resource: repo://docs/engagement.md
  - id: openwiki-source-ed9430dd22f19bc78ef0c5ce
    resource: repo://Service/EngagementReport.php
  - id: openwiki-source-94e83ec8b97d1078b3010c2c
    resource: repo://Service/McpError.php
  - id: openwiki-source-ebf7ea8a3de0c62b2477868b
    resource: repo://Service/McpServerFactory.php
  - id: openwiki-source-75f1debb919d61121122e40d
    resource: repo://standalone/server.js
  - id: openwiki-source-f07a8023b36efc1106a6efe7
    resource: repo://tests/engagement.php
  - id: openwiki-source-2463f7b8d987e6c266e83ab4
    resource: repo://tests/functional/engagement.sh
  - id: openwiki-source-b62789ed0a500ad97db89e1b
    resource: repo://Tools/ReadTools.php
generated: { by: "openwiki/0.9.0", at: "2026-12-29T17:23:39.794Z" }
---

# Engagement reporting

This page covers the two read-only reporting tools of the PHP plugin: `mautic_report_engagement` (implemented by `ReadTools::reportEngagement` backed by `Service\EngagementReport`) and `mautic_get_email_stats` (`ReadTools::getEmailStats`). Both run as `mcp:read` tools registered read-only-annotated in `Service/McpServerFactory::server()`, and both answer only from retained Mautic evidence: `email_stats`, `page_hits`/`page_redirects`, `lead_donotcontact`, and current contact/company/segment membership.

`docs/engagement.md` describes the intent and the interpretation guidance for callers; this page records what `Tools/ReadTools.php` and `Service/EngagementReport.php` actually do.

Adjacent read-only reporting lives outside this page: `Tools/InsightTools.php` provides `mautic_get_campaign_health` and `mautic_get_segment_summary` (documented in [Campaign flows](campaign-flows.md) and [Contacts, segments and companies](contacts-segments-companies.md) respectively) plus `mautic_find_duplicate_contacts`. None of these reads email-engagement evidence — `mautic_get_campaign_health` answers from `campaign_leads`, `campaign_events` and campaign lead event logs, `mautic_get_segment_summary` from segment membership — so they are separate from the windowed email semantics documented here.

## Permission gating in ReadTools::reportEngagement

`reportEngagement` enforces its checks in this order before any report SQL runs:

1. **Contact views, always both.** `$this->auth->require($context, 'lead:leads:viewown')` and `'lead:leads:viewother'` are unconditional — even aggregate totals require both, so own-only users are denied (see [Capability Gating](../architecture/capability-gating.md) for how `McpUserContext::require` maps Mautic permissions onto the MCP call).
2. **Companies block.** If `company` is the grouping, the dimension, the `filterBy`, or a dimension/filterBy with a `company.` alias prefix, and the operator listed `companies` in the `intellectit_mcp_hidden_groups` setting, the call is refused with `McpError::from('Company reporting is disabled.', McpError::BLOCKED_BY_POLICY)`. The setting is parsed by `McpServerFactory::parseHiddenGroups`, lower-cased and intersected with the known group names.
3. **Segment views for segment-flavoured options.** `dimension=segment`, `filterBy=segment`, or `group=send_list` additionally require `lead:lists:viewown` and `lead:lists:viewother`.
4. **Page and form views for conversion.** `group=conversion` additionally requires `page:pages:viewown`, `page:pages:viewother`, `form:forms:viewown` and `form:forms:viewother`, because the conversion rule reads page hits and form submissions.
5. **Campaign entity access.** A non-zero `campaignId` must resolve to an existing campaign and pass `requireEntityAccess(..., 'campaign:campaigns', 'view')`.
6. **Per-email view access including variants.** Each of the 1–50 IDs is loaded through the private `email()` helper, which requires `email:emails` view access to the email and to every variant child; each is registered with its subject, `variant` flag, `family` (parent ID) and topic from `EmailTopics::describe`. A variant's parent that was not itself selected has its `family` rewritten to its own ID, so `group=mailout` only folds together parents already authorised in the selection.

`reportEngagement` then constructs a fresh `EngagementReport($this->db)` per call and delegates; the service holds only the Doctrine connection and has no other collaborator.

## The report pipeline in EngagementReport::run

The service fetches evidence with hand-written SQL against prefixed Mautic tables. The pipeline, in order:

```mermaid
flowchart TD
    A["validate inputs, windows, grouping, cohort, filters"] --> B["load email_stats rows joined to leads"]
    B --> C["load page_hits redirects, mark ambiguous hits"]
    C --> D["load dimension, filterBy and company attributes"]
    D --> E["apply value filter, then cohort filter per contact"]
    E --> F["assign sends to groups, cap memberships at 50000"]
    F --> G{"group"}
    G -->|frequency| H["reband by retained sends per contact, add health block"]
    G -->|conversion| I["visit then form attribution within days"]
    G -->|other| J["per-group metrics"]
    H --> K["comparePrevious recursion if requested"]
    I --> K
    J --> K
    K --> L["minimum filter, sorting, pagination, result envelope"]
```

*Caption: `EngagementReport::run` from input validation to the paginated result envelope.*

**Input validation and hard caps.** `run` rejects more than 50 emails, `limit` outside 1–100, negative `offset`, `minimum < 1`, `days` outside 1–90, non-IANA time zones, and dates that are not real `YYYY-MM-DD` calendar days. Windows must be strictly increasing and span at most 732 days each; `observeFrom`/`observeUntil` default to the send window. Grouping and cohort names are validated against fixed allow-lists, with an explicit error that historical bounces and unsubscribes are unavailable. `step` grouping requires a non-zero (already authorised) `campaignId`, which restricts sends to rows whose `source='campaign.event'` maps through surviving `campaign_events`. Dimension aliases must match `^[a-z][a-z0-9_]{0,63}$` and exist as a **published** field in `lead_fields` (object `lead`, or `company` for a `company.<alias>` prefix); membership filters (`segment`, `company`, `tag` as filterBy) require a positive numeric ID value. Calendar buckets (`day`, `week`, `month`) reject `minimum > 1` because trends include every bucket.

**Row cap.** Every query goes through `EngagementReport::rows()`, which fetches `LIMIT MAX_ROWS + 1` and throws `"Report exceeds 20000 records. Narrow the date range or email selection."` when the extra row comes back — the report fails rather than returning a silent truncation. Separately, group-membership assignment stops with `"Too many overlapping memberships."` once 50,000 memberships are placed (audience dimensions with many values per contact multiply memberships).

**Opens and the observation window.** A send counts as opened only when `date_read` is non-null, the send is non-failed, and the read falls within `[max(observeFrom, date_sent), observeUntil)` — a read before the send or after the observation window does not count (tested by the January fixture: extending `observeUntil` to `2026-02-02` raises `opened_sends` from 1 to 2). `min_seconds_to_open`/`min_seconds_to_click` are the smallest UTC-anchored delays between send and first recorded read/click.

**Click attribution and ambiguity.** Clicks come from `page_hits` with `source='email'`, a matching `source_id`, matching `lead_id`, a non-null `redirect_id`, and a `date_hit` at or after the send date and inside the observation window. Each hit is flagged ambiguous via an `EXISTS` subquery that looks for **any other non-failed send of the same email to the same contact at or before the hit** — deliberately scanning beyond the requested send window so competing sends count even when filtered out of the cohort. Ambiguous hits are excluded from all metrics; the affected sends' contacts are tagged, and the count of excluded hits is returned once as `ambiguous_clicks_before_filters`, reported before audience/link filtering is applied.

Attributed URLs are normalised: scheme and host lower-cased, port kept, query and fragment dropped (so `?q=secret` and `#anchor` collapse to the same link), and anything non-HTTP/HTTPS becomes empty (grouped as unknown). Recognised operational paths (`unsubscribe`, `preferences`, `resubscribe`, `webview`) are truncated at the segment after the action, so a recipient token never appears in the key. The optional `link` argument matches this normalised URL exactly and only limits which clicks are attached to sends. URL rows additionally carry `possible_operational_link` when the path contains such an action, and `automation` is always null — the report claims no automation evidence either way.

**Cohorts.** After the `value`/membership filter drops non-matching sends, cohort filtering works per contact across the whole window: `sent`, `opened`, `clicked`, `engaged` (opener or clicker), `inactive`, and `uncertain` select or drop the contact's entire set of retained sends. `uncertain` = contacts whose only ambiguous-click signal stands alone: contacts tagged ambiguous minus those already engaged. `current_bounce` and `current_unsubscribe` select contacts with a current `lead_donotcontact` row (`channel='email'`, reason 2 or 1 respectively) — current state regardless of which mailout caused it, and no historical cohort exists.

**Grouping modes.** Thirteen groupings plus `conversion`:

| `group` | Key | Notes |
|---|---|---|
| `email` | email ID | variants separate; rows merge email metadata |
| `mailout` | selected parent ID | folds each selected parent with its variants; unauthorised parents fall back to own ID |
| `send` | email_stats row ID | per attempt; rows carry `email_id`, `contact_id`, `attempted_at` |
| `send_list` | recorded `list_id` | historical source list |
| `step` | campaign `source_id` | requires `campaignId` |
| `contact` | lead ID | rows carry `engaged_topics` (topics of emails actually engaged) |
| `company` | company ID | current membership via `companies_leads`; `engaged_topics` too |
| `audience` | current attribute value(s) | a contact with several values counts in each; dimension or `company.<alias>` |
| `day` / `week` / `month` | local-time bucket | ISO weeks (`o-\WW`); buckets group **sends**; every bucket emitted, including empty ones |
| `url` / `domain` | normalised URL / lower-cased host | `ctr_pct` denominator is the whole report's recipients, not the group's |
| `frequency` | retained nonfailed send count per contact | plus a health block; see below |
| `conversion` | — | no rows; produces the conversion summary |

**Frequency group.** Sends are re-banded by per-contact retained-send count; the summary gains a `health` block: `currently_suppressed`, `current_bounce`, `current_unsubscribe` (any cause, any email), `historical_churn: null`. With `filterBy=segment`, `cohort=all` and no campaign filter, it also reports `current_members` of the segment, `no_retained_send_for_selected_emails` and `no_send_in_window`, so a frequency report can distinguish "never selected" from "selected but not sent this period".

**Conversion rule.** `group=conversion` computes, per contact with an attributed click: the first Mautic page visit (a `page_hits` row with `page_id`, no redirect) strictly after the contact's **last** attributed click and within `conversionDays` (default 7, range 1–90) of it, then any form submission strictly after that visit and within the same deadline. One converter per contact; the rule string returned with the summary states plainly that this is association, not causation. `submitters_without_sequence` counts form submitters whose submissions did not form a click→visit→form sequence.

**Rates and denominators.** `metrics()` recomputes distinct sets per group: `open_pct` = distinct openers ÷ distinct nonfailed recipients, `ctr_pct` likewise for clickers, `click_to_open_pct` = contacts with both ÷ openers; a zero denominator yields `null`, never 0. Queued, confirmed delivery, bounced and unsubscribe metrics are returned as null with an explanatory `limitations` string.

**comparePrevious.** With `comparePrevious=true` the method recurses into itself for the preceding period: whole calendar months when the window starts and ends on day 1 and the grouping is not day/week, otherwise an equal number of local days. The recursion forbids explicit observation windows and `group=send`. Merged rows gain `previous_sent`, `previous_clicks`, `previous_openers`, `previous_ctr_pct`, `click_change` and `previous_key` (the actual prior bucket, important for partial weeks); contact/company all-cohort comparisons at `minimum=1` gain a `trend` label (`no_current_send`, `no_prior_send`, `ambiguous_clicks`, `stopped_engaging`, `rising_clicks`, `declining_clicks`, `repeat_clicks`, `no_clicks`) and reappear as zero-metric rows, with the prior result's leftover groups counted as `previous.absent_groups`.

**Envelope.** The result includes the echoed parameters, UTC window bounds with `end_exclusive: true`, an `incomplete` flag (observation ends before the send window's end or extends into the future), the ambiguous-hit count, `summary`, `denominators` and `limitations` strings, and `rows` sliced by `offset`/`limit` with `nextOffset` for pagination — callers must follow `nextOffset` with unchanged arguments because results are live. Sorting is per grouping (e.g. newest `attempted_at` for `send`, most clicks for `contact`/`url`/`domain`, ascending band for `frequency`), ties broken by key.

## mautic_get_email_stats: lifetime totals

`ReadTools::getEmailStats` answers "how did this email perform over its whole life", with no date range. It requires the same per-email view access via the `email()` helper. The numbers deliberately mix sources with different scopes:

- `sent` and `read` (unique contacts) come from Mautic's own `Email::getSentCount(true)` / `getReadCount(true)` — Mautic counts include A/B variants; `read_rate` and `click_rate` are recomputed from those, null when nothing was sent.
- Current suppression (`bounced`, `unsubscribed`) is counted straight from `lead_donotcontact` where `channel='email'` and `channel_id` matches the email **and its variant children**, i.e. current mutable state, not attributed events.
- `clickers` is distinct contacts from `page_hits` with email source across the same email-plus-variants ID set (broader than report attribution: no ambiguity or window rules), and `links` carries per-redirect `clicks`/`unique_clicks` from `EmailModel::getEmailClickStats`.
- `last_sent` is `MAX(date_sent)` from `email_stats` over the same set.
- `pending` recipients are reported only for list-type emails (`'list' === $email->getEmailType()`), via `EmailModel::getPendingLeads`; every other email type gets `null`.

The functional test reconciles this tool against the Mautic REST API for the same mailout: report `summary.sent` and `summary.opened_sends` must equal REST `sentCount`/`readCount` and the lifetime `sent`/`read` (`tests/functional/engagement.sh`).

## Not the same as the standalone bridge's counter comparison

The standalone REST bridge (`standalone/server.js`) exposes `mautic_compare_email_counters`, a lifetime-only comparison of `sentCount`/`readCount` for 2–6 distinct email IDs — no windows, cohorts, unique-people counting or click attribution. Its input validation, ordering, null handling, failure and timeout semantics are owned by [Standalone REST Bridge](../integrations/standalone-rest-bridge.md) and are not restated here. The boundary that matters for this page: windowed engagement analysis exists only in the PHP plugin via `mautic_report_engagement`; a Cortex environment limited to the standalone header cannot invoke it.

## Tests

- `tests/engagement.php` (`php -d zend.assertions=1 tests/engagement.php /path/to/mautic`) builds a synthetic PDO SQLite schema and January fixture: five nonfailed sends, three recipients, one opener, three clicks by two people (CTR 66.67%), one excluded ambiguous click, one completed conversion sequence. It then asserts every grouping, the observation-window extension, cohort selection (including `uncertain` and current DNC), the quarterly `comparePrevious` scenario (Jan–Mar 2026 vs Oct–Dec 2025, prospect vs customer, `stopped_engaging` trend, `no_current_send`), URL normalisation with operational-path truncation and `possible_operational_link`, frequency banding with segment health counts, pagination, all input rejections, and the 20,000-row cap throwing rather than truncating.
- `tests/functional/engagement.sh` runs against a live installation with OAuth: it seeds two synthetic redirect hits on a real campaign send and calls `mautic_report_engagement` across all 15 groupings, checking the send/open/click reconciliation for each, then reconciles lifetime stats with REST counters as above.
