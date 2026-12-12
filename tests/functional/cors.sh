# shellcheck shell=bash disable=SC2154  # shares variables with run.sh
echo "MCP browser origins"
preflight_headers() {
  php "$here/fixtures/McpPreflight.php" "$MAUTIC_DIR" "$BASE/mcp" "$1" \
    | tr -d '\r' | sed -E 's/^([[:alnum:]-]+): +/\1: /'
}

browser_origin='https://browser.example.test'
for origin in "$browser_origin" 'http://localhost:3000'; do
  preflight="$(preflight_headers "$origin")"
  grep -Eq '^HTTP/[0-9.]+ 204' <<<"$preflight" \
    && grep -Fxiq "Access-Control-Allow-Origin: $origin" <<<"$preflight" \
    && grep -iq '^access-control-allow-methods: .*POST' <<<"$preflight" \
    && grep -iq '^access-control-allow-headers: .*Authorization' <<<"$preflight" \
    && grep -iq '^access-control-allow-headers: .*Content-Type' <<<"$preflight" \
    && grep -iq '^access-control-allow-headers: .*Mcp-Protocol-Version' <<<"$preflight" \
    && grep -iq '^access-control-allow-headers: .*Mcp-Session-Id' <<<"$preflight" \
    && grep -Fxiq 'Vary: Origin' <<<"$preflight" \
    && pass "preflight for $origin allows MCP POST with authorization and session headers" \
    || { echo "$preflight"; fail "configured CORS preflight"; }
done
preflight="$(preflight_headers 'http://localhost:3001')"
grep -Eq '^HTTP/[0-9.]+ 403' <<<"$preflight" && ! grep -qi '^access-control-allow-origin:' <<<"$preflight" \
  && grep -Fxiq 'Vary: Origin' <<<"$preflight" \
  && pass "unlisted origin gets no CORS authorization even with a wildcard entry" \
  || { echo "$preflight"; fail "unlisted origin received CORS authorization"; }

browser_call() {
  curl -s -D "$WORK/browser-headers" "$BASE/mcp" -H "Origin: $browser_origin" \
    -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    -H 'MCP-Protocol-Version: 2025-06-18' -H "Mcp-Session-Id: $MCP_SESSION" "$@" \
    --data-binary '{"jsonrpc":"2.0","id":9,"method":"tools/call","params":{"name":"mautic_list_segments","arguments":{}}}'
}

for authorization in '' 'Bearer x.y.z'; do
  browser_call -H "Authorization: $authorization" >/dev/null
  grep -q '^HTTP/1.1 401' "$WORK/browser-headers" \
    && grep -Fiq "Access-Control-Allow-Origin: $browser_origin" "$WORK/browser-headers" \
    && grep -qi '^www-authenticate: Bearer' "$WORK/browser-headers" \
    && pass "allowed browser origin still needs a valid bearer token for tools/call" \
    || { cat "$WORK/browser-headers"; fail "browser tool call authorization"; }
done
browser_response="$(browser_call -H "Authorization: Bearer $access")"
if grep -qi '^content-type: text/event-stream' "$WORK/browser-headers"; then
  browser_response="$(sed -n 's/^data: //p' <<<"$browser_response" | tail -1)"
fi
grep -Fiq "Access-Control-Allow-Origin: $browser_origin" "$WORK/browser-headers" \
  && jq -e '.result.isError != true and (.result.content[0].text | fromjson | .segments | type == "array")' \
    <<<"$browser_response" >/dev/null \
  && pass "allowed browser origin and valid bearer token can call a tool" \
  || { cat "$WORK/browser-headers"; echo "$browser_response"; fail "authenticated browser tool call"; }

for browser_origin in 'http://localhost:3001' "$BASE"; do
  browser_call -H "Authorization: Bearer $access" >/dev/null
  expected_status=403
  if [[ "$browser_origin" == "$BASE" ]]; then expected_status=200; fi
  grep -q "^HTTP/1.1 $expected_status " "$WORK/browser-headers" || fail "POST Origin $browser_origin"
done
pass "unlisted cross-origin POST rejected and same-origin POST accepted"
