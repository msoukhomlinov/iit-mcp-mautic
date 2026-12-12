# shellcheck shell=bash
# Sourced by run.sh after send.sh and destructive.sh. All records and transport are local fixtures.
echo "Approval previews"
set_params '{"intellectit_mcp_allow_send": true, "intellectit_mcp_allow_segment_send": true, "intellectit_mcp_allow_destructive": true}'
mcp_init "$access"
approval_list="$(mcp_post "$access" '{"jsonrpc":"2.0","id":51,"method":"tools/list"}')"
approval_key='intellectit-mautic/approvalPreview'

check_card() { # <response> <plan> <approve> <decline>
  jq -e --arg key "$approval_key" --arg plan "$2" --arg approve "$3" --arg decline "$4" '
    .result as $r | $r._meta[$key] as $card | $card.presentation as $p |
    $card.v == 1 and $card.plan == $plan and ($card.planHash | test("^[0-9a-f]{64}$")) and
    ($card | has("expiresAt")) and $card.expiresAt == null and $card.requiresApproval == true and
    $p.v == 1 and $p.origin == "connector_preview" and $p.buttons == {approve: $approve, decline: $decline} and
    ($p | has("request_json") | not) and
    ($p.operations | length > 0 and all(.kind == "write" and (has("calls") | not))) and
    ($r.content[1].text == ([
      $p.question, $p.effect, ($p.facts[] | "\(.label): \(.value)"),
      ($p.operations | to_entries[] | "\(.key + 1). \(.value.meaning)"),
      "Options: \($approve) / \($decline)"
    ] | join("\n"))) and
    ([$p, $r.content[1].text] | tostring | contains("@example.com") | not)
  ' <<<"$1" >/dev/null
}

ap_w="$(mk_c approval-winner@example.com Winner 10)"
ap_l="$(mk_c approval-loser@example.com Loser 5)"
ap_email="$(mk_email 'Approval direct' template 1)"
ap_args="{\"emailId\":$ap_email,\"contactIds\":[$ap_w,$ap_l]}"
ap_read="$(call "$send_token" mautic_preview_email_send "$ap_args")"
ap_send="$(call "$send_token" mautic_send_email "$ap_args")"
ap_delete="$(call "$dtoken" mautic_delete_record "{\"type\":\"contact\",\"id\":$ap_l}")"
ap_merge="$(call "$dtoken" mautic_merge_contacts "{\"winnerId\":$ap_w,\"loserId\":$ap_l}")"
check_card "$ap_read" "mautic_send_email:$ap_email" 'Send email' 'Skip send' &&
check_card "$ap_send" "mautic_send_email:$ap_email" 'Send email' 'Skip send' &&
check_card "$ap_delete" "mautic_delete_record:contact:$ap_l" 'Delete contact' 'Keep contact' &&
check_card "$ap_merge" "mautic_merge_contacts:$ap_w:$ap_l" 'Merge contacts' 'Keep both contacts' ||
  fail "approval presentation and plain-text fallback"

ap_covered="$(printf '%s\n' "$ap_send" "$ap_delete" "$ap_merge" |
  jq -sc --arg k "$approval_key" 'map(.result._meta[$k].presentation.operations[0].op) | sort')"
ap_registry="$(jq -c '[.result.tools[] | select(._meta["anthropic/requiresUserInteraction"] == true) | .name] | sort' <<<"$approval_list")"
[[ "$ap_covered" == "$ap_registry" ]] || fail "approval-capable tool registry is missing preview coverage"
jq -es --arg k "$approval_key" '
  .[0].result._meta[$k] == .[1].result._meta[$k] and
  all(.[0:2][]; .result._meta[$k].planHash == (.result.content[0].text | fromjson | .targets_hash)
      and (.result | tostring | contains("@example.com") | not)) and
  .[2].result._meta[$k].planHash == .[2].result.structuredContent.merge_hash and
  (.[2].result._meta[$k].presentation.operations | map(.op)) == ["mautic_merge_contacts", "mautic_delete_record"]
' <(printf '%s\n' "$ap_read" "$ap_send" "$ap_merge") >/dev/null || fail "send preview pin or merge write order"
pass "approval registry, shared send pin, display redaction and text parity"

