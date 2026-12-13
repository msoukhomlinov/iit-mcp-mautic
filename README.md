# intellectit/mautic-mcp-bundle


[Model Context Protocol](https://modelcontextprotocol.io) server for
Mautic 7 at `/mcp` (Streamable HTTP). It is built on the official
[MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk).

## Quick start

Needs **Mautic 7.2+** (Composer install) with **PHP 8.4+**, served over **https**, and cron running as for any Mautic.

```bash
# 1. Install
composer config repositories.intellectit-mcp vcs https://github.com/msoukhomlinov/iit-mcp-mautic
composer require intellectit/mautic-mcp-bundle:dev-main
php bin/console mautic:plugins:reload

# 2. Create the OAuth keys and allow your client's redirect host (claude.ai, claude.com,
#    chatgpt.com and localhost are allowed by default), then rebuild the cache
php bin/console mautic:mcp:setup
php bin/console cache:clear

# 3. Check everything
php bin/console mautic:mcp:setup --check
```

Then add `https://<your-mautic>/mcp` as a custom connector in Claude or ChatGPT and sign in with a Mautic user. Every call runs with that user's Mautic role. The server is **read-only** until you enable more (see Operator settings).

Re-running `mautic:mcp:setup` keeps existing keys; `--force` replaces them and signs every client out. `--redirect-host=<host>` (repeatable) allows another client host. Setting the keys by hand or from the environment (`MAUTIC_OAUTH_PRIVATE_KEY`, `MAUTIC_OAUTH_ENCRYPTION_KEY`) also works, see [kopexa/mautic-oauth-bundle](https://github.com/kopexa-grc/mautic-oauth-bundle).

A Mautic administrator can also ask the connected assistant to run `mautic_setup_status`: it reports the same checks (site URL, keys, redirect hosts, enabled tiers, cron) without showing secrets and changes nothing. Mautic's own "API enabled" setting is **not** needed (covered by `tests/functional/setup.sh`).

### Mautic settings

| What | Why |
|---|---|
| Site URL (Settings, Configuration) is the public **https** address | token audience and OAuth issuer derive from it; a wrong URL makes every token fail |
| `/mcp`, `/.well-known/*` and `/oauth2/*` reach Mautic (reverse proxy) and the `Authorization` header is forwarded | clients cannot sign in or call the server otherwise |
| Cron: `mautic:segments:update`, `mautic:campaigns:update`, `mautic:campaigns:trigger`, `mautic:emails:send`, `mautic:broadcasts:send` | campaigns built through this server are run by Mautic's scheduler, not by the server |
| A Mautic role per connecting user (below) | the server never grants more than the user's role |

**Roles.** Create a role for the people who connect and give it only what the tools need; scopes and operator tiers can only narrow it further. Read tools need View (own or others) on Contacts, Segments, Emails and Campaigns; Points, Stages and Projects tools need View on those. Write tools need Create/Edit on the same objects (contacts and companies, segments, emails, campaigns, points and triggers, stages; contact fields need Full on Custom Fields). `mautic_setup_status` needs an administrator.

### Operator settings

Set these in `config/local.php`.

| Parameter | Default | Effect |
|---|---|---|
| `intellectit_mcp_allowed_origins` | `[]` | allow listed browser origins to access `/mcp` across origins |
| `intellectit_mcp_allow_write` | `false` | register the write tools (drafts, contacts, segments, scoring, campaign flows) |
| `intellectit_mcp_live_campaign_edits` | `false` | allow changes to running campaigns (also scope `mcp:campaigns:live`) |
| `intellectit_mcp_allow_send` / `_allow_segment_send` | `false` | register email sending / allow whole segments (scope `mcp:send`) |
| `intellectit_mcp_allow_destructive` | `false` | register delete and merge (scope `mcp:destructive`) |
| `intellectit_mcp_caller_mode` | `attended` | `unattended` for cron or agent callers: no questions to a person |
| `intellectit_mcp_send_max_recipients` / `_send_max_per_hour` | 100 / 500 | per-call and rolling hourly send caps |
| `intellectit_mcp_hidden_groups` | `[]` | hide tool groups your team does not use: any of `points`, `stages`, `projects`, `companies` (smaller context for the assistant; the instructions stop mentioning them) |

For a cross-origin browser client, add its origin to the array in `config/local.php`, for example `$parameters['intellectit_mcp_allowed_origins'] = ['https://app.example.com', 'http://localhost:3000'];`. Use the exact browser origin (scheme, host and any non-default port, with no path or trailing slash), then run `php bin/console cache:clear`. The allowlist defaults to empty. The plugin rejects unlisted cross-origin requests with HTTP 403. Same-origin clients and requests without Origin remain supported. Tool requests from every client require an OAuth bearer token.

**Browser preflight on stock Mautic 7.2.3.** Mautic answers `OPTIONS` before the bundle and its global CORS middleware does not advertise the MCP session and protocol headers. If you opt in to cross-origin browser access, configure the reverse proxy to answer preflight for the exact `/mcp` path using the same allowlist. For example, with Nginx, put the `map` directives in `http` and the `location` in your existing Mautic `server` block. Keep the usual Mautic upstream and forwarded-header settings in this location.

```nginx
map $http_origin $mcp_allowed_origin {
    default "";
    ~^https://app\.example\.com$ $http_origin;
    ~^http://localhost:3000$    $http_origin;
}

map "$request_method:$http_access_control_request_method" $mcp_preflight {
    default 0;
    ~^OPTIONS:.+$ 1;
}

location = /mcp {
    if ($mcp_preflight) {
        add_header Access-Control-Allow-Origin $mcp_allowed_origin;
        add_header Access-Control-Allow-Methods "GET, POST, DELETE";
        add_header Access-Control-Allow-Headers "Accept, Authorization, Content-Type, Last-Event-ID, Mcp-Protocol-Version, Mcp-Session-Id, Mcp-Method, Mcp-Name";
        add_header Vary Origin;
        return 204;
    }

    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Authorization $http_authorization;
    proxy_pass http://mautic_upstream;
}
```

Nginx omits `Access-Control-Allow-Origin` when the origin is unlisted. If the client uses `Mcp-Param-*` headers, add the specific header names it uses to `Access-Control-Allow-Headers`. The bundle supplies the CORS headers on tool responses.

Claude, ChatGPT and other MCP clients can:

- read contacts, segments, emails, campaigns and email statistics (sent, opened, clicked, bounced, unsubscribed; lifetime totals per email); list who was sent or opened an email with the search terms `email_sent:<id>` and `email_read:<id>`
- copy an existing email into a new unpublished draft (`copyFromId`: keeps theme, content, sender and topic, never the audience) and record an unsubscribe request (`unsubscribe: true` on a contact: adds to the email Do Not Contact list, never removes or changes an entry)
- create **unpublished** emails and campaigns
- create emails in the brand theme from panels and elements (themes with a
  block library, e.g. Kopexa; these tools are listed only when such a theme is installed), editable in Mautic's builder, and send a
  test to oneself
- create and update contacts and companies (matched by their unique
  fields, up to 100 per call), add custom fields, build static and dynamic
  segments (filters on fields, tags and behaviour), e.g. to sync with a CRM.
  Adding contacts to a segment can start running campaigns and segment
  emails for them; results and dry runs report it
- read a contact's activity (opens, clicks, visits, forms, points)
- summarise a segment (size, static or dynamic, filters, last rebuild, sample contacts), find duplicate contacts by email, phone or mobile, and check a campaign's health (contacts, scheduled and overdue steps, recent failures with reasons, warnings)
- give emails their topic (Mautic categories): recipients switch topics off
  in their email preferences, Mautic then skips those emails for them;
  emails without a topic come with a warning
- set up lead scoring: point groups, point actions (points for visits,
  downloads, forms, emails) and point triggers (tag, segment, stage,
  campaign or email when a contact reaches a score), all **unpublished**,
  and give contacts points. Mautic fires published triggers when a contact
  crosses their score; dry runs list the ones that would fire
- manage stages (lifecycle phases, created **unpublished**) and move
  contacts between published stages; group emails, campaigns, segments,
  forms, stages, ... into projects (Mautic 7)
- build and edit complete campaign flows (actions, decisions, conditions,
  waits). This also works on **running** campaigns, where changes are live:
  Mautic's scheduler executes them and may send emails. Publishing and
  email sending is a separate opt-in tier (see Sending email).

Every call runs with the Mautic permissions of the user who approved the
client. OAuth 2.1 comes from
[kopexa/mautic-oauth-bundle](https://github.com/kopexa-grc/mautic-oauth-bundle).

Design and safety model: [SCOPING.md](SCOPING.md) and [docs/architecture.md](docs/architecture.md).

`mautic_find_duplicate_contacts` scans the newest 500,000 contacts and returns up to `limit` groups, largest first. In each group, `contacts` is the full count within that scan, `contact_ids` lists up to 100 IDs in ascending order, and `contact_ids_truncated` is true when the group contains more than 100 contacts.


> **Tool names:** every tool is prefixed `mautic_` (for example `mautic_get_contact`), unlike the upstream Kopexa bundle. Clients and prompts written for the upstream names must be updated.

## Capability gating

Write tools (everything that creates or changes data) are **off by default**: they are not listed in `tools/list` and cannot be called, whatever scopes a token holds. An operator enables them in `config/local.php`:

```php
$parameters['intellectit_mcp_allow_write'] = true;
```

Token scopes (`mcp:write`, `mcp:contacts:write`, `mcp:campaigns:live`) still apply on top of this. The send tools are a separate tier (see below). Delete and merge are a further tier (see Sending email, below); a raw-API tool is not built.

`mautic_upsert_contacts` reports a failed row when its unique identifiers match more than one contact. Dry runs and writes both report the conflict, and the conflicting row leaves the matched contacts untouched. Correct the identifiers on that row before retrying it.

## Sending email (opt-in)

`mautic_preview_email_send` and `mautic_send_email` can email real recipients. They are **off by default** and are not even listed until an operator turns them on in `config/local.php`:

```php
$parameters['intellectit_mcp_allow_send'] = true;           // register the send tools
$parameters['intellectit_mcp_send_max_per_hour'] = 500;     // recipients per rolling hour, all users; 0 = no hourly limit
$parameters['intellectit_mcp_allow_destructive'] = true;    // register delete and merge (also needs scope mcp:destructive)
$parameters['intellectit_mcp_caller_mode'] = 'unattended';  // default 'attended'; unattended: instructions never ask a person, send_email does not request a human prompt
$parameters['intellectit_mcp_allow_segment_send'] = false;  // also allow whole segments
$parameters['intellectit_mcp_send_max_recipients'] = 100;   // cap per call
$parameters['intellectit_mcp_send_ignore_dnc'] = false;     // keep false, see below
```

- The token also needs the opt-in scope `mcp:send`.
- `mautic_send_email` without `confirm=true` returns the preview, including a sample of up to 10 recipient IDs, warnings and blockers. Confirm with the same selection, `expectedRecipientCount` from `recipient_count` and `targetsHash` from `targets_hash`. The hash covers the email revision, message content, sender settings, effective Do Not Contact override, selected contact or segment IDs, and every resolved recipient ID and address within the cap. If any of these changes, preview again before confirming.
- Email can also go out indirectly, outside this tier: steps added to running campaigns (needs `intellectit_mcp_live_campaign_edits`, off by default, and scope `mcp:campaigns:live`), contacts entering running campaigns through segments, and published point triggers.
- Unpublished emails are never sent: a person publishes them in Mautic.
- Target either contacts (`contactIds`) or the email's own segments (`segmentIds`, segment emails only). For segments, the tool selects eligible contacts in the requested segment order and by ascending contact ID within each segment. A contact in several selected segments counts once. If a confirmed recipient becomes ineligible before delivery, the tool skips them without adding a replacement.
- Confirmed sends report `sent_count`, `queued_count`, `failed_count`, and `skipped_count`. The skipped count covers confirmed recipients who became ineligible or had no recorded send, active queue entry, or failure. Direct sends also return the preview's `excluded` contacts. The tool removes any queue entries it creates because deferred delivery would reload their addresses. Removed entries do not use the hourly budget.
- Contacts on Do Not Contact and contacts without a valid address are skipped. Direct contact previews identify excluded contacts. `intellectit_mcp_send_ignore_dnc` overrides Do Not Contact for direct contact sends only. Do not enable it unless you are certain of your legal basis: emailing unsubscribed people can breach the Spam Act, GDPR and similar rules.

After upgrading, discard pending send and merge previews. To confirm a merge, repeat the winner and loser IDs and pass `confirm=true`, `expectedLoserId` from `loser.id` and `mergeHash` from `merge_hash`. Older merge calls without the hash are refused.

Pass target ID arrays as positive JSON integers. For company membership changes, use `dryRun=true` to inspect `would_add` or `would_remove` before applying. For writes without a server preview, present the exact proposed inputs and effects before calling. Stop if the target or effect is uncertain.

For contact search and segment, campaign and email lists, start at offset zero. Use the returned `nextOffset` until it is null. The operator can cap page size below the requested limit.

Hosts can render the [approval preview contract](docs/architecture.md#approval-preview-contract) for email sends, record deletions and contact merges.

See [Engagement reporting in Cortex](docs/engagement.md) for metric definitions, permissions and example queries.

## Development

- `bin/check.sh` checks the package (PHP lint, `composer validate`, version
  consistency). CI runs it only for release tags and on demand (Actions, ci, Run workflow).
- `tests/functional/run.sh` installs the plugin into a real Mautic 7 and
  tests it over HTTP; CI runs it on PHP 8.4 and 8.5. The tool tests are
  split by topic (`core.sh`: drafts, scopes, campaign flows run by
  Mautic's cron, running campaigns and their locks, roles;
  `scenarios.sh`: two realistic campaigns incl. a tracked email open;
  `contacts.sh`, `crm.sh`, `points.sh`, `stages.sh`, `topics.sh`, then
  `insight.sh`, `send.sh`, `surface.sh` (served tools, instructions) and `gating.sh`).
  `stateless.sh` adds `2026-07-28` tool discovery, a read call, and a scope denial without a session ID.
  `setup.sh` (setup command and status tool, with Mautic's API setting off) and `inspector.sh` are run by hand.
- [kopexa-grc/mautic-stack](https://github.com/kopexa-grc/mautic-stack)
  only tests the integration in its image: discovery behind the public
  URL, MCP sessions across replicas, the operator switch via environment,
  brand layouts with its themes.
- **Commits** follow [Conventional Commits](https://www.conventionalcommits.org)
  (`feat:`, `fix:`, `docs:`, `chore:` …); they drive versions and the changelog.
- **Releases** are automated with
  [release-please](https://github.com/googleapis/release-please): run it by hand (Actions, release-please) and it opens a
  release PR that bumps `VERSION`, the plugin version and `McpServerFactory::VERSION` and
  `CHANGELOG.md`. Merging it tags `v<version>` and creates the GitHub
  release.
- **Dependencies** are kept current by Renovate, once a month
  (security fixes immediately). Composer constraint updates
  are committed as `fix(deps):` and so lead to a patch release; CI-only
  updates (`ci:`) do not.

Apache-2.0 · IntellectIT, forked from [kopexa-grc/mautic-mcp-bundle](https://github.com/kopexa-grc/mautic-mcp-bundle) by [Kopexa](https://kopexa.com)

## Standalone REST server

For a separate read-only HTTP service that uses the Mautic REST API without installing this PHP plugin, see [standalone](https://github.com/msoukhomlinov/iit-mcp-mautic/tree/main/standalone).
