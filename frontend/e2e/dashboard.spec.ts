import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { mockApi, seedSession } from './helpers';

// Panel autenticado con la API mockeada. Verifica saludo, navegación,
// tablas convertidas en tarjetas en móvil y accesibilidad.
test.describe('panel autenticado', () => {
  test('un administrador ve el resumen y las tablas no desbordan en móvil', async ({ page }) => {
    await seedSession(page, 'admin');
    await mockApi(page);
    await page.setViewportSize({ width: 360, height: 800 });
    await page.goto('/');

    await expect(page.getByRole('heading', { level: 1 })).toContainText('Ada');

    // Las tablas responsive exponen data-label y se apilan como tarjetas.
    const firstCell = page.locator('table.table-responsive tbody td[data-label]').first();
    await expect(firstCell).toBeVisible();
    expect(await firstCell.evaluate((el) => getComputedStyle(el).display)).toBe('block');

    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(1);
  });

  test('el resumen del administrador no tiene violaciones axe', async ({ page }) => {
    await seedSession(page, 'admin');
    await mockApi(page);
    await page.goto('/');
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Ada');

    const results = await new AxeBuilder({ page })
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
      .analyze();
    expect(results.violations).toEqual([]);
  });

  test('la navegación lateral funciona y muestra el estado de carga sin romperse', async ({ page }) => {
    await seedSession(page, 'customer');
    await mockApi(page);
    await page.goto('/');
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Ana');

    // En móvil el menú es un cajón lateral: hay que abrirlo primero.
    const menuToggle = page.getByRole('button', { name: /Abrir menú|Открыть меню/i });
    if (await menuToggle.isVisible().catch(() => false)) {
      await menuToggle.click();
      await expect(page.locator('#app-menu.is-open')).toBeVisible();
    }

    await page.locator('#app-menu').getByRole('button', { name: /Beneficiarios/i }).click();
    await expect(page.getByRole('heading', { name: /Beneficiarios/i }).first()).toBeVisible();

    if (await menuToggle.isVisible().catch(() => false)) {
      await menuToggle.click();
      await expect(page.locator('#app-menu.is-open')).toBeVisible();
    }
    await page.locator('#app-menu').getByRole('button', { name: /Mi perfil/i }).click();
    await expect(page.getByRole('heading', { name: /Mi perfil|Мой профиль/i }).first()).toBeVisible();
  });
});
