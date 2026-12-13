# Engagement reporting in Cortex

Use `mautic_report_engagement` to compare retained Mautic sends. Treat the results as evidence for human review. An open can come from a privacy proxy, a redirect from a security scanner, and a genuine reader can block tracking. No person is scored or contacted.

## Connect

| Capability | PHP plugin | Standalone REST bridge |
|---|---|---|
| Connection | HTTPS Mautic `/mcp`, OAuth with `mcp:read` | [Standalone setup](../standalone/README.md), a separate REST credential |
| Email discovery | `mautic_list_emails` | Same name, selected fields including `sentCount` and `readCount` when returned |
| Lifetime totals | `mautic_get_email_stats` includes variants, current suppression and broad email hits | `mautic_compare_email_counters` compares 2–6 selected IDs with one grant. Missing counters and undefined ratios are null |
| Windows, unique people, attributed clicks and cohorts | `mautic_report_engagement` | Unavailable |

Follow the [plugin setup](../README.md#quick-start). Allow the Cortex OAuth callback host with `mautic:mcp:setup --redirect-host=<host>`. Configure the HTTPS MCP URL in an OAuth-capable Cortex environment and authorise a dedicated read-only account. Leave write, send and destructive operations disabled. Check `tools/list` for the read-only report before asking questions. A Cortex environment limited to the standalone header cannot invoke PHP reports through that header. Never put credentials into prompts.

Each selected email and child variant requires view access. Reports require both own and other contact view permissions, including for totals. Own-only users are denied. Campaign filters require access to that campaign. Segment and send-list grouping require both segment views. Conversion reports also require both page and form views. The hidden companies group disables company membership reporting.

## What Mautic retains

Inspected [7.2.3 send stats](https://github.com/mautic/mautic/blob/7.2.3/app/bundles/EmailBundle/Entity/Stat.php) and [page hits](https://github.com/mautic/mautic/blob/7.2.3/app/bundles/PageBundle/Entity/Hit.php). Both mappings match 7.3.0. Checked columns against a fresh 7.3.0 MariaDB installation. This establishes schema availability only. Before interpreting an instance, compare the earliest and latest non-null send, first-read and redirect dates with its cleanup schedule and known mailouts. Check for deleted contacts, missing redirects and disabled tracking. No fixed retention period or complete historical coverage is assumed.

| Evidence | Interpretation |
|---|---|
| email_stats.id, email_id, lead_id, date_sent, is_failed | One retained contact send record per ID. Nonfailed records count as sent, failures separately. Queue state and confirmed delivery are unavailable. Deleted or anonymous contacts drop out. No batch ID is inferred from send proximity. |
| source = campaign.event and source_id | [Campaign step](https://github.com/mautic/mautic/blob/7.3.0/app/bundles/EmailBundle/EventListener/CampaignSubscriber.php) linked through surviving campaign_events. A reused email alone proves no campaign. |
| list_id | Recorded source list where present. Other segment, company, tag, field, subject and topic values are current. A changed profile can move historical sends between groups. |
| date_read | [First recorded read](https://github.com/mautic/mautic/blob/7.2.3/app/bundles/EmailBundle/Model/EmailModel.php) per send. Repeat opens cannot be reconstructed reliably from a lifetime counter or the capped 1,000 detail entries. |
| page_hits with email source, matching source_id, lead and redirect | Count each redirect at or after a nonfailed send only when that is the sole eligible retained send, even outside the filter. Ambiguous hits are excluded and reported once before audience/link filters. Purged sends can hide ambiguity. Ordinary page views are excluded. Use the current page_redirects destination without credentials, query or fragment. Non-HTTP destinations group as unknown. Recognised operational paths have trailing tokens removed and are marked possible_operational_link. Review remaining paths before inferring interest. Automation stays null without positive evidence. |
| lead_donotcontact | Current state, mutable after resubscription. Frequency reports count current email suppression among selected contacts, regardless of cause or email. Historical bounced, unsubscribed, churn and their rates are unavailable. A historical rate would require deduplicated attributed events divided by nonfailed sends. |

Windows use local calendar dates with an exclusive end. Timestamps in results are UTC. Observation defaults to the send window. Extend it to include late events. A future end marks incomplete data. Calendar buckets group **sends**, using local days, ISO weeks or months. Compare cohorts at similar maturity. A contact with ambiguous clicks alone is uncertain and excluded from inactive. Use cohort uncertain to inspect these cases.

Open rate and CTR divide distinct openers and clickers respectively by distinct nonfailed recipients. Click-to-open divides contacts with both signals by openers. Zero denominators yield null. Click-only contacts still contribute to CTR. Each summary recomputes distinct sets across all selected variants and sends. Never average row percentages or add overlapping memberships. Link CTR uses the filtered report population. Link rows describe sends with that link clicked. Use the all cohort for population rates. Cohort filters select whole contacts across the window. Minimum filters affect displayed groups only.

## Worked questions

Start with “Find the newsletters in our last twelve months and show me their IDs and subjects.” Confirm the relevant IDs from `mautic_list_emails`. Run the following example with real IDs. Rank by last send and take six email rows. Use `group=mailout` to combine each selected parent and its variants. For reused content, narrow the dates or use `group=send` to inspect each attempt, its contact ID and the timestamps of the first recorded read and click. The combined summary is the baseline for the selected IDs.

```json
{"emailIds":[10,11,12,13,14,15],"from":"2025-07-01","until":"2026-07-01","group":"email","timezone":"Australia/Melbourne"}
```

For “Which prospects engaged with cybersecurity this quarter?” select cybersecurity emails by subject or topic, check the actual customer field alias and values with `mautic_list_contact_fields`, then use the following example.

```json
{"emailIds":[10,11],"from":"2026-07-01","until":"2026-10-01","group":"audience","dimension":"customer_type","comparePrevious":true,"timezone":"Australia/Melbourne"}
```

Keep the dates and IDs and change the following arguments for follow-ups.

| Question | Arguments |
|---|---|
| Which industries engaged? | `group=audience, dimension=company.companyindustry, filterBy=customer_type, value=prospect`. Repeat for customers. Use `company.companynumber_of_employees` for size. |
| Which articles attracted prospects? | `group=url, dimension=customer_type, value=prospect`. Inspect destinations for operational links. Switch to domain to consolidate. |
| Which companies had three engaged employees? | `group=company, cohort=engaged, minimum=3`. Use clicked for stronger evidence. Company keys are IDs. Unknown membership is null. |
| Who clicked a particular article? | `group=contact, dimension=company, value="8", cohort=clicked, link="https://example.com/a"`. Look up only necessary IDs. |
| Who should sales review? | Select 90 days and topic IDs. Use `group=contact, minimum=3, comparePrevious=true`. Inspect click change, distinct emails and last click. Check for repeated automated activity and suppression first. |
| Which customers stopped responding? | Select six months, `group=contact, dimension=customer_type, value=customer, comparePrevious=true`. Look for previous openers with positive current sends and zero engagement. Keep cohort all. Use trend stopped_engaging. People present only in the preceding period are labelled no_current_send for all-cohort comparisons at minimum 1. Click trends compare event counts, so check changes in send volume too. |
| How did the Australian financial year progress? | July 1 through the following July 1, `group=month`. Set comparePrevious to true for the preceding financial year. Use day or week for shorter intervals. |
| How did each campaign step perform? | `group=step, campaignId=4`. Use send_list for recorded list IDs or audience with dimension segment for current membership. |
| Did clickers go on to enquire? | `group=conversion, conversionDays=7`. Last attributed click, then a strictly later Mautic page visit, then any strictly later form submission within seven elapsed days of the click and inside observation. One converter per contact. A submission may be unrelated. |
| Does engagement vary by frequency? | `group=frequency`. Keys count retained nonfailed sends per contact. Zero means failed attempts only. With `filterBy=segment, value="2"` and all contacts across campaigns, compare current member count, members without sends this period and members with no retained send for the selected emails. A comparison cannot establish that frequency caused fatigue. |

Prefix published company aliases with `company.`. Membership tests apply to contacts. An employee at multiple companies contributes to each company even if only one matched an industry filter. Use a single published contact alias such as position, country, industry or a configured size, seniority or acquisition field. Membership filters take string IDs. The filter field defaults to dimension. For clicks in the last 90 days from older mailouts, set from to the earliest relevant send and observeFrom to the first day of the click window. Previous comparison uses the preceding whole calendar months for month-aligned windows, including full quarters and years. Day and week groups and other windows use an equal number of local days. Calendar rows match by ordinal bucket, with previous_key identifying the actual bucket. Check partial weeks. Use cohort all to avoid selection bias. Follow nextOffset until null with unchanged arguments. Results are live across pages. Limits are 50 emails including variants, 100 groups per page, 732 days, 20,000 rows per evidence query and 50,000 group memberships. Narrow the request on overflow. Never sum distinct contacts from split reports.

Current suppression drill-down uses `group=contact` and `cohort=current_bounce` or `cohort=current_unsubscribe`. These select contacts with an attempt for the chosen emails who currently have that email-channel suppression reason from any source. They cannot tell which mailout caused it.

## Verification and issue tracking

Run `php -d zend.assertions=1 tests/engagement.php /path/to/mautic` with PDO SQLite and installed Composer dependencies. The synthetic January fixture has five nonfailed sends, three recipients, one opener, three clicks by two people and one excluded ambiguous click. CTR is 66.67%. One contact completes the observed sequence. The quarterly fixture in tests/engagement.php compares January–March 2026 with October–December 2025. One of two customers clicked (50%) and the only prospect clicked (100%). The prospect's top link was /b. A company drill-down returned company 8 and a further link-filtered contact drill-down returned contact 2. Contact 3 opened in the preceding quarter and had a new send with no recorded response. The samples are too small to infer an industry trend.

The functional suite adds OAuth discovery, role denial, a MariaDB send check, a campaign pixel open and two synthetic redirect hits across all 15 groupings.

| Issues | Coverage and remaining evidence |
|---|---|
| #65, #66 | Send and first-open evidence, conservative click attribution, campaign steps, variants and combined rates. Verify production retention and representative mailouts before interpreting gaps. |
| #67, #68, #69 | Current dimensions, source list, contact and link cohorts. No historic DNC cohorts, arbitrary multi-field pivots or inferred human classification. |
| #75 | PHP discovery and REST projection tests. The same-instance REST and PHP check uses one mailout with a single send and open. Use the [Cortex guidance and comparison checklist](../standalone/README.md#cortex-usage-guidance) for the REST bridge. Verify PHP OAuth separately on the target installation. |
| #72, #71, #70 | Company and contact ranking, previous-period evidence, calendar buckets and minimum delays. No historical membership reconstruction. |
| #73, #74 | Observed sequences and frequency with current suppression. Anonymous conversions, historical churn and definitive lifetime never-mailed status remain unavailable. |
