import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { mockApi, seedSession } from './helpers';

test.describe('flujos autenticados (API mockeada)', () => {
  test('login muestra el panel cuando la API responde ok', async ({ page }) => {
    await mockApi(page, {
      '/auth/login': { body: { public_id: 'usr_test_1', email: 'ana@example.com', first_name: 'Ana', last_name: 'Pérez', role: 'customer', status: 'active' } },
    });
    await page.goto('/?access=login');

    await page.locator('input[name="email"]').fill('ana@example.com');
    await page.locator('input[name="password"]').fill('Password123456!');
    await page.getByRole('button', { name: 'Iniciar sesión' }).last().click();

    await expect(page.getByRole('heading', { level: 1 })).toContainText('Ana');
  });

  test('beneficiarios carga y no tiene violaciones axe', async ({ page }) => {
    await seedSession(page, 'customer');
    await mockApi(page);
    await page.goto('/');
    const menuToggle = page.getByRole('button', { name: /Abrir menú|Открыть меню/i });
    if (await menuToggle.isVisible().catch(() => false)) {
      await menuToggle.click();
      await expect(page.locator('#app-menu.is-open')).toBeVisible();
    }
    await page.locator('#app-menu').getByRole('button', { name: /Beneficiarios/i }).evaluate((el: HTMLElement) => el.click());
    await expect(page.getByRole('heading', { name: /Beneficiarios/i }).first()).toBeVisible();

    const results = await new AxeBuilder({ page })
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
      .analyze();
    expect(results.violations).toEqual([]);
  });
});
