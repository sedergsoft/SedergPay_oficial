import { test, expect, Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

// Página pública de pago: se mockea `/api` para probar los estados sin backend.
const TOKEN = 'abcdef1234567890abcdef';

type PaymentBody = {
  status: string;
  amount?: string;
  currency_code?: string;
  can_confirm?: boolean;
  expires_at?: string | null;
};

async function mockPayment(page: Page, body: PaymentBody) {
  await page.route('**/api/v1/public/payments/**', async (route) => {
    if (route.request().method() === 'POST') {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ public_id: 'pay_1', status: 'confirmed', remittance_status: 'processing' }),
      });
      return;
    }
    const expires = body.expires_at === undefined
      ? new Date(Date.now() + 15 * 60_000).toISOString()
      : body.expires_at;
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        status: 'pending',
        amount: '1000.00',
        currency_code: 'RUB',
        can_confirm: true,
        bank_name: 'Banco de prueba',
        account_holder_name: 'SEDERG_PAY',
        account_mask: '**** 1234',
        routing_mask: '**** 5678',
        payment_reference: 'REF-123',
        method_name: 'Transferencia',
        remittance_reference: 'SED-0001',
        expires_at: expires,
        ...body,
      }),
    });
  });
}

test.describe('página pública de pago', () => {
  test('muestra importe, referencia y confirma el pago', async ({ page }) => {
    await mockPayment(page, { status: 'pending' });
    await page.goto(`/pay/${TOKEN}`);

    await expect(page.getByText('SED-0001')).toBeVisible();
    await expect(page.getByText('1000.00 RUB')).toBeVisible();
    await expect(page.getByText('REF-123')).toBeVisible();

    await page.getByRole('button', { name: /confirmar/i }).click();
    await expect(page.getByText(/confirmad/i)).toBeVisible();
  });

  test('no tiene violaciones de accesibilidad', async ({ page }) => {
    await mockPayment(page, { status: 'pending' });
    await page.goto(`/pay/${TOKEN}`);
    await expect(page.getByText('1000.00 RUB')).toBeVisible();

    const results = await new AxeBuilder({ page })
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
      .analyze();
    expect(results.violations).toEqual([]);
  });

  test('muestra el estado vencido sin permitir confirmar', async ({ page }) => {
    await mockPayment(page, { status: 'expired', expires_at: null, can_confirm: false });
    await page.goto(`/pay/${TOKEN}`);
    await expect(page.getByText(/vencid/i).first()).toBeVisible();
    await expect(page.getByRole('button', { name: /confirmar/i })).toHaveCount(0);
  });
});
