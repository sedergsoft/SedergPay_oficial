let cachedApiBase = '';
let cachedToken = '';

export async function getCsrfToken(apiBase, fetcher = fetch) {
  const normalizedBase = String(apiBase ?? '').replace(/\/+$/, '');
  if (!normalizedBase) throw new Error('CSRF API base URL is not configured');
  if (cachedApiBase === normalizedBase && cachedToken) return cachedToken;

  const response = await fetcher(`${normalizedBase}/api/v1/auth/csrf`, {
    method: 'GET',
    credentials: 'include',
    headers: { Accept: 'application/json' },
  });
  const body = await response.json().catch(() => ({}));
  const token = typeof body.csrf_token === 'string' ? body.csrf_token : '';
  if (!response.ok || !/^[a-f0-9]{64}$/i.test(token)) {
    throw new Error(body.message ?? `Unable to obtain CSRF token (HTTP ${response.status})`);
  }
  cachedApiBase = normalizedBase;
  cachedToken = token;
  return token;
}

export function clearCsrfToken() {
  cachedApiBase = '';
  cachedToken = '';
}
