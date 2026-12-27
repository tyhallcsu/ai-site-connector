// Bridge contract (#112): tools/list comes from the site's MCP endpoint, so
// a tool added on the server is discoverable through the bridge without a
// bridge change; tools/call is forwarded with Basic Auth; a pack's
// mcp_endpoint is honoured. Runs the real bridge over stdio against a mock
// HTTP MCP endpoint. Not shipped (tests/ is excluded from the plugin ZIP).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { spawn } from 'node:child_process';
import { mkdtemp, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const bridge = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'index.mjs');
const SERVER_TOOLS = [
	{ name: 'wp_health', description: 'Plugin health check.', inputSchema: { type: 'object', properties: {} } },
	{ name: 'wp_update_content', description: 'Safe content update.', inputSchema: { type: 'object', properties: { post_id: { type: 'integer' } }, required: ['post_id'] } },
	{ name: 'wp_tool_added_later', description: 'A tool the bridge has never heard of.', inputSchema: { type: 'object', properties: {} } },
];

// respond(msg) may return { status, contentType, body } to override the
// default well-formed reply for a request (#559 malformed-catalog cases).
async function mockSite(t, respond) {
	const seen = [];
	const srv = http.createServer((req, res) => {
		let body = '';
		req.on('data', (c) => { body += c; });
		req.on('end', () => {
			const msg = JSON.parse(body);
			seen.push({ path: req.url, auth: req.headers.authorization, method: msg.method, params: msg.params });
			const custom = respond && respond(msg);
			if (custom) {
				res.statusCode = custom.status || 200;
				res.setHeader('content-type', custom.contentType || 'application/json');
				res.end(custom.body);
				return;
			}
			const result = msg.method === 'tools/list'
				? { tools: SERVER_TOOLS }
				: { content: [{ type: 'text', text: JSON.stringify({ called: msg.params.name }) }], isError: false };
			res.setHeader('content-type', 'application/json');
			res.end(JSON.stringify({ jsonrpc: '2.0', id: msg.id, result }));
		});
	});
	await new Promise((resolve) => srv.listen(0, '127.0.0.1', resolve));
	t.after(() => srv.close());
	return { seen, origin: `http://127.0.0.1:${srv.address().port}` };
}

function startBridge(t, env) {
	const child = spawn(process.execPath, [bridge], { env: { ...process.env, ...env }, stdio: ['pipe', 'pipe', 'pipe'] });
	t.after(() => child.kill());
	const stderr = [];
	child.stderr.on('data', (chunk) => { stderr.push(chunk.toString()); process.stderr.write(chunk); });
	let buffer = '';
	const messages = [];
	child.stdout.on('data', (chunk) => {
		buffer += chunk.toString();
		let nl;
		while ((nl = buffer.indexOf('\n')) >= 0) {
			const line = buffer.slice(0, nl).trim();
			buffer = buffer.slice(nl + 1);
			if (line) messages.push(JSON.parse(line));
		}
	});
	const send = (msg) => child.stdin.write(JSON.stringify(msg) + '\n');
	const reply = async (id) => {
		for (let i = 0; i < 200; i++) {
			const hit = messages.find((m) => m.id === id);
			if (hit) return hit;
			await new Promise((r) => setTimeout(r, 25));
		}
		throw new Error(`no reply for request ${id}`);
	};
	return { send, reply, stderr: () => stderr.join('') };
}

async function handshake(io) {
	io.send({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2024-11-05', capabilities: {}, clientInfo: { name: 'bridge-test', version: '1' } } });
	await io.reply(1);
	io.send({ jsonrpc: '2.0', method: 'notifications/initialized' });
}

test('tools/list is the site catalog, including tools the bridge never declared', async (t) => {
	const site = await mockSite(t);
	const io = startBridge(t, { WORDPRESS_SITE_URL: site.origin, WORDPRESS_USERNAME: 'agent', WORDPRESS_APPLICATION_PASSWORD: 'secret' });
	await handshake(io);
	io.send({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} });
	const list = await io.reply(2);
	assert.deepEqual(list.result.tools.map((tool) => tool.name), SERVER_TOOLS.map((tool) => tool.name));
	assert.deepEqual(list.result.tools[1].inputSchema, SERVER_TOOLS[1].inputSchema);

	io.send({ jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'wp_tool_added_later', arguments: {} } });
	const call = await io.reply(3);
	assert.equal(call.result.isError, false);
	assert.deepEqual(JSON.parse(call.result.content[0].text), { called: 'wp_tool_added_later' });

	const expectedAuth = 'Basic ' + Buffer.from('agent:secret').toString('base64');
	assert.ok(site.seen.length >= 2, 'bridge never called the site');
	for (const req of site.seen) {
		assert.equal(req.path, '/wp-json/ai-site-connector/v1/mcp');
		assert.equal(req.auth, expectedAuth);
	}
});

