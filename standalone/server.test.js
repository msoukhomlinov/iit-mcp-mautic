import test from 'node:test';
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { createApp } from './server.js';

async function fixture(t, upstream, timeout) {
  const server = createApp('https://example.test', upstream, timeout).listen(0, '127.0.0.1');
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
  assert.equal(tools.length, 13);
  assert.ok(tools.every(tool => tool.annotations.readOnlyHint && tool.description && tool.name.startsWith('mautic_')));
  assert.equal(await rpc('tools/list', {}, { origin: 'https://untrusted.test' }), 403);
  assert.equal((await rpc('tools/call', search, { Authorization: 'Bearer unrelated' })).isError, true);
  for (const args of [{ limit: 21 }, { offset: -1 }, { url: 'https://example.net' }]) {
    const result = await rpc('tools/call', { ...search, arguments: args }, auth);
    assert.ok(result.isError || result.code === -32602);
  }
  assert.equal(requests, 0);
});

const keys = { 'X-Mautic-Public-Key': '123_public', 'X-Mautic-Secret-Key': 'secret+&=' };

test('OAuth client credentials are form-encoded per call and never forwarded to REST', async t => {
  const seen = [];
  const rpc = await fixture(t, (url, options) => {
    seen.push([url.href, options]);
    return options.method === 'POST'
      ? Response.json({ access_token: 'token' + seen.length, token_type: 'bearer' })
      : Response.json({ total: 0, contacts: [] });
  });
  for (const secret of ['secret+&=', 'second']) {
    const result = await rpc('tools/call', search, { ...keys, 'X-Mautic-Secret-Key': secret });
    assert.deepEqual(result.structuredContent.contacts, []);
    const [[endpoint, token], [api, get]] = seen.slice(-2);
    assert.equal(endpoint, 'https://example.test/oauth/v2/token');
    assert.equal(token.method, 'POST');
    assert.equal(token.redirect, 'error');
    assert.equal(token.headers.authorization, undefined);
    assert.ok(token.body instanceof URLSearchParams);
    assert.deepEqual(Object.fromEntries(token.body), {
      grant_type: 'client_credentials', client_id: '123_public', client_secret: secret,
    });
    assert.equal(api.split('?')[0], 'https://example.test/api/contacts');
    assert.notEqual(get.signal, token.signal);
    assert.deepEqual(get.headers, { authorization: 'Bearer token' + (seen.length - 1), accept: 'application/json' });
    assert.doesNotMatch(JSON.stringify(result), /secret|token|123_public/);
  }
  assert.equal(seen.length, 4);
});

test('partial or mixed credentials fail locally and token failures never reach REST', async t => {
  let requests = 0;
  const responses = [new Response('secret', { status: 400 }), Response.json({ access_token: 'bad token' }),
    Response.json({ access_token: 'sensitive', token_type: 'Basic' }), Response.json({})];
  const rpc = await fixture(t, () => { requests++; return responses.shift(); });
  for (const headers of [{ ...auth, ...keys }, { 'X-Mautic-Public-Key': 'key' },
    { 'X-Mautic-Secret-Key': 'secret' }, { ...keys, 'X-Mautic-Secret-Key': 'one, two' }]) {
    assert.equal((await rpc('tools/call', search, headers)).isError, true);
  }
  assert.equal(requests, 0);
  for (let i = 1; i <= 4; i++) {
    const result = await rpc('tools/call', search, keys);
    assert.equal(result.isError, true);
    assert.doesNotMatch(JSON.stringify(result), /secret|sensitive|123_public/i);
    assert.equal(requests, i);
  }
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
  for (const code of ['NOT_FOUND', 'INVALID_RESPONSE', 'AUTH_REQUIRED']) {
    const result = await rpc('tools/call', { name: 'mautic_get_contact', arguments: { id: 1 } }, auth);
    assert.equal(result.isError, true);
    assert.ok(result.content[0].text.startsWith(code));
    assert.doesNotMatch(JSON.stringify(result), /sensitive|synthetic/);
  }
  assert.throws(() => createApp('http://example.test'));
});

test('email summaries preserve available lifetime counters and omit missing evidence', async t => {
  const rpc = await fixture(t, () => Response.json({ total: 3, emails: [
    { id: 10, sentCount: 5, readCount: 1, clicks: 3 }, { id: 11, sentCount: 0 }, { id: 12, sentCount: '7', readCount: false },
  ] }));
  const result = await rpc('tools/call', { name: 'mautic_list_emails', arguments: {} }, auth);
  assert.deepEqual(result.structuredContent.emails, [
    { id: 10, sentCount: 5, readCount: 1 }, { id: 11, sentCount: 0 }, { id: 12, sentCount: 7 },
  ]);
});

