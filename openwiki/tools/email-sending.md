---
type: concept
title: Email sending tier
description: How mautic_preview_email_send and mautic_send_email plan, preview and confirm real sends (targets_hash bound to the email content, sender, Do Not Contact policy, selection and resolved recipients; recipient count; per-call and hourly caps; Do Not Contact exclusion), how delivered recipients are classified as sent, queued or skipped, plus the shared approval preview and the self-only test email tool.
tags: [email, send, preview, confirmation, limits, audit, approval]
verified:
  - by: openwiki/0.9.0
    at: 2026-12-15T17:29:21.312Z
sources:
  - id: openwiki-source-ca6cb4b1a14fd7969dfae3ec
    resource: repo://CHANGELOG.md
  - id: openwiki-source-956f5a7fdd7f31c862242b7e
    resource: repo://Service/ApprovalPreview.php
  - id: openwiki-source-ebf7ea8a3de0c62b2477868b
    resource: repo://Service/McpServerFactory.php
  - id: openwiki-source-0a1a54a75abc86b2ab59b1e7
    resource: repo://tests/functional/send.sh
  - id: openwiki-source-8efbf0a641c356ae48992661
    resource: repo://Tools/SendTools.php
  - id: openwiki-source-c265c2fb8ccffcd324dccbfa
    resource: repo://Tools/WriteTools.php
generated: { by: "openwiki/0.9.0", at: "2026-12-15T17:29:21.312Z" }
---

# Email sending tier