test('a connection pack mcp_endpoint is used as-is (plain permalinks, subdirectories)', async (t) => {
	const site = await mockSite(t);
	const dir = await mkdtemp(path.join(tmpdir(), 'asc-bridge-'));
	t.after(() => rm(dir, { recursive: true, force: true }));
	const pack = path.join(dir, 'pack.json');
	await writeFile(pack, JSON.stringify({
		site_url: site.origin,
		mcp_endpoint: `${site.origin}/blog/?rest_route=/ai-site-connector/v1/mcp`,
		username: 'agent',
		application_password: 'secret',
	}));
	const io = startBridge(t, { AI_SITE_CONNECTOR_PACK: pack });
	await handshake(io);
	io.send({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} });
	await io.reply(2);
	assert.equal(site.seen.at(-1).path, '/blog/?rest_route=/ai-site-connector/v1/mcp');
});

// #559: a maintenance page, proxy error page or broken plugin output must not
// be reported as a legitimate empty catalog. The client gets a concise
// JSON-RPC error that never echoes the remote body or the credentials.
const SECRET = 'TEST_FAKE_KEY';
const MARKER = 'remote-body-marker-559';
const BAD_CATALOGS = [
	{ label: 'a response without a JSON-RPC version', body: JSON.stringify({ id: 1, result: { tools: [] } }) },
	{ label: 'a response with the wrong JSON-RPC version', body: JSON.stringify({ jsonrpc: '1.0', id: 1, result: { tools: [] } }) },
	{ label: 'a response without an id', body: JSON.stringify({ jsonrpc: '2.0', result: { tools: [] } }) },
	{ label: 'a response for a different request id', body: JSON.stringify({ jsonrpc: '2.0', id: 999, result: { tools: [] } }) },
	{ label: 'a response with both result and error', body: JSON.stringify({ jsonrpc: '2.0', id: 1, result: { tools: [] }, error: { code: -32000, message: MARKER } }) },
	{ label: 'an error with a non-integer code', body: JSON.stringify({ jsonrpc: '2.0', id: 1, error: { code: 'bad', message: MARKER } }) },
	{ label: 'an error with a non-string message', body: JSON.stringify({ jsonrpc: '2.0', id: 1, error: { code: -32000, message: { note: MARKER } } }) },
	{ label: 'an HTML maintenance page', contentType: 'text/html', body: `<html><body>Maintenance ${MARKER}</body></html>` },
	{ label: 'invalid JSON', body: `{"jsonrpc":"2.0","id":1,"result":{"tools":[ ${MARKER}` },
	{ label: 'a result without tools', body: JSON.stringify({ jsonrpc: '2.0', id: 1, result: { note: MARKER } }) },
	{ label: 'tools that is not an array', body: JSON.stringify({ jsonrpc: '2.0', id: 1, result: { tools: { name: MARKER } } }) },
	{ label: 'HTTP 503 with a result without tools', status: 503, body: JSON.stringify({ jsonrpc: '2.0', id: 1, result: { note: MARKER } }) },
	{ label: 'HTTP 429 with wrong-type tools', status: 429, body: JSON.stringify({ jsonrpc: '2.0', id: 1, result: { tools: MARKER } }) },
	{ label: 'HTTP 401 with a sensitive JSON error', status: 401, body: JSON.stringify({ jsonrpc: '2.0', id: 1, error: { code: -32000, message: `${MARKER} ${SECRET} Basic ${Buffer.from(`agent:${SECRET}`).toString('base64')}` } }) },
];