const compare = emailIds => ({ name: 'mautic_compare_email_counters', arguments: { emailIds } });

test('one grant per comparison, input order, no invented rates or extra fields', async t => {
  const requests = [];
  const rpc = await fixture(t, (url, options) => {
    requests.push([options.method, url.pathname]);
    if (url.pathname === '/oauth/v2/token') return Response.json({ access_token: 'synthetic' });
    assert.equal(options.headers.authorization, 'Bearer synthetic');
    const id = Number(url.pathname.split('/').pop());
    const counts = { 1: [0, 0], 2: [3, '1'], 3: [4], 4: [1, 0], 5: [false, 1], 6: [10, ''] };
    const [sentCount, readCount] = counts[id];
    return Response.json({ email: { id, sentCount, readCount, html: 'private' } });
  });
  const ids = [2, 1, 3, 4, 5, 6];
  const result = await rpc('tools/call', compare(ids), keys);
  assert.deepEqual(requests, [['POST', '/oauth/v2/token'], ...ids.map(id => ['GET', '/api/emails/' + id])]);
  assert.deepEqual(result.structuredContent.rows.map(r => r.id), ids);
  assert.deepEqual(result.structuredContent.rows.map(r => r.readsPer100Sent), [33.33, null, null, 0, null, null]);
  assert.deepEqual(result.structuredContent, JSON.parse(result.content[0].text));
  assert.doesNotMatch(JSON.stringify(result), /private|synthetic/);
});

test('comparison refuses invalid IDs and suppresses partial rows on denial', async t => {
  let hits = 0;
  const rpc = await fixture(t, () => ++hits === 1 ? Response.json({ email: { id: 1, subject: 'private' } })
    : hits === 2 ? new Response('private', { status: 403 }) : Response.json({ email: { id: 4 } }));
  for (const ids of [[1], [1, 1], [1, 0], ['1', 2], [1, 2, 3, 4, 5, 6, 7]]) {
    const result = await rpc('tools/call', compare(ids), auth);
    assert.ok(result.isError || result.code === -32602);
  }
  assert.equal(hits, 0);
  const denied = await rpc('tools/call', compare([1, 2, 3]), auth);
  assert.equal(hits, 2);
  assert.match(denied.content[0].text, /^PERMISSION_DENIED: .*\(email 2\)\. .*No partial rows were returned; 1 of 3 emails/);
  assert.equal(denied.structuredContent, undefined);
  assert.doesNotMatch(JSON.stringify(denied), /private|"rows"/);
  const swapped = await rpc('tools/call', compare([3, 5]), auth);
  assert.equal(hits, 3);
  assert.match(swapped.content[0].text, /^NOT_FOUND: .*different record \(email 3\)\. /);
  assert.equal(swapped.structuredContent, undefined);
});

test('collection totals, duplicate IDs and literal search hints', async t => {
  const rpc = await fixture(t, url => {
    assert.equal(url.searchParams.get('search'), '"Security - AU"');
    const [total, ids] = pages.shift();
    return Response.json({ total, lists: ids.map(id => ({ id })) });
  });
  const pages = [[false, []], ['', []], [0, [1]], [1, [1, 2]], [2, [1, 1]], ['2', [1, 2]]];
  const { tools } = await rpc('tools/list', {});
  const segments = tools.find(tool => tool.name === 'mautic_list_segments');
  assert.match(segments.inputSchema.properties.search.description, /double quotes/);
  assert.match(segments.description, /total matches, nextOffset/);
  const args = { name: segments.name, arguments: { search: '"Security - AU"' } };
  while (pages.length > 1) assert.equal((await rpc('tools/call', args, auth)).isError, true);
  assert.equal((await rpc('tools/call', args, auth)).structuredContent.total, 2);
});

const waitFor = ms => (url, { signal }) => new Promise((resolve, reject) => {
  const id = Number(url.pathname.split('/').pop());
  const reply = () => resolve(url.pathname === '/oauth/v2/token'
    ? Response.json({ access_token: 'synthetic' }) : Response.json({ email: { id, sentCount: 2, readCount: 1 } }));
  const timer = ms === undefined ? undefined : setTimeout(reply, ms);
  signal.addEventListener('abort', () => { clearTimeout(timer); reject(signal.reason); }, { once: true });
});