Real sends live in `Tools/SendTools.php`. Registration switches, scopes and the default values of every `intellectit_mcp_send_*` parameter are owned by [capability-gating.md](../architecture/capability-gating.md#operator-parameters); this page describes how they are enforced. Emails themselves are created as unpublished drafts (see [destructive-operations.md](destructive-operations.md#brand-email-layouts) and [campaign-flows.md](campaign-flows.md) for neighbouring write tools); a person publishes them in Mautic.

## One planner for preview and send

Both tools call the private `plan()` method, so the preview is exactly what a send would act on. It returns the preview array plus the email, resolved recipients and ordered per-segment delivery groups.

Rules applied by `plan()`:

- Exactly one of `contactIds` or `segmentIds` must be given; ids are de-duplicated.
- The email must exist and the user needs view access. The email must be **published**, otherwise it is a blocker.
- The per-call cap is read from `intellectit_mcp_send_max_recipients` (default `100`) and is never below 1.
- The plan needs `view` on contacts when called by the preview tool and `edit` when called by the send tool.

```mermaid
flowchart TD
  PREV["mautic_preview_email_send"] --> PLAN["plan() with lead action view"]
  SEND["mautic_send_email"] --> CONF{"confirm = true?"}
  CONF -- no --> PLAN2["plan() with lead action edit"]
  CONF -- "yes, under GET_LOCK" --> PLAN2
  PLAN2 --> HASH{"blockers empty, targetsHash matches, expectedRecipientCount equal?"}
  HASH -- no --> AUDIT["send_blocked audit entry, error"]
  HASH -- yes --> DEL["deliver() per segment group, sendBatch()"]
  DEL --> COUNT["sent / queued / failed / skipped counts and budget_count"]
  PLAN --> AUDIT2["send_preview audit entry"]
  PLAN --> CARD["shared ApprovalPreview send() card"]
```

*The preview/confirm lifecycle: both entrypoints plan through the same method; only a confirmed send re-plans under the advisory lock and then delivers.*

### Contact sends

- More ids than the cap is a blocker. Only the first cap+1 ids are examined.
- Each contact must exist and pass entity access; contacts are then excluded (listed under `excluded`, not counted) as `no_valid_email`, `do_not_contact`, or `already_sent` (an `email_stats` row exists for that email and contact, because resends are disabled).
- Do Not Contact exclusion is skipped when `intellectit_mcp_send_ignore_dnc` is on; the preview then carries a warning.
- No eligible recipients is a blocker.

### Segment sends

- Only emails of type `list` (segment emails) qualify, and `intellectit_mcp_allow_segment_send` must be on; both are blockers otherwise.
- The user needs `view` for the preview or `edit` for the send on other users' contacts, and each requested segment must be one the email is assigned to and viewable.
- Recipients are resolved, not just counted: for each segment the planner pages through Mautic's pending-contact query in ascending contact ID order until the per-call cap is reached, keeping contacts with a valid address and skipping contacts already collected from an earlier segment. `recipient_count` is the number of resolved recipients (at most the cap); `pending_total` is Mautic's uncapped pending count, and a warning is added when it exceeds the cap. Segment sends never ignore Do Not Contact, whatever `intellectit_mcp_send_ignore_dnc` says; the preview `note` says Mautic's pending counts apply its segment exclusions.
- The preview warns that once an email is published, Mautic's own cron broadcast can send it to all segments outside this tool's caps.

### Hourly limit

When `intellectit_mcp_send_max_per_hour` is above zero (default `500`), `sendBudgetUsedInLastHour()` sums `budget_count` (falling back to `sent` for rows without it) of `send` audit rows (bundle `intellectit_mcp`, object `email`) from the last 3600 seconds, across all users, and a send that would exceed the limit is a blocker. The limit is therefore only as accurate as the audit log; see below for failure handling.

## Preview output and `targets_hash`

The preview contains the email summary, `max_recipients_per_call`, `mode` (`contacts` or `segments`), `targets`, `recipient_count`, the first ten `recipients` (`id` and `email`), mode-specific details (contacts: the `excluded` lists; segments: per-segment pending counts, `pending_total` and a note), `sent_last_hour` and `max_recipients_per_hour` when the hourly limit is on, `warnings`, `blockers` and `can_send`.

At the end of `plan()` the tool computes `targets_hash = sha256(JSON of [emailId, revision, subject, preheader, customHtml, plainText, content, template, from name/address, reply-to, BCC, headers, useOwnerAsMailer, category id, email send-to-DNC flag, resolved ignore_dnc flag, targets, identities])`, where `identities` is the list of resolved recipients' `id` and `email` pairs — the recipients actually resolved from the selection, not the requested ids. The hash therefore binds the whole outgoing message and its delivery policy, not only who receives it. Confirmation then requires this exact hash: an empty `targetsHash` or a mismatch is refused with `hash_equals` and a `send_blocked` audit entry, and `expectedRecipientCount` must be given and equal to the freshly recomputed `recipient_count` (a missing count gets its own prompt error without an audit row). Because the hash covers the resolved identities and the Do Not Contact policy, a confirmation fails whenever the send would change since the preview — an edited subject or body, a changed contact address, a segment membership swap at equal count, a flipped `intellectit_mcp_send_ignore_dnc`, or a new Do Not Contact exclusion — even when the count alone would still match (fix #32); `tests/functional/send.sh` asserts each refusal with nothing delivered.

`mautic_preview_email_send` writes a `send_preview` audit entry (ids capped at 100 per list; audit failure is swallowed) and does not count against the hourly limit.

## Shared approval preview

Both `mautic_preview_email_send` and `mautic_send_email` without `confirm=true` return the preview wrapped by the shared `Service/ApprovalPreview.php` service (feature #40): a `CallToolResult` carrying the preview as structured content, a human-readable question/effect/facts text block, and `_meta["intellectit-mautic/approvalPreview"]` whose `planHash` is exactly the preview's `targets_hash`. The card is display only — the apply step still runs the tool's own confirmation protocol — and no recipient addresses ever appear on the card. The card's operation list is one `mautic_send_email` write plus one `mautic_discard_send_deferrals` write per segment batch, in delivery order (for direct sends a single group stands in for segment 0). In `unattended` mode the same card is returned but the text drops the question and the approve/decline options. The mechanism, the registry invariant checked by `tests/functional/approval.sh`, and the byte-identical pin between the preview tool and an unconfirmed send are described on [server-and-request-flow.md](../architecture/server-and-request-flow.md#shared-approval-previews) rather than repeated here.

## Confirmation protocol

`mautic_send_email` without `confirm=true` returns the preview with `sent: false` and writes a `send_preview` audit entry (via `send_without_confirm`); if the preview has blockers, the plain array with a "Nothing sent" message is returned instead, without an approval card. The instruction text on the card differs by caller mode (see [capability-gating.md](../architecture/capability-gating.md#attended-and-unattended-mode)).

With `confirm=true`:

1. A database advisory lock (`GET_LOCK('intellectit_mcp_send', 10)`) serialises confirmed sends so the hourly check and the audit row that counts the send cannot interleave. Failing to get it yields a `BLOCKED_BY_POLICY` error; the lock is always released.
2. The plan is recomputed with `edit` on contacts. Any blocker aborts with a `send_blocked` audit entry.
3. `targetsHash` must be non-empty and match (compared with `hash_equals`), else `send_blocked`.
4. `expectedRecipientCount` must be given and equal the freshly computed `recipient_count`; a difference means recipients changed since the preview and the send is refused with a `send_blocked` audit entry.
5. Delivery (`deliver()`/`sendBatch()`) calls Mautic's `sendEmail` for the confirmed recipients only, with resends off, per-recipient errors returned and `email_attempts` 0. Contact mode uses source `['mcp', 0]` and the DNC override from the operator setting; segment mode sends one batch per segment with source `['email', <id>]`, bulk headers and never ignores Do Not Contact. Before a segment batch, each recipient is rechecked against the current pending query and dropped (silently, without substituting another contact) if no longer eligible or if their address changed.
6. Outcomes are counted separately — see the recipient-state section below.
7. A `send` audit entry records mode, hash, ids, the four counts, `budget_count` (recipients attempted that were not failed or discarded queue entries, which is what the hourly limit sums), cap and DNC override, plus the preview's exclusion lists.

Audit failure handling is deliberate: if delivery throws, a `send` entry is still written with the planned recipient count as `budget_count` (Mautic may have sent some) before the error propagates, and a failing audit write in that path is only logged; if the audit write fails after a successful send, the error is logged, the result is returned with `audit: failed`, and the hourly cap will miss that send.

## Recipient states: queued, sent and skipped

Mautic's send pipeline can end in more ways than "delivered", so `deliver()` classifies every confirmed recipient exactly once. `sendBatch()` passes `email_attempts => 0` (the frequency limit still applies, but a later retry would reload the contact's address from the database — exactly what the `targets_hash` binding forbids) and observes the batch through two temporary event listeners: `ChannelEvents::MESSAGE_QUEUED` and `EmailEvents::ON_EMAIL_STAT_POST_SAVE`, the latter matched against the batch's source (`['mcp', 0]` or `['email', <id>]`).

- **Sent.** A stat row whose id was captured for this batch and still exists in `email_stats` after the call. Mautic saves stats before transport and removes rows for failed sends when it flushes, so the ids are re-queried from the database rather than trusted at save time.
- **Queued (retry-eligible).** Two ways to be deferred:
  1. *Rows this tool created.* Mautic's frequency handling queues a message with `maxAttempts = 0` when it defers; the `MESSAGE_QUEUED` listener records any such row for this email and a batch lead, and after the call the tool `DELETE`s those `message_queue` rows, so nothing is ever retried behind the tool's back.
  2. *Pre-existing rows Mautic reuses.* Mautic can defer a recipient using an existing queue row without dispatching another event, so recipients in the batch with no stat, no error and no captured row are counted against a retry-eligibility query: a `message_queue` row for this email and lead with `success = 0` and `attempts < max_attempts`.
  Both groups count toward `queued_count`; only the rows the tool itself created are deleted. A result with any queued recipient carries a message explaining that this tool removes the queue entries it creates because a retry would look up the address again. `tests/functional/send.sh` pins both paths: a fresh frequency deferral leaves zero `message_queue` rows, while a pre-existing unsuccessful row with retries left is reported as queued, **retained** (still the same row id afterwards), and charged to the hourly budget.
- **Failed.** Mautic's per-recipient error map, returned by `sendEmail` (`return_errors` on). For direct contact sends up to ten failure messages are returned (keyed by contact id); segment batches do not echo them.
- **Skipped.** The remainder: `count(recipients) − sent − queued − failed`. These are confirmed recipients that dropped out with no error — e.g. dropped by the segment eligibility recheck, or sitting only on terminal queue rows (exhausted `attempts >= max_attempts` or already `success`), which are neither delivered nor retry-eligible and are left untouched. The functional test asserts terminal rows are all reported `skipped` with both recipients still charged.

If Mautic returns `false` from `sendEmail` instead of an error map, `sendBatch()` throws (`Mautic did not send the email.`), which lands in the delivery-error audit path above.

The hourly budget counts everything except failures and discarded queue entries: `budget_count` per batch is `count(batch) − count(errors) − discarded`. Queued and skipped recipients are therefore charged: Mautic may still act on a reused terminal row, and the tool cannot un-send anything it counted.

## Test email

`mautic_send_test_email` (in `Tools/WriteTools.php`, scope `mcp:write`, not gated by the send switches) sends a sample only to the signed-in Mautic user's own address, via `sendSampleEmailToUser`, so it fails if that user has no valid address. The user needs view access on the email, and it works for drafts. Tokens are filled from a fake sample contact (`prepareFakeContactWithPrimaryCompany`), or from a real contact (`previewContactId`, which the user must be able to view) enriched with company data. Nothing is published and no statistics are recorded; a `send_test` audit entry is written.
