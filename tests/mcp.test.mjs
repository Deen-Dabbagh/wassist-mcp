import assert from 'node:assert/strict';
import test from 'node:test';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { WordPressClient } from '../dist/wordpress.js';
import { createWassistMcp } from '../dist/server.js';

const version = 'a'.repeat(64);
const changeId = '12345678-1234-4234-8234-123456789abc';
const configuration = { url: 'https://example.org/site/', username: 'demo', applicationPassword: 'sample only' };
const response = body => new Response(JSON.stringify(body), { headers: { 'Content-Type': 'application/json' } });

test('HTTP client uses only the configured REST endpoint and refuses redirects', async () => {
  const requests = [];
  const wp = new WordPressClient(configuration, async (url, options) => {
    requests.push({ url: url.href, options });
    return response({ ok: true });
  });
  await wp.listContent({ type: 'page', search: 'about & contact' });
  await wp.getContent(7);
  await wp.previewContent(7, version, { title: 'Example title' });
  await wp.changeAction(changeId, 'apply');
  assert.equal(requests[0].url, 'https://example.org/site/wp-json/wassist-mcp/v1/content?type=page&search=about+%26+contact');
  assert.equal(requests[1].url, 'https://example.org/site/wp-json/wassist-mcp/v1/content/7');
  assert.equal(requests[2].options.body, JSON.stringify({ version, changes: { title: 'Example title' } }));
  assert.equal(requests[3].url, `https://example.org/site/wp-json/wassist-mcp/v1/changes/${changeId}/apply`);
  for (const { options } of requests) {
    assert.equal(options.redirect, 'error');
    assert.equal(options.headers.Authorization, `Basic ${Buffer.from('demo:sampleonly').toString('base64')}`);
  }
  const unusual = new WordPressClient({ ...configuration, url: 'https://example.org//other.example' }, async (url) => {
    assert.equal(url.origin, 'https://example.org');
    return response({ ok: true });
  });
  await unusual.getContent(1);
  for (const url of ['http://example.org', 'https://someone:password@example.org', 'https://example.org?x=1', 'invalid']) {
    assert.throws(() => new WordPressClient({ ...configuration, url }));
  }
});

test('upstream error diagnostics and oversize responses are not returned', async () => {
  const rejected = new WordPressClient(configuration, async () => new Response(JSON.stringify({ code: 'wassist_mcp_conflict', message: 'private diagnostic' }), { status: 409 }));
  await assert.rejects(rejected.getContent(1), error => /409.*wassist_mcp_conflict/.test(error.message) && !error.message.includes('private diagnostic'));
  const oversized = new WordPressClient(configuration, async () => new Response('x'.repeat(2 * 1024 * 1024 + 1)));
  await assert.rejects(oversized.getContent(1), /size limit/);
});

async function connected(readOnly = false) {
  const actions = [];
  const wp = {
    listContent: async args => ({ items: [args] }),
    getContent: async id => ({ id, version }),
    previewContent: async (id, supplied, changes) => {
      actions.push(['preview', id, supplied, changes]);
      return { change_id: changeId, before: { title: 'Before' }, after: changes };
    },
    changeAction: async (id, action) => {
      actions.push([action, id]);
      return { state: action };
    },
  };
  const server = createWassistMcp(wp, readOnly);
  const client = new Client({ name: 'test-client', version: '1.0.0' });
  const [clientTransport, serverTransport] = InMemoryTransport.createLinkedPair();
  await server.connect(serverTransport);
  await client.connect(clientTransport);
  return { client, server, actions };
}

test('MCP lists, stages and performs only explicit typed actions', async () => {
  const { client, server, actions } = await connected();
  try {
    const { tools } = await client.listTools();
    assert.equal(tools.length, 6);
    const apply = tools.find(tool => tool.name === 'apply_content_change');
    assert.equal(apply.annotations.destructiveHint, true);
    const call = (name, args) => client.callTool({ name, arguments: args });
    const invalid = await call('preview_content_change', { id: 1, version, changes: { arbitrary_metadata: 'test' } });
    assert.equal(invalid.isError, true);
    const preview = await call('preview_content_change', { id: 1, version, changes: { title: 'After' } });
    assert.equal(preview.structuredContent.change_id, changeId);
    assert.deepEqual(actions.map(action => action[0]), ['preview']);
    for (const args of [{ change_id: changeId }, { change_id: changeId, confirmed: false }]) {
      const invalidApply = await call('apply_content_change', args);
      assert.equal(invalidApply.isError, true);
    }
    assert.deepEqual(actions.map(action => action[0]), ['preview']);
    await call('apply_content_change', { change_id: changeId, confirmed: true });
    await call('undo_content_change', { change_id: changeId, confirmed: true });
    await call('discard_content_change', { change_id: changeId });
    assert.deepEqual(actions.map(action => action[0]), ['preview', 'apply', 'undo', 'discard']);
  } finally {
    await client.close();
    await server.close();
  }
});

test('read-only mode exposes no mutation tools', async () => {
  const { client, server } = await connected(true);
  try {
    const { tools } = await client.listTools();
    assert.deepEqual(tools.map(tool => tool.name).sort(), ['get_content', 'list_content']);
  } finally {
    await client.close();
    await server.close();
  }
});

test('the real stdio entry point negotiates MCP and lists tools', async () => {
  const client = new Client({ name: 'stdio-smoke', version: '1.0.0' });
  const transport = new StdioClientTransport({
    command: process.execPath,
    args: ['dist/index.js'],
    env: {
      WORDPRESS_URL: 'https://example.org',
      WORDPRESS_USERNAME: 'demo',
      WORDPRESS_APPLICATION_PASSWORD: 'test fixture',
      WASSIST_READ_ONLY: '1',
    },
    stderr: 'pipe',
  });
  try {
    await client.connect(transport);
    assert.equal((await client.listTools()).tools.length, 2);
  } finally {
    await client.close();
  }
});