test('each upstream request gets its own timeout and a timeout gives tool-neutral advice', async t => {
  // 7 requests x 80 ms exceed one shared 200 ms budget but each fits its own.
  const ok = await (await fixture(t, waitFor(80), 200))('tools/call', compare([1, 2, 3, 4, 5, 6]), keys);
  assert.deepEqual(ok.structuredContent.rows.map(row => row.id), [1, 2, 3, 4, 5, 6]);
  const hung = await (await fixture(t, waitFor(), 20))('tools/call', compare([1, 2]), keys);
  assert.match(hung.content[0].text, /^TIMEOUT: .*\(OAuth token\)\. Retry\. No partial rows were returned; 0 of 2 emails/);
  assert.doesNotMatch(hung.content[0].text, /smaller page/);
});

// Classified upstream failures: what failed, which request or record, why, and the next step.
const list = { name: 'mautic_search_contacts', arguments: { offset: 20 } };
const hang = (url, { signal }) => new Promise((_, reject) => {
  signal.addEventListener('abort', () => reject(signal.reason), { once: true });
});
const json = body => Response.json(body);
const secret = 'vendor-secret-body';

test('list tool failures are classified with target and next step', async t => {
  const cases = [
    [hang, 20, /^TIMEOUT: .*within 0\.02 s \(contacts page offset 20\)\. Retry\.$/],
    [() => { throw new TypeError('fetch failed ' + secret); }, 20, /^NETWORK_ERROR: .*\(contacts page offset 20\)\. Retry/],
    [() => new Response(Buffer.alloc(8 * 1024 * 1024 + 1, 'x')), 1000,
      /^RESPONSE_TOO_LARGE: .*\(contacts page offset 20\)\. Retry with a smaller limit\.$/],
    [() => new Response('<html>' + secret), 1000, /^INVALID_RESPONSE: .*not JSON \(contacts page offset 20\)\./],
    [() => json({ total: 1, contacts: [{ id: 'x', email: secret }] }), 1000,
      /^INVALID_RESPONSE: .*usable ID \(contacts page offset 20\)\./],
    [() => new Response(secret, { status: 429 }), 1000, /^RATE_LIMITED: .*HTTP 429 \(contacts page offset 20\)\. Wait/],
    [() => new Response(null, { status: 204 }), 1000, /^INVALID_RESPONSE: .*not JSON \(contacts page offset 20\)\./],
    [() => json([secret]), 1000, /^INVALID_RESPONSE: .*unexpected response shape \(contacts page offset 20\)\./],
    [() => json({ total: 1, contacts: [{ id: [2] }] }), 1000, /^INVALID_RESPONSE: .*usable ID \(contacts page offset 20\)\./],
    [() => json({ total: 1, contacts: [{ id: { toString: 'bad' } }] }), 1000, /^INVALID_RESPONSE: .*usable ID \(contacts page offset 20\)\./],
  ];
  for (const [upstream, timeout, expected] of cases) {
    const result = await (await fixture(t, upstream, timeout))('tools/call', list, auth);
    assert.equal(result.isError, true);
    assert.match(result.content[0].text, expected);
    assert.doesNotMatch(JSON.stringify(result), new RegExp(secret + '|synthetic'));
  }
});

test('get tool names the record and says an oversized record cannot shrink', async t => {
  const get = { name: 'mautic_get_email', arguments: { id: 12 } };
  const big = await (await fixture(t, () => new Response(Buffer.alloc(8 * 1024 * 1024 + 1, 'x'))))('tools/call', get, auth);
  assert.match(big.content[0].text, /^RESPONSE_TOO_LARGE: .*\(email 12\)\. This record cannot be made smaller/);
  const bad = await (await fixture(t, () => json({ email: { id: 'x' } })))('tools/call', get, auth);
  assert.match(bad.content[0].text, /^INVALID_RESPONSE: .*\(email 12\)\./);
});

