# shellcheck shell=bash
# Email layout tools: need a theme with mcp/blocks.json, so write a minimal one
# for this test and delete it again (review.sh asserts the tools are absent).
theme_dir="$MAUTIC_DIR/docroot/themes/kxtest"
rm -rf "$theme_dir"; mkdir -p "$theme_dir/mcp"
trap 'rm -rf "$theme_dir"' EXIT # failed run must not leave the theme for review.sh
cat >"$theme_dir/mcp/blocks.json" <<'JSON'
{"version":1,"description":"test","slot_types":{},
 "mjml":{"open":"<mjml><mj-body>","close":"</mj-body></mjml>","gap":""},
 "html":{"document":"<html><body><!--kx:content--></body></html>","gap":""},
 "panels":{"p":{"description":"d",
  "mjml":{"parts":["<mj-section>","</mj-section>"]},"html":{"parts":["<div>","</div>"]},
  "areas":{"items":{"t":{"description":"d","slots":{"label":"text","body":"html","link":"url"},
   "mjml":"<mj-text>{{label}}|{{body}}|{{link}}</mj-text>","html":"<p>{{label}}|{{body}}|{{link}}</p>"}}}}}}
JSON
for mode in unattended attended; do
  set_params "$(jq -nc --arg mode "$mode" '{intellectit_mcp_caller_mode:$mode,intellectit_mcp_allow_send:true,intellectit_mcp_allow_destructive:true}')"
  mcp_init "$access"
  jq -e '.result.instructions | length <= 3500 and contains("mautic_create_email_from_layout") and contains("operator override")' "$WORK/init" >/dev/null \
    || fail "layout instructions ($mode)"
done
set_params '{"intellectit_mcp_allow_send":false,"intellectit_mcp_allow_destructive":false}'
mcp_init "$access"
[[ "$(tool "$access" mautic_list_email_layouts '{}' | jq -r '.layouts[0].theme')" == kxtest ]] \
  && pass "layouts: a theme with mcp/blocks.json lists the layout tools" || fail "layouts list"
panel() { jq -nc --arg l "$1" --arg b "$2" --arg u "$3" '[{type:"p",items:[{type:"t",label:$l,body:$b,link:$u}]}]'; }
args() { jq -nc --argjson p "$1" '{name:"kx-layout",subject:"s",panels:$p}'; }
hostile="$(tool "$access" mautic_create_email_from_layout "$(args "$(panel '"><b>x</b>' '<script>alert(1)</script><a href="javascript:alert(2)">go</a> <b>ok</b>' 'https://example.com/')")")"
id="$(jq -r '.id // empty' <<<"$hostile" 2>/dev/null || true)"
[[ -n "$id" ]] || { echo "$hostile"; fail "layouts: create failed"; }
mjml="$(db "SELECT custom_mjml FROM bundle_grapesjsbuilder WHERE email_id = $id")"
html="$(db "SELECT custom_html FROM emails WHERE id = $id")"
for out in "$mjml" "$html"; do
  grep -q '<script\|javascript:\|"><b>' <<<"$out" && fail "layouts: hostile slot value survived: $out"
done
grep -q '<mj-text>&quot;&gt;&lt;b&gt;x&lt;/b&gt;|alert(1)go <b>ok</b>|https://example.com/</mj-text>' <<<"$mjml" \
  && [[ "$mjml" == '<mjml><mj-body><mj-section>'*'</mj-section></mj-body></mjml>' ]] \
  && pass "layouts: <script>, javascript: and quotes are stripped or escaped; the draft stores the expected MJML" \
  || { echo "$mjml"; fail "layouts: unexpected MJML"; }
for url in 'javascript:alert(1)' 'https://e.com/"onmouseover="x'; do
  [[ "$(tool "$access" mautic_create_email_from_layout "$(args "$(panel a b "$url")")")" == ERROR:*"must be an https or mailto URL"* ]] \
    || fail "layouts: url slot accepted $url"
done
pass "layouts: javascript: and quote-breaking URLs are refused"
rm -rf "$theme_dir"; trap - EXIT
