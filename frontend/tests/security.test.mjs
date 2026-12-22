import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { join } from 'node:path';
import { createServer as createHttpServer } from 'node:http';
import { pathToFileURL } from 'node:url';
import test from 'node:test';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router-dom';
import { build, preview } from 'vite';
import { documentCsp, previewHeaders } from '../security/headers.js';
import { avatarMediaUrl, taskMediaUrl } from '../src/shared/mediaUrl.ts';

test('media URLs accept only exact private endpoints', () => {
  assert.equal(taskMediaUrl('/api/v1/tasks/42/media', 42), '/api/v1/tasks/42/media');
  assert.equal(avatarMediaUrl('/api/v1/me/avatar?v=1790000000'), '/api/v1/me/avatar?v=1790000000');
  assert.equal(avatarMediaUrl('/api/v1/me/avatar'), '/api/v1/me/avatar');
  for (const value of [
    null, {}, 42, '', 'javascript:alert(1)', 'data:image/svg+xml,example', 'blob:unexpected',
    '//example.invalid/image', 'https://example.invalid/image',
    '/api/v1/tasks/43/media', '/api/v1/tasks/42/media?extra=1',
    '/api/v1/tasks/42/media\n', '/api/v1/tasks/42/../media',
    '/api/v1/me/avatar?v=12&extra=1', '/api/v1/me/avatar\n',
    '/api/v1/me/%61vatar', '/api/v1/me/avatar#fragment',
  ]) {
    assert.equal(taskMediaUrl(value, 42), null, String(value));
    assert.equal(avatarMediaUrl(value), null, String(value));
  }
  assert.equal(taskMediaUrl('/api/v1/tasks/0/media', 0), null);
  assert.equal(taskMediaUrl('/api/v1/tasks/9007199254740992/media', 9007199254740992), null);
});

test('the actual QuestCard renders user-controlled markup as escaped text', async () => {
  const folder = await mkdtemp(join(process.cwd(), '.security-test-'));
  try {
    await build({
      logLevel: 'silent',
      build: {
        ssr: 'src/features/quests/QuestCatalog.tsx',
        outDir: folder,
        copyPublicDir: false,
        rollupOptions: { output: { entryFileNames: 'quest-card.mjs' } },
      },
    });
    const { QuestCard } = await import(pathToFileURL(join(folder, 'quest-card.mjs')).href);
    const payload = '<img src=x onerror="console.log(1)">';
    const quest = { id: 42, title: payload, description: '<script>test</script>', author: 'A & B',
      rating: null, task_count: 1, time_limit_seconds: 60, created_at: '' };
    const html = renderToStaticMarkup(React.createElement(MemoryRouter, null, React.createElement(QuestCard, { quest })));
    assert.ok(html.includes('&lt;img src=x onerror=&quot;console.log(1)&quot;&gt;'));
    assert.ok(html.includes('&lt;script&gt;test&lt;/script&gt;'));
    assert.ok(html.includes('A &amp; B'));
    assert.ok(!html.includes('<script>') && !html.includes('<img src=x'));
  } finally {
    await rm(folder, { recursive: true, force: true });
  }
});

test('built SPA and history fallback serve the enforcing CSP and security headers', async () => {
  const server = await preview({ logLevel: 'silent', preview: { host: '127.0.0.1', port: 0, strictPort: true } });
  try {
    const origin = 'http://127.0.0.1:' + server.httpServer.address().port;
    for (const path of ['/', '/quests/42', '/profile']) {
      const response = await fetch(origin + path, { headers: { Accept: 'text/html' } });
      assert.equal(response.status, 200);
      for (const [name, value] of Object.entries(previewHeaders)) {
        assert.equal(response.headers.get(name), value, path + ' ' + name);
      }
      assert.equal(response.headers.get('content-security-policy-report-only'), null);
      assert.match(await response.text(), /<div id="root"><\/div>/);
    }
  } finally {
    server.httpServer.closeAllConnections();
    await new Promise((resolve, reject) => server.httpServer.close(error => error ? reject(error) : resolve()));
  }
});

test('deployment header include matches preview without unsafe script sources', async () => {
  const nginx = await readFile(new URL('../../deploy/nginx/spa-security.conf', import.meta.url), 'utf8');
  for (const [name, value] of Object.entries(previewHeaders)) {
    assert.ok(nginx.includes(`add_header ${name} "${value}" always;`), name);
  }
  assert.ok(!documentCsp.includes('unsafe-inline'));
  assert.ok(!documentCsp.includes('unsafe-eval'));
  assert.match(documentCsp, /frame-ancestors 'none'/);
  assert.match(documentCsp, /img-src 'self' blob:/);
});

test('preview proxy preserves the narrower API security policy', async () => {
  const apiCsp = "default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; sandbox";
  const backend = createHttpServer((request, response) => {
    response.writeHead(200, {
      'Content-Type': 'application/json',
      'Content-Security-Policy': apiCsp,
      'Cache-Control': 'private, no-store',
    });
    response.end('{"token":"test-fixture"}');
  });
  await new Promise((resolve, reject) => {
    backend.once('error', reject);
    backend.listen(0, '127.0.0.1', resolve);
  });
  let server;
  try {
    server = await preview({
      logLevel: 'silent',
      preview: {
        host: '127.0.0.1', port: 0, strictPort: true,
        proxy: { '/api': { target: 'http://127.0.0.1:' + backend.address().port, changeOrigin: true } },
      },
    });
    const response = await fetch('http://127.0.0.1:' + server.httpServer.address().port + '/api/v1/csrf');
    assert.equal(response.status, 200);
    assert.equal(response.headers.get('content-security-policy'), apiCsp);
    assert.equal(response.headers.get('cache-control'), 'private, no-store');
    assert.deepEqual(await response.json(), { token: 'test-fixture' });
  } finally {
    if (server) {
      server.httpServer.closeAllConnections();
      await new Promise(resolve => server.httpServer.close(resolve));
    }
    backend.closeAllConnections();
    await new Promise(resolve => backend.close(resolve));
  }
});