test('comparison failures name the email, the step and how many were read', async t => {
  const second = failing => {
    let hits = 0;
    return (url, init) => ++hits === 1 ? json({ email: { id: 1 } }) : failing(url, init);
  };
  const cases = [
    [second(hang), 20, /^TIMEOUT: .*\(email 2\)\. Retry, or compare fewer email IDs\./],
    [second(() => { throw new TypeError('reset'); }), 1000, /^NETWORK_ERROR: .*\(email 2\)\./],
    [second(() => new Response(Buffer.alloc(8 * 1024 * 1024 + 1, 'x'))), 1000,
      /^RESPONSE_TOO_LARGE: .*\(email 2\)\. This record cannot be made smaller/],
    [second(() => new Response('nope ' + secret)), 1000, /^INVALID_RESPONSE: .*\(email 2\)\./],
    [second(() => json({ email: { id: 'x' } })), 1000, /^INVALID_RESPONSE: .*\(email 2\)\./],
    [second(() => json({ email: { id: [2] } })), 1000, /^INVALID_RESPONSE: .*\(email 2\)\./],
    [second(() => json({ email: { id: { toString: 'bad' } } })), 1000, /^INVALID_RESPONSE: .*\(email 2\)\./],
    [second(() => new Response(null, { status: 204 })), 1000, /^INVALID_RESPONSE: .*not JSON \(email 2\)\./],
  ];
  for (const [upstream, timeout, expected] of cases) {
    const result = await (await fixture(t, upstream, timeout))('tools/call', compare([1, 2, 3]), auth);
    assert.equal(result.isError, true);
    assert.match(result.content[0].text, expected);
    assert.match(result.content[0].text, /No partial rows were returned; 1 of 3 emails were read successfully/);
    assert.equal(result.structuredContent, undefined);
    assert.doesNotMatch(JSON.stringify(result), new RegExp(secret));
  }
});

test('token step failures are labelled as the OAuth token step', async t => {
  const cases = [
    [() => { throw new TypeError('fetch failed'); }, /^NETWORK_ERROR: .*\(OAuth token\)/],
    [() => new Response('<html>' + secret), /^INVALID_RESPONSE: .*not JSON \(OAuth token\)/],
    [() => json({ access_token: 'bad token' }), /^INVALID_RESPONSE: .*unusable token response \(OAuth token\)/],
    [() => new Response(secret, { status: 401 }), /^AUTH_REQUIRED: .*\(OAuth token\)/],
    [() => new Response(secret, { status: 500 }), /^UPSTREAM_ERROR: .*HTTP 500 \(OAuth token\)/],
    [() => new Response(secret, { status: 429 }), /^RATE_LIMITED: .*HTTP 429 \(OAuth token\)\. Wait/],
    [() => new Response(secret, { status: 404 }), /^NOT_FOUND: .*HTTP 404 \(OAuth token\)\. Check that MAUTIC_ORIGIN/],
  ];
  for (const [upstream, expected] of cases) {
    const result = await (await fixture(t, upstream))('tools/call', list, keys);
    assert.match(result.content[0].text, expected);
    assert.doesNotMatch(JSON.stringify(result), new RegExp(secret));
  }
});

test('a rejected grant during a comparison reports progress and returns no rows', async t => {
  const result = await (await fixture(t, () => new Response(secret, { status: 401 })))('tools/call', compare([1, 2]), keys);
  assert.match(result.content[0].text, /^AUTH_REQUIRED: .*\(OAuth token\)\. .*No partial rows were returned; 0 of 2 emails/);
  assert.equal(result.structuredContent, undefined);
  assert.doesNotMatch(JSON.stringify(result), new RegExp(secret));
});

test('local input and credential errors name their target', async t => {
  const rpc = await fixture(t, () => assert.fail('no request expected'));
  assert.match((await rpc('tools/call', compare([1, 1]), auth)).content[0].text, /^INVALID_INPUT: .*\(emailIds\)\. No partial rows were returned; 0 of 2 emails/);
  assert.match((await rpc('tools/call', list)).content[0].text, /^AUTH_REQUIRED: .*\(credentials\)\.$/);
});

test('cleanup of an HTTP error body cannot hide the HTTP status', async t => {
  const errored = () => new Response(new ReadableStream({ start: controller => controller.error(new Error(secret)) }), { status: 403 });
  const result = await (await fixture(t, errored))('tools/call', list, auth);
  assert.match(result.content[0].text, /^PERMISSION_DENIED: .*HTTP 403 \(contacts page offset 20\)\./);
  assert.doesNotMatch(JSON.stringify(result), new RegExp(secret));
});

test('an oversized OAuth token response gets token specific advice', async t => {
  const result = await (await fixture(t, () => new Response(Buffer.alloc(8 * 1024 * 1024 + 1, 'x'))))('tools/call', list, keys);
  assert.match(result.content[0].text, /^RESPONSE_TOO_LARGE: .*\(OAuth token\)\. Check the OAuth endpoint, MAUTIC_ORIGIN and any proxy.*do not retry\.$/);
  assert.doesNotMatch(result.content[0].text, /record/);
});