for (const bad of BAD_CATALOGS) {
	test(`tools/list returns a protocol error, not an empty catalog, for ${bad.label}`, async (t) => {
		const site = await mockSite(t, (msg) => (msg.method === 'tools/list' ? { status: bad.status, contentType: bad.contentType, body: bad.body } : null));
		const io = startBridge(t, { WORDPRESS_SITE_URL: site.origin, WORDPRESS_USERNAME: 'agent', WORDPRESS_APPLICATION_PASSWORD: SECRET });
		await handshake(io);
		io.send({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} });
		const list = await io.reply(2);
		assert.equal(list.result, undefined, `expected a JSON-RPC error, got result ${JSON.stringify(list.result)}`);
		assert.ok(list.error, 'expected a JSON-RPC error');
		assert.equal(typeof list.error.code, 'number');
		if (bad.status) assert.ok(list.error.message.includes(`HTTP ${bad.status}`), 'HTTP status should remain diagnostic');
		assert.ok(list.error.message.length < 200, `error message is not concise: ${list.error.message}`);
		const emitted = JSON.stringify(list) + io.stderr();
		const basic = Buffer.from(`agent:${SECRET}`).toString('base64');
		for (const leak of [MARKER, '<html', SECRET, basic, 'Basic ']) {
			assert.ok(!emitted.includes(leak), `bridge output leaked ${leak}`);
		}
	});
}

test('a valid empty tools array is still a successful, empty catalog', async (t) => {
	const site = await mockSite(t, (msg) => (msg.method === 'tools/list'
		? { body: JSON.stringify({ jsonrpc: '2.0', id: msg.id, result: { tools: [] } }) }
		: null));
	const io = startBridge(t, { WORDPRESS_SITE_URL: site.origin, WORDPRESS_USERNAME: 'agent', WORDPRESS_APPLICATION_PASSWORD: SECRET });
	await handshake(io);
	io.send({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} });
	const list = await io.reply(2);
	assert.equal(list.error, undefined);
	assert.deepEqual(list.result.tools, []);
});

test('normal discovery after the #559 checks still returns the full site catalog', async (t) => {
	const site = await mockSite(t);
	const io = startBridge(t, { WORDPRESS_SITE_URL: site.origin, WORDPRESS_USERNAME: 'agent', WORDPRESS_APPLICATION_PASSWORD: SECRET });
	await handshake(io);
	io.send({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} });
	const list = await io.reply(2);
	assert.equal(list.error, undefined);
	assert.deepEqual(list.result.tools, SERVER_TOOLS);
});

for (const remoteId of [1, null]) {
	test(`a valid upstream error with id ${remoteId} remains an error without extra data`, async (t) => {
		const site = await mockSite(t, () => ({ body: JSON.stringify({ jsonrpc: '2.0', id: remoteId, error: { code: -32000, message: 'Upstream rejected request', data: MARKER } }) }));
		const io = startBridge(t, { WORDPRESS_SITE_URL: site.origin, WORDPRESS_USERNAME: 'agent', WORDPRESS_APPLICATION_PASSWORD: SECRET });
		await handshake(io);
		io.send({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} });
		const reply = await io.reply(2);
		assert.equal(reply.result, undefined);
		assert.ok(reply.error.message.includes('Upstream rejected request'));
		assert.ok(!(JSON.stringify(reply) + io.stderr()).includes(MARKER));
	});
}

test('an empty upstream error message does not echo its data', async (t) => {
	const site = await mockSite(t, () => ({ body: JSON.stringify({ jsonrpc: '2.0', id: 1, error: { code: -32000, message: '', data: MARKER } }) }));
	const io = startBridge(t, { WORDPRESS_SITE_URL: site.origin, WORDPRESS_USERNAME: 'agent', WORDPRESS_APPLICATION_PASSWORD: SECRET });
	await handshake(io);
	io.send({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} });
	const reply = await io.reply(2);
	assert.equal(reply.result, undefined);
	assert.ok(reply.error);
	assert.ok(!(JSON.stringify(reply) + io.stderr()).includes(MARKER));
});

test('a tool call cannot receive the result for a different request id', async (t) => {
	const site = await mockSite(t, (msg) => msg.method === 'tools/call'
		? { body: JSON.stringify({ jsonrpc: '2.0', id: 999, result: { content: [{ type: 'text', text: MARKER }], isError: false } }) }
		: null);
	const io = startBridge(t, { WORDPRESS_SITE_URL: site.origin, WORDPRESS_USERNAME: 'agent', WORDPRESS_APPLICATION_PASSWORD: SECRET });
	await handshake(io);
	io.send({ jsonrpc: '2.0', id: 2, method: 'tools/call', params: { name: 'wp_health', arguments: {} } });
	const reply = await io.reply(2);
	assert.equal(reply.result, undefined);
	assert.ok(reply.error);
	assert.ok(!(JSON.stringify(reply) + io.stderr()).includes(MARKER));
});
