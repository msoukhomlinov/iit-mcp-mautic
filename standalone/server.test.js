import test from 'node:test';
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { createApp } from './server.js';

async function fixture(t, upstream) {
  const server = createApp('https://example.test', upstream).listen(0, '127.0.0.1');
  await once(server, 'listening');
  t.after(() => server.close());
  return async (method, params, headers = {}) => {
    const response = await fetch('http://127.0.0.1:' + server.address().port + '/mcp', {
      method: 'POST', headers: { 'content-type': 'application/json', accept: 'application/json, text/event-stream', ...headers },
      body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
    });
    if (!response.ok) return response.status;
    const message = await response.json();
    return message.result ?? message.error;
  };
}

const auth = { 'X-Mautic-Authorization': 'Bearer synthetic' };
const search = { name: 'mautic_search_contacts', arguments: { search: 'a&limit=999' } };

test('discovery is read only and missing credentials never reach Mautic', async t => {
  let requests = 0;
  const rpc = await fixture(t, () => { requests++; });
  const hello = await rpc('initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'test', version: '1' } });
  assert.equal(hello.serverInfo.name, 'iit-mcp-mautic');
  const { tools } = await rpc('tools/list', {});
  assert.equal(tools.length, 12);
  assert.ok(tools.every(tool => tool.annotations.readOnlyHint && tool.description && tool.name.startsWith('mautic_')));
  assert.equal(await rpc('tools/list', {}, { origin: 'https://untrusted.test' }), 403);
  assert.equal((await rpc('tools/call', search, { Authorization: 'Bearer unrelated' })).isError, true);
  for (const args of [{ limit: 21 }, { offset: -1 }, { url: 'https://example.net' }]) {
    const result = await rpc('tools/call', { ...search, arguments: args }, auth);
    assert.ok(result.isError || result.code === -32602);
  }
  assert.equal(requests, 0);
});

test('one fixed-origin GET per page, capped offsets, projection and per-call credentials', async t => {
  const seen = [];
  const rpc = await fixture(t, (url, options) => {
    seen.push([url, options]);
    return Response.json({ total: '2', contacts: { 8: { id: 8, fields: { all: { email: 'user@example.test', private: 'hidden' } } } } });
  });
  const first = await rpc('tools/call', search, auth);
  assert.deepEqual(first.structuredContent, { total: 2, nextOffset: 1, contacts: [{ id: 8, email: 'user@example.test' }] });
  assert.deepEqual(JSON.parse(first.content[0].text), first.structuredContent);
  const last = await rpc('tools/call', { ...search, arguments: { offset: 1 } }, { 'X-Mautic-Authorization': 'Basic abc=' });
  assert.equal(last.structuredContent.nextOffset, null);
  assert.equal(seen.length, 2);
  assert.equal(seen[0][0].searchParams.get('search'), search.arguments.search);
  assert.equal(seen[0][0].searchParams.get('limit'), '10');
  assert.equal(seen[1][0].searchParams.get('start'), '1');
  assert.deepEqual(seen.map(([, o]) => o.headers.authorization), ['Bearer synthetic', 'Basic abc=']);
  for (const [url, opts] of seen) {
    assert.equal(url.origin + url.pathname, 'https://example.test/api/contacts');
    assert.equal(opts.redirect, 'error');
    assert.equal(opts.method, 'GET');
  }
});

test('wrong targets, unexpected payloads and upstream failures are safe errors', async t => {
  const responses = [Response.json({ contact: { id: 9 } }), Response.json({}), new Response('sensitive', { status: 401 })];
  const rpc = await fixture(t, () => responses.shift());
  for (const code of ['NOT_FOUND', 'UPSTREAM_ERROR', 'AUTH_REQUIRED']) {
    const result = await rpc('tools/call', { name: 'mautic_get_contact', arguments: { id: 1 } }, auth);
    assert.equal(result.isError, true);
    assert.ok(result.content[0].text.startsWith(code));
    assert.doesNotMatch(JSON.stringify(result), /sensitive|synthetic/);
  }
  assert.throws(() => createApp('http://example.test'));
});

test('email summaries preserve available lifetime counters and omit missing evidence', async t => {
  const rpc = await fixture(t, () => Response.json({ total: 2, emails: [
    { id: 10, sentCount: 5, readCount: 1, clicks: 3 }, { id: 11, sentCount: 0 },
  ] }));
  const result = await rpc('tools/call', { name: 'mautic_list_emails', arguments: {} }, auth);
  assert.deepEqual(result.structuredContent.emails, [
    { id: 10, sentCount: 5, readCount: 1 }, { id: 11, sentCount: 0 },
  ]);
});
