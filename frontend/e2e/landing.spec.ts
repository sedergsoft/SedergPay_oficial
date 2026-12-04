import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

// La landing no necesita backend: si las tasas fallan, la UI muestra el estado
// vacío igualmente. Comprobamos estructura, idiomas, responsive y accesibilidad.

test.describe('landing pública', () => {
  test('renderiza la marca y no tiene violaciones críticas de accesibilidad', async ({ page }) => {
    await page.goto('/');
    await expect(page.locator('body')).toContainText('SEDERG_PAY');

    const results = await new AxeBuilder({ page })
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
      .analyze();
    expect(results.violations).toEqual([]);
  });

  test('cambia el idioma a ruso y actualiza el documento', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('radio', { name: 'Русский' }).click();
    await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
  });

  test('no desborda horizontalmente en móvil', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await page.goto('/');
    await expect(page.locator('body')).toBeVisible();
    const overflow = await page.evaluate(() => {
      const doc = document.documentElement;
      return doc.scrollWidth - doc.clientWidth;
    });
    expect(overflow).toBeLessThanOrEqual(1);
  });
});