ap_seg1="$(api -X POST "$BASE/api/segments/new" -d name='Approval first' -d isPublished=1 | jq -r '.list.id')"
ap_seg2="$(api -X POST "$BASE/api/segments/new" -d name='Approval second' -d isPublished=1 | jq -r '.list.id')"
api -X POST "$BASE/api/segments/$ap_seg1/contact/$ap_w/add" >/dev/null
api -X POST "$BASE/api/segments/$ap_seg2/contact/$ap_l/add" >/dev/null
ap_segment_email="$(api -X POST "$BASE/api/emails/new" -d name='Approval batches' -d subject='Approval batches' \
  -d emailType=list -d isPublished=1 -d 'customHtml=<p>Fixture</p>' \
  -d "lists[]=$ap_seg1" -d "lists[]=$ap_seg2" | jq -r '.email.id')"
ap_batch="$(call "$send_token" mautic_preview_email_send "{\"emailId\":$ap_segment_email,\"segmentIds\":[$ap_seg2,$ap_seg1]}")"
check_card "$ap_batch" "mautic_send_email:$ap_segment_email" 'Send email' 'Skip send' &&
jq -e --arg k "$approval_key" --arg s1 "$ap_seg1" --arg s2 "$ap_seg2" '
  .result._meta[$k].presentation.operations as $op |
  ($op | map(.op)) == ["mautic_send_email", "mautic_discard_send_deferrals", "mautic_send_email", "mautic_discard_send_deferrals"] and
  ($op[0].meaning | endswith("segment #\($s2).")) and ($op[2].meaning | endswith("segment #\($s1)."))
' <<<"$ap_batch" >/dev/null || fail "segment approval writes must follow delivery order"
pass "segment preview lists every send batch and its conditional queue cleanup in order"

ap_blocked="$(call "$dtoken" mautic_delete_record "{\"type\":\"email\",\"id\":$ap_email}")"
jq -e --arg k "$approval_key" '(.result._meta[$k] == null) and (.result.content[0].text | fromjson | .can_delete == false)' \
  <<<"$ap_blocked" >/dev/null || fail "blocked delete advertises approval"
for ap_refusal in \
  "$(call "$send_token" mautic_send_email "{\"emailId\":$ap_email,\"contactIds\":[$ap_w],\"confirm\":true,\"expectedRecipientCount\":1}")" \
  "$(call "$dtoken" mautic_delete_record "{\"type\":\"contact\",\"id\":$ap_l,\"confirm\":true}")" \
  "$(call "$dtoken" mautic_merge_contacts "{\"winnerId\":$ap_w,\"loserId\":$ap_l,\"confirm\":true}")"; do
  jq -e --arg k "$approval_key" '.result.isError and (.result._meta[$k] == null)' <<<"$ap_refusal" >/dev/null ||
    fail "missing approval proof must be refused without an approval card"
done
[[ "$(db "SELECT points FROM leads WHERE id IN ($ap_w,$ap_l) ORDER BY id")" == $'10\n5' &&
   "$(db "SELECT COUNT(*) FROM emails WHERE id IN ($ap_email,$ap_segment_email)")" == 2 &&
   "$(db "SELECT COUNT(*) FROM email_stats WHERE email_id IN ($ap_email,$ap_segment_email)")" == 0 &&
   "$(db "SELECT COUNT(*) FROM message_queue WHERE channel = 'email' AND channel_id IN ($ap_email,$ap_segment_email)")" == 0 ]] ||
  fail "approval preview or refusal mutated a business record"
pass "preview and refused confirmation leave fixture records and delivery unchanged"

set_params '{"intellectit_mcp_caller_mode": "unattended"}'
ap_auto="$(call "$send_token" mautic_send_email "$ap_args")"
jq -e --arg k "$approval_key" '
  .result._meta[$k].requiresApproval == false and (.result.content[1].text | startswith("Deliver the email")) and
  (.result.content[1].text | contains("Options:") | not)
' <<<"$ap_auto" >/dev/null || fail "unattended approval fallback must not prompt"
pass "unattended display keeps the send preview without asking a person"
set_params '{"intellectit_mcp_caller_mode": "attended", "intellectit_mcp_allow_destructive": false}'
mcp_init "$access"
