import { Page, Route } from '@playwright/test';

// Respuestas deterministas para `/api` en las pruebas e2e. La app tolera
// fallos de red, pero con estos mocks los flujos renderizan datos reales.
const USER = {
  public_id: 'usr_test_1',
  email: 'ana@example.com',
  first_name: 'Ana',
  last_name: 'Pérez',
  role: 'customer' as const,
  status: 'active',
  two_factor_enabled: false,
};

const ADMIN = { ...USER, public_id: 'usr_admin_1', email: 'admin@example.com', first_name: 'Ada', role: 'admin' as const };

const RATE = (base: string, quote: string, rate: string) => ({
  base_currency: base,
  quote_currency: quote,
  rate,
  source: 'oficial',
  source_label: 'Banco Central de Cuba',
  effective_date: '2026-01-15',
  manual_override: false,
});

const ADMIN_SUMMARY = {
  scope: 'platform',
  totals: {
    total_users: 12,
    active_users: 10,
    total_remittances: 34,
    total_quotes: 40,
    completed_remittances: 20,
    pending_remittances: 5,
    customer_users: 10,
    manager_users: 1,
    total_beneficiaries: 8,
    total_deposits: 30,
    confirmed_deposits: 25,
    total_payouts: 22,
    paid_payouts: 20,
    total_kyc_cases: 12,
    pending_kyc_cases: 2,
    total_kyc_documents: 18,
    approved_kyc_cases: 9,
    total_compliance_reviews: 15,
    total_reconciliation_cases: 3,
    open_reconciliation_cases: 1,
    total_notifications: 50,
    unread_notifications: 4,
    total_ledger_entries: 120,
    total_ledger_review_flags: 2,
    total_audit_events: 80,
    active_funding_methods: 3,
    active_funding_accounts: 2,
    active_bank_connections: 1,
  },
  users_by_role: [{ role: 'customer', total: 11 }],
  amounts: {
    sent: [{ currency: 'RUB', amount: '150000.00' }],
    received: [{ currency: 'CUP', amount: '75000.00' }],
    fees: [{ currency: 'RUB', amount: '1500.00' }],
  },
  directions: [
    { direction: 'ru_cu', currency: 'RUB', operations: 20, sent_amount: '100000.00', receive_currency: 'CUP', received_amount: '50000.00' },
  ],
  statuses: [{ status: 'completed', operations: 20, send_amount: '100000.00', currency: 'RUB' }],
  recent_operations: [],
};

type Option = { body: unknown; status?: number };
type Overrides = Record<string, Option | ((route: Route) => Promise<void> | void)>;

export async function seedSession(page: Page, role: 'customer' | 'admin' = 'customer') {
  await page.addInitScript((value) => {
    window.localStorage.setItem('sederg_user', value);
  }, role === 'admin' ? ADMIN.public_id : USER.public_id);
}

export async function mockApi(page: Page, overrides: Overrides = {}) {
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname;

    const overrideKey = Object.keys(overrides).find((key) => path.endsWith(key));
    if (overrideKey) {
      const value = overrides[overrideKey];
      if (typeof value === 'function') { await value(route); return; }
      await route.fulfill({
        status: value.status ?? 200,
        contentType: 'application/json',
        body: JSON.stringify(value.body),
      });
      return;
    }

    if (path.endsWith('/auth/me')) return json(route, ADMIN.public_id === (url.searchParams.get('id') ?? '') ? ADMIN : USER);
    if (path.endsWith('/notifications/unread-count')) return json(route, { unread_count: 0 });
    if (path.endsWith('/notifications')) return json(route, { items: [], unread_count: 0 });
    if (path.endsWith('/admin/summary')) return json(route, ADMIN_SUMMARY);
    if (path.endsWith('/remittances')) return json(route, []);
    if (path.endsWith('/beneficiaries')) return json(route, []);
    if (path.endsWith('/exchange-rates/current')) {
      return json(route, RATE(url.searchParams.get('base') ?? 'RUB', url.searchParams.get('quote') ?? 'CUP', '82.5'));
    }
    if (path.endsWith('/exchange-rates/history')) {
      return json(route, { base_currency: 'RUB', quote_currency: 'CUP', points: [] });
    }
    if (path.endsWith('/platform/appearance')) return json(route, { theme: 'light' });
    if (path.endsWith('/platform/chart')) {
      return json(route, {
        show_admin_rates: true, show_legend: true, show_hover: true, show_crosshair: true,
        show_admin_markers: true, history_days: 30, default_pair: 'RUB_CUP', height: 320,
      });
    }
    return json(route, {});
  });

  await page.route('**/api/v1/auth/me', async (route) => {
    const hdr = route.request().headers()['x-user-public-id'] ?? '';
    const stored = hdr || await page.evaluate(() => window.localStorage.getItem('sederg_user')).catch(() => '');
    await json(route, stored === ADMIN.public_id ? ADMIN : USER);
  });
}

async function json(route: Route, body: unknown, status = 200) {
  await route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
}
