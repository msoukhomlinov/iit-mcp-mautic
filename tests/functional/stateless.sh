# shellcheck shell=bash disable=SC2154  # shares variables with run.sh
echo "MCP stateless protocol"

# Each request carries its own protocol metadata. No handshake or session header.
stateless_post() { # <token> <method> <params json>
  local version='2026-07-28' request name
  local headers=()
  request="$(jq -nc --arg version "$version" --arg method "$2" --argjson params "$3" '
    {jsonrpc: "2.0", id: 1, method: $method, params: ($params + {_meta: {
      "io.modelcontextprotocol/protocolVersion": $version,
      "io.modelcontextprotocol/clientCapabilities": {},
      "io.modelcontextprotocol/clientInfo": {name: "functional", version: "1"}
    }})}')"
  if [[ "$2" == 'tools/call' ]]; then
    name="$(jq -r '.params.name' <<<"$request")"
    headers=(-H "Mcp-Name: $name")
  fi
  curl -sS -D "$WORK/stateless-headers" "$BASE/mcp" -H "Authorization: Bearer $1" \
    -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    -H "MCP-Protocol-Version: $version" -H "Mcp-Method: $2" "${headers[@]}" --data-binary "$request"
}

stateless_tools="$(stateless_post "$read_token" tools/list '{}')"
grep -qE '^HTTP/1.1 200[[:space:]]' "$WORK/stateless-headers" \
  && ! grep -qi '^mcp-session-id:' "$WORK/stateless-headers" \
  && jq -e '.result.resultType == "complete"
    and .result._meta["io.modelcontextprotocol/serverInfo"].name == "Mautic"
    and any(.result.tools[]; .name == "mautic_get_contact")' <<<"$stateless_tools" >/dev/null \
  && pass "stateless 2026-07-28: tools/list returns the read tool without a session ID" \
  || { cat "$WORK/stateless-headers"; echo "$stateless_tools"; fail "stateless discovery"; }

stateless_email='stateless-contact@example.test'
stateless_fixture="$(api -X POST "$BASE/api/contacts/new" -d "email=$stateless_email")"
stateless_id="$(jq -er '.contact.id | numbers' <<<"$stateless_fixture")" \
  || { echo "$stateless_fixture"; fail "stateless contact fixture"; }
stateless_contact="$(stateless_post "$read_token" tools/call \
  "{\"name\":\"mautic_get_contact\",\"arguments\":{\"id\":$stateless_id}}")"
grep -qE '^HTTP/1.1 200[[:space:]]' "$WORK/stateless-headers" \
  && ! grep -qi '^mcp-session-id:' "$WORK/stateless-headers" \
  && jq -e --arg email "$stateless_email" --argjson id "$stateless_id" '.result.resultType == "complete"
    and .result.isError != true and (.result.content[0].text | fromjson | .id == $id and .email == $email)' \
    <<<"$stateless_contact" >/dev/null \
  && pass "stateless 2026-07-28: mautic_get_contact reads the synthetic contact" \
  || { cat "$WORK/stateless-headers"; echo "$stateless_contact"; fail "stateless read tool"; }

stateless_denied="$(stateless_post "$read_token" tools/call \
  '{"name":"mautic_create_email_draft","arguments":{"name":"Stateless scope fixture","subject":"Fixture","html":"<p>Fixture</p>"}}')"
grep -qE '^HTTP/1.1 403[[:space:]]' "$WORK/stateless-headers" \
  && ! grep -qi '^mcp-session-id:' "$WORK/stateless-headers" \
  && grep -qi '^www-authenticate: Bearer.*error="insufficient_scope"' "$WORK/stateless-headers" \
  && grep -Eqi '^www-authenticate: Bearer.*scope="([^"]* )?mcp:write( |")' "$WORK/stateless-headers" \
  && pass "stateless 2026-07-28: read-only token gets 403 insufficient_scope on a write tool" \
  || { cat "$WORK/stateless-headers"; echo "$stateless_denied"; fail "stateless scope denial"; }

stateless_post "$read_token" audit/unknown '{}' | jq -e '.id == 1 and .error.code == -32601' >/dev/null \
  || fail "stateless unknown method"
mcp_init "$read_token"
mcp_post "$read_token" '{"jsonrpc":"2.0","id":"missing","method":"audit/unknown"}' \
  | jq -e '.id == "missing" and .error.code == -32601' >/dev/null || fail "session unknown method"
mcp_post "$read_token" '{"jsonrpc":"2.0","id":44}' \
  | jq -e '.error.code == -32600' >/dev/null || fail "invalid request classification"
pass "unknown methods preserve request IDs and differ from malformed requests"
mcp_post "$read_token" '{"id":45,"method":"audit/unknown"}' \
  | jq -e '.error.code == -32600' >/dev/null || fail "missing JSON-RPC version"
