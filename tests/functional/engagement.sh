# shellcheck shell=bash
# Use the campaign and real tracking pixel from scenarios.sh. Add two redirect events to the test database.
db_exec "INSERT INTO page_redirects (is_published,redirect_id,url,hits,unique_hits)
  VALUES (1,'mcp-report-fixture','https://example.com/security?utm_source=mail',2,1)" >/dev/null
db_exec "INSERT INTO page_hits (lead_id,source,source_id,redirect_id,date_hit,code,tracking_id)
  SELECT s.lead_id,'email',s.email_id,r.id,s.date_sent,200,'mcp-fixture'
  FROM email_stats s CROSS JOIN page_redirects r CROSS JOIN (SELECT 1 UNION ALL SELECT 2) hits
  WHERE s.email_id=$e_welcome AND s.lead_id=$lead_a AND r.redirect_id='mcp-report-fixture'" >/dev/null
period="$(php -r 'echo json_encode(["from"=>gmdate("Y-m-d",time()-86400),"until"=>gmdate("Y-m-d",time()+86400)]);')"
args="$(jq -c --argjson id "$e_welcome" --argjson campaign "$camp_a" '. + {emailIds:[$id], campaignId:$campaign}' <<<"$period")"
for grouping in email mailout send contact company audience url domain day week month step send_list frequency conversion; do
  query="$(jq -c --arg g "$grouping" '. + {group:$g} + (if $g=="audience" then {dimension:"company.companyindustry",filterBy:"country",value:"Germany"} else {} end)' <<<"$args")"
  response="$(result "$(call "$read_token" mautic_report_engagement "$query")")"
  jq -e --arg g "$grouping" --argjson lead "$lead_a" '
    .summary.sent == 1 and .summary.openers == 1 and .summary.clicks == 2 and .summary.clickers == 1
    and .summary.ctr_pct == 100 and .summary.click_to_open_pct == 100
    and (if $g=="url" then .rows[0].key == "https://example.com/security"
         elif $g=="contact" then .rows[0].key == $lead
         elif $g=="conversion" then .summary.converters == 0
         else .total >= 1 end)' <<<"$response" >/dev/null \
    || { echo "$response" | head -c 800; fail "engagement $grouping"; }
done
pass "15 engagement groupings reconcile campaign sends, first opens and repeated tracked clicks"
rest_email="$(api "$BASE/api/emails/$e_welcome" | jq '.email')"
lifetime="$(result "$(call "$read_token" mautic_get_email_stats "{\"id\":$e_welcome}")")"
jq -e --argjson rest "$rest_email" --argjson stats "$lifetime" '
  .summary.sent == ($rest.sentCount | tonumber) and .summary.sent == $stats.sent
  and .summary.opened_sends == ($rest.readCount | tonumber) and .summary.opened_sends == $stats.read' <<<"$response" >/dev/null \
  && pass "same mailout reconciles REST counters, lifetime stats and retained sends" || fail "common email counters"
