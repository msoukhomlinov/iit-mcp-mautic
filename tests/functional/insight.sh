# shellcheck shell=bash
# Insight tools (read-only): segment summary, duplicate finder, campaign health.
# Sourced by run.sh after the other tests (uses $read_token and $campid from core.sh).
seg_id="$(result "$(call "$read_token" mautic_list_segments '{}')" | jq -r '.segments[0].id')"
seg="$(result "$(call "$read_token" mautic_get_segment_summary "{\"id\":$seg_id,\"sampleSize\":2}")")"
jq -e --argjson i "$seg_id" '.id == $i and (.contacts | type == "number") and (.type == "static" or .type == "dynamic") and (.filters | type == "array")' <<<"$seg" >/dev/null \
  && pass "mautic_get_segment_summary (#$seg_id: $(jq -r '.type' <<<"$seg"), $(jq -r '.contacts' <<<"$seg") contacts)" || { echo "$seg" | head -c 800; fail "mautic_get_segment_summary"; }
jq -e '(.sample // []) | length <= 2' <<<"$seg" >/dev/null && pass "mautic_get_segment_summary honours sampleSize" || fail "sample too large"
[[ "$(call "$read_token" mautic_get_segment_summary '{"id":999999}' | jq -r '.result.isError')" == true ]] \
  && pass "mautic_get_segment_summary: unknown segment is an error" || fail "unknown segment accepted"

out="$(db_exec "INSERT INTO leads (date_added, is_published, points, email) VALUES (NOW(), 1, 0, 'dupe-check@example.com'), (NOW(), 1, 0, ' DUPE-Check@Example.com '), (NOW(), 1, 0, 'dupe-check@example.com')" 2>&1)" || { echo "$out" | head -c 600; fail "could not create duplicate contacts"; }
dup="$(result "$(call "$read_token" mautic_find_duplicate_contacts '{"field":"email"}')")"

dupe_rows=()
for ((dupe_index = 0; dupe_index < 100; dupe_index++)); do
  dupe_rows+=("(NOW(), 1, 0, 'dupe-check-large@example.com')")
  dupe_rows+=("(NOW(), 1, 0, 'dupe-check-boundary-a@example.com')")
  dupe_rows+=("(NOW(), 1, 0, 'dupe-check-boundary-b@example.com')")
done
dupe_rows+=("(NOW(), 1, 0, ' DUPE-Check-Large@Example.com ')")
dupe_values="$(IFS=,; echo "${dupe_rows[*]}")"
db_exec "INSERT INTO leads (date_added, is_published, points, email) VALUES $dupe_values" >/dev/null
large_ids="$(db "SELECT id FROM leads WHERE LOWER(TRIM(email)) = 'dupe-check-large@example.com' ORDER BY id LIMIT 100" | jq -s .)"
boundary_ids="$(db "SELECT id FROM leads WHERE email = 'dupe-check-boundary-a@example.com' ORDER BY id" | jq -s .)"
bounded="$(result "$(call "$read_token" mautic_find_duplicate_contacts '{"field":"email","limit":2}')")"
jq -e --argjson large "$large_ids" --argjson boundary "$boundary_ids" '
  .groups == [
    {value: "dupe-check-large@example.com", contacts: 101, contact_ids: $large, contact_ids_truncated: true},
    {value: "dupe-check-boundary-a@example.com", contacts: 100, contact_ids: $boundary, contact_ids_truncated: false}
  ]
' <<<"$bounded" >/dev/null \
  && pass "mautic_find_duplicate_contacts returns complete sample IDs, full counts, and truncation at the 100-ID boundary" \
  || { echo "$bounded"; fail "mautic_find_duplicate_contacts bounded groups"; }
small_ids="$(db "SELECT id FROM leads WHERE LOWER(TRIM(email)) = 'dupe-check@example.com' ORDER BY id" | jq -s .)"
jq -e --argjson ids "$small_ids" '
  [.groups[] | select(.value == "dupe-check@example.com")] ==
    [{value: "dupe-check@example.com", contacts: 3, contact_ids: $ids, contact_ids_truncated: false}]
' <<<"$dup" >/dev/null \
  && pass "mautic_find_duplicate_contacts returns all IDs across case and space variants in a small group" \
  || { echo "$dup"; fail "mautic_find_duplicate_contacts small group"; }
[[ "$(call "$read_token" mautic_find_duplicate_contacts '{"field":"email; DROP TABLE leads"}' | jq -r '.result.isError')" == true ]] \
  && pass "mautic_find_duplicate_contacts rejects any field outside email/phone/mobile" || fail "field not whitelisted"
db_exec "DELETE FROM leads WHERE LOWER(TRIM(email)) IN ('dupe-check@example.com', 'dupe-check-large@example.com', 'dupe-check-boundary-a@example.com', 'dupe-check-boundary-b@example.com')" >/dev/null

health="$(result "$(call "$read_token" mautic_get_campaign_health "{\"id\":$campid}")")"
jq -e --argjson i "$campid" '.id == $i and (.status == "ok" or .status == "attention") and (.contacts | type == "number") and (.steps | type == "number") and (.warnings | type == "array") and (.checked_at | test("Z$"))' <<<"$health" >/dev/null \
  && pass "mautic_get_campaign_health (status $(jq -r '.status' <<<"$health"), $(jq -r '.steps' <<<"$health") steps, $(jq -r '.contacts' <<<"$health") contacts)" || { echo "$health" | head -c 1000; fail "mautic_get_campaign_health"; }
[[ "$(call "$read_token" mautic_get_campaign_health '{"id":999999}' | jq -r '.result.isError')" == true ]] \
  && pass "mautic_get_campaign_health: unknown campaign is an error" || fail "unknown campaign accepted"
