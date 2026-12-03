import test from 'node:test';
import assert from 'node:assert/strict';
import { clearCsrfToken, getCsrfToken } from '../src/security/csrf.mjs';

test('fetches a CSRF token from the API with credentials and caches it in memory', async () => {
  clearCsrfToken();
  const calls = [];
  const fetcher = async (url, options) => {
    calls.push({ url, options });
    return new Response(JSON.stringify({ csrf_token: 'a'.repeat(64) }), {
      status: 200,
      headers: { 'Content-Type': 'application/json' },
    });
  };

  assert.equal(await getCsrfToken('https://api.example.test', fetcher), 'a'.repeat(64));
  assert.equal(await getCsrfToken('https://api.example.test', fetcher), 'a'.repeat(64));
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, 'https://api.example.test/api/v1/auth/csrf');
  assert.equal(calls[0].options.credentials, 'include');
  assert.equal(calls[0].options.method, 'GET');
});

test('rejects a malformed or absent CSRF token', async () => {
  clearCsrfToken();
  const fetcher = async () => new Response(JSON.stringify({ csrf_token: 'not-a-token' }), { status: 200 });
  await assert.rejects(getCsrfToken('https://api.example.test', fetcher), /CSRF/i);
});

test('clears the in-memory token so a later session re-fetches it', async () => {
  clearCsrfToken();
  let requests = 0;
  const fetcher = async () => {
    requests += 1;
    return new Response(JSON.stringify({ csrf_token: String(requests).padStart(64, '0') }), { status: 200 });
  };
  const first = await getCsrfToken('https://api.example.test', fetcher);
  clearCsrfToken();
  const second = await getCsrfToken('https://api.example.test', fetcher);
  assert.notEqual(first, second);
  assert.equal(requests, 2);
});