test('a bridge bug is an honest INTERNAL_ERROR naming its target, logged server side without secrets', async t => {
  const errors = t.mock.method(console, 'error', () => {});
  const bugs = [() => ({ ok: true, body: {} }), () => undefined, () => ({ ok: true, body: [secret] })];
  for (const broken of bugs) {
    const result = await (await fixture(t, broken))('tools/call', list, auth);
    assert.equal(result.isError, true);
    assert.match(result.content[0].text, /^INTERNAL_ERROR: .*\(contacts page offset 20\)\. .*bug in the bridge/);
    assert.doesNotMatch(JSON.stringify(result), /synthetic|NETWORK_ERROR|UPSTREAM_ERROR|readable|bad'/);
    let hits = 0;
    const second = await (await fixture(t, () => ++hits === 1 ? json({ email: { id: 1 } }) : broken()))('tools/call', compare([1, 2]), auth);
    assert.match(second.content[0].text, /^INTERNAL_ERROR: .*\(email 2\)\. .*No partial rows were returned; 1 of 2 emails/);
    assert.equal(second.structuredContent, undefined);
  }
  assert.equal(errors.mock.callCount(), 6);
  for (const { arguments: logged } of errors.mock.calls) {
    const line = logged.join(' ');
    assert.match(line, /^mautic bridge internal error \((contacts page offset 20|email 2)\): TypeError$/);
    assert.doesNotMatch(line, new RegExp(secret + '|bad\'|not readable'));
  }
});

test('internal error logs contain only the target and an allowlisted type', async t => {
  const errors = t.mock.method(console, 'error', () => {});
  const hostile = Object.assign(new Error('x ' + secret), { name: secret, toString() { throw new Error(secret); } });
  const shortened = new RangeError('long ' + secret);
  void shortened.stack; // cache the stack, then drop the message
  shortened.message = 'short';
  const bugs = [
    [new TypeError('bad data\n    at ' + secret), 'TypeError'],
    [new Error(secret + '\nTypeError: ' + secret), 'Error'],
    [hostile, 'Error'],
    [shortened, 'RangeError'],
    [Object.assign(new SyntaxError('x'), { name: 'VendorSecretBody' }), 'SyntaxError'],
    [Object.assign(new Error('x'), { name: 'VendorSecretBody' }), 'Error'],
  ];
  for (const [bug] of bugs) {
    const result = await (await fixture(t, () => ({ get ok() { throw bug; } })))('tools/call', list, auth);
    assert.match(result.content[0].text, /^INTERNAL_ERROR: .*\(contacts page offset 20\)\./);
    assert.doesNotMatch(JSON.stringify(result), /vendor-secret-body|VendorSecretBody/i);
  }
  assert.equal(errors.mock.callCount(), bugs.length);
  errors.mock.calls.forEach((call, index) => {
    assert.equal(call.arguments.length, 1);
    assert.equal(call.arguments[0], 'mautic bridge internal error (contacts page offset 20): ' + bugs[index][1]);
  });
});

// Regression guard only. The SDK drops the reply of an aborted request, so a handler that wrongly
// converted the abort into a tool error is not observable through the public surface. This proves
// the abort reaches request() as a client abort (not a timeout) and that nothing is logged as a bridge bug.
test('a client that disconnects aborts the upstream request (regression guard)', async t => {
  const errors = t.mock.method(console, 'error', () => {});
  let started, aborted;
  const startedP = new Promise(resolve => { started = resolve; });
  const abortedP = new Promise(resolve => { aborted = resolve; });
  const server = createApp('https://example.test', (url, { signal }) => {
    started();
    return new Promise((_, reject) => signal.addEventListener('abort', () => { aborted(signal.reason); reject(signal.reason); }, { once: true }));
  }, 60000).listen(0, '127.0.0.1');
  await once(server, 'listening');
  t.after(() => server.close());
  const client = new AbortController();
  const sent = fetch('http://127.0.0.1:' + server.address().port + '/mcp', {
    method: 'POST', signal: client.signal,
    headers: { 'content-type': 'application/json', accept: 'application/json, text/event-stream', ...auth },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: list }),
  }).catch(error => error);
  await startedP;
  client.abort();
  assert.notEqual((await abortedP).name, 'TimeoutError');
  assert.equal((await sent).name, 'AbortError');
  assert.equal(errors.mock.callCount(), 0);
});
