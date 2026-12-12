# shellcheck shell=bash disable=SC2154
# A malformed target must reject the whole change, including the valid first ID.
for bad_id in '"12x"' '"12"' true 1.9 '[42]' 0 -1 null; do
  rejected="$(call "$contacts_token" mautic_change_segment_contacts "{\"segmentId\":$sid,\"action\":\"add\",\"contactIds\":[$cid,$bad_id]}")"
  jq -e '.error.code == -32602 or .result.isError == true' <<<"$rejected" >/dev/null \
    || fail "accepted malformed contact ID $bad_id"
done
[[ "$(db "SELECT COUNT(*) FROM lead_lists_leads WHERE leadlist_id = $sid AND lead_id = $cid")" == 0 ]] \
  || fail "mixed ID batch saved the valid contact"
duplicate_preview="$(result "$(call "$contacts_token" mautic_change_segment_contacts "{\"segmentId\":$sid,\"action\":\"add\",\"contactIds\":[$cid,$cid],\"dryRun\":true}")")"
jq -e --argjson id "$cid" '.results == [{id:$id,status:"added"}]' <<<"$duplicate_preview" >/dev/null \
  || fail "duplicate ID preview"
pass "malformed ID batches make no changes and duplicate IDs resolve once"
