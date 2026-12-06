# Changelog

## [0.9.0](https://github.com/msoukhomlinov/iit-mcp-mautic/compare/v0.8.0...v0.9.0) (2026-12-06)


### Features

* add shared Mautic approval previews ([#40](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/40)) ([4406f65](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/4406f65f6005a44814d36aa851f57a62bc259c1c))
* audit send previews ([#20](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/20)) ([ff9b118](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/ff9b118c9b71424ff067a4f6ec7c93210790bea6))
* contacts and segments: upsert_contacts, create_segment, segment membership, list_contact_fields ([ab9ef82](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/ab9ef829b421618c511fc439d7df47705ea739e5))
* CRM and brand email tools: companies, custom fields, dynamic segments, layouts, test email, activity ([1823d13](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/1823d130521a5f0c3c1fe5b4e426ce3d416c0bb7))
* declare the mcp:* scopes to the authorization server ([5b5c222](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/5b5c222fc649799eb6bd5eaf0fa598291f5705cb))
* email and campaign team hardening from the capability review ([#19](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/19)) ([6dab09d](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/6dab09d8c927754275ca98b47f5667adc1ce970a))
* email topics (categories) for the preference center ([902a540](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/902a540a1b29a28c7bd90a04b3b1399fbd51f6f6))
* lead scoring tools: point groups, point actions, point triggers, contact points ([c274c20](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/c274c208ce08a62761f936c747307e3557f6790d))
* MCP server for Claude, ChatGPT and other AI assistants ([#2](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/2)) ([03733bd](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/03733bd48d7062a71577e9af6d6e3c8668dc077e))
* **mcp:** build complete campaign flows (actions, decisions, conditions, waits) ([668a13b](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/668a13b0736c18944e951839d04bea51824490d1))
* **mcp:** edit campaign flows, including running campaigns ([873054d](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/873054d944e3ce471ef403190b03ca6bffcaedcd))
* **mcp:** lock for running campaigns (scope + operator switch) ([5169eb9](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/5169eb9cc247347dbb9f1d2d9037b08d5a408367))
* setup command, mautic_setup_status tool and Quick start docs ([#17](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/17)) ([cfb2c1a](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/cfb2c1a8350ff49956d1c7630f54f20781fd8dd7))
* stages and projects ([fd1d07d](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/fd1d07d0d152be840b43929a6e9ece277096d4c5))


### Bug fixes

* 403 insufficient_scope names all regular scopes ([6c1a7b5](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/6c1a7b54dbf80a1a6fa8b6a9e93b3f3978ad4e60))
* bind email confirmation to resolved recipients ([#32](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/32)) ([95b65c0](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/95b65c048ea684624a230a195055beac92e2179f))
* configure allowed MCP browser origins ([#36](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/36)) ([5a46bf4](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/5a46bf4ae2b97208b69a06b86eb79f17e584d27b))
* harden operator flags, upserts, campaign edits and CI from a whole-repo review ([#21](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/21)) ([cd60b4a](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/cd60b4a70be04aa0cf29cf5607c912c3bc91627a))
* reject ambiguous contact upsert matches ([#33](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/33)) ([ef7f95d](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/ef7f95d382bca45a5ae5656a38b664bd67bd6079))
* require Mautic ^7.2, the versions this plugin is tested with ([5a077bd](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/5a077bd0b289f4bab79ae6eb595b4e57f0e9e9f2))
* require PHP ~8.4, the versions this plugin is tested on ([16697bd](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/16697bd4b0bea09b823147dfdef58db485f85715))
* return complete IDs for large duplicate contact groups ([#34](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/34)) ([93ae747](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/93ae74737d0cee94037f21e1ab9eebbdc537519a))
* view-own contact lists follow ownership, and refuse deleting an email used by a campaign step ([#23](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/23)) ([f282adb](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/f282adb751dcc9a042b9c7ad6cd31b78d499e5f4))


### Performance

* count project items with grouped queries and bound the duplicate finder ([#22](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/22)) ([36d1b4e](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/36d1b4e07f723409c62e1cfa554cef8edd6c733b))


### Documentation

* **mcp:** running campaigns are live; warn about it in tool results ([891772e](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/891772eec42cb236b70de336d57575daa9f04898))
* **openwiki:** add repository wiki ([#24](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/24)) ([da9b7b3](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/da9b7b3ddfcac57037bd3d28b294de70db25aa85))
* **openwiki:** refresh repository wiki ([#25](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/25)) ([08d6842](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/08d6842d6a1a10ef277fced046bf31b00e4b22d2))
* **openwiki:** refresh repository wiki ([#38](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/38)) ([994ce6b](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/994ce6bc02b1cdf114eb782c231a021042f3cf65))
* point security, support and source links at this repository; add .gitignore ([#18](https://github.com/msoukhomlinov/iit-mcp-mautic/issues/18)) ([55a9372](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/55a9372f6c07fe3f6fed60a12be90f9b12686b72))
* the repository is public, drop the Composer token step ([f7efec6](https://github.com/msoukhomlinov/iit-mcp-mautic/commit/f7efec6e48140f75f0a93ddc75856567f9b44b9b))

## [0.8.0](https://github.com/kopexa-grc/mautic-mcp-bundle/compare/v0.7.0...v0.8.0) (2026-11-05)


### Features

* email topics (categories) for the preference center ([902a540](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/902a540a1b29a28c7bd90a04b3b1399fbd51f6f6))

## [0.7.0](https://github.com/kopexa-grc/mautic-mcp-bundle/compare/v0.6.1...v0.7.0) (2026-11-03)


### Features

* lead scoring tools: point groups, point actions, point triggers, contact points ([c274c20](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/c274c208ce08a62761f936c747307e3557f6790d))
* stages and projects ([fd1d07d](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/fd1d07d0d152be840b43929a6e9ece277096d4c5))

## [0.6.1](https://github.com/kopexa-grc/mautic-mcp-bundle/compare/v0.6.0...v0.6.1) (2026-11-03)


### Bug fixes

* 403 insufficient_scope names all regular scopes ([6c1a7b5](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/6c1a7b54dbf80a1a6fa8b6a9e93b3f3978ad4e60))

## [0.6.0](https://github.com/kopexa-grc/mautic-mcp-bundle/compare/v0.5.0...v0.6.0) (2026-11-02)


### Features

* CRM and brand email tools: companies, custom fields, dynamic segments, layouts, test email, activity ([1823d13](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/1823d130521a5f0c3c1fe5b4e426ce3d416c0bb7))

## [0.5.0](https://github.com/kopexa-grc/mautic-mcp-bundle/compare/v0.4.1...v0.5.0) (2026-11-02)


### Features

* contacts and segments: upsert_contacts, create_segment, segment membership, list_contact_fields ([ab9ef82](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/ab9ef829b421618c511fc439d7df47705ea739e5))
* declare the mcp:* scopes to the authorization server ([5b5c222](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/5b5c222fc649799eb6bd5eaf0fa598291f5705cb))

## [0.4.1](https://github.com/kopexa-grc/mautic-mcp-bundle/compare/v0.4.0...v0.4.1) (2026-11-02)


### Bug fixes

* require Mautic ^7.2, the versions this plugin is tested with ([5a077bd](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/5a077bd0b289f4bab79ae6eb595b4e57f0e9e9f2))
* require PHP ~8.4, the versions this plugin is tested on ([16697bd](https://github.com/kopexa-grc/mautic-mcp-bundle/commit/16697bd4b0bea09b823147dfdef58db485f85715))

## 0.4.0 – 2026-11-02

- Changes to running campaigns need the scope `mcp:campaigns:live` (granted per client on the consent page, opt-in).
- They also need the instance switch `kopexa_mcp_live_campaign_edits` (Helm `mautic.mcp.liveCampaignEdits`).
- Dry runs report `live_effects.save_allowed` and the reason.
- Requires `kopexa/mautic-oauth-bundle` ^0.2.

## 0.3.2 – 2026-11-02

- Results for running campaigns contain `live_effects`: the outbound steps that were added or changed, and the contacts in the campaign.

## 0.3.1 – 2026-11-02

- Tag fields accept tag names. Missing tags are created, as the builder's tag widget does.
- Fields the builder always posts are filled in: empty multi-selects and interval fields.
- Emails in `email.send.to.user` are checked for permission and template type.

## 0.3.0 – 2026-11-01

- `get_campaign` returns the flow in the `set_campaign_steps` format.
- `set_campaign_steps` applies a diff. Existing steps keep their ID and contact history.
- New tools: `update_campaign_step`, `add_campaign_step`, `remove_campaign_step`, all with `dryRun`.
- Running campaigns:
  - steps can be changed and added
  - steps cannot be moved
  - steps can be removed only with confirmation, optionally redirecting waiting contacts

## 0.2.0 – 2026-11-01

- Complete campaign flows: `list_campaign_step_types`, `describe_campaign_step_type`, `set_campaign_steps`.
- Steps are validated through each step type's own form and follow the builder's connection rules.

## 0.1.0 – 2026-11-01

- MCP server (official PHP SDK, Streamable HTTP) at `/mcp`.
- Tokens are verified against `kopexa/mautic-oauth-bundle`.
- Read tools for contacts, segments, emails, statistics and campaigns.
- Draft tools for emails and campaigns.
- Every call runs with the Mautic role of the approving user.
