import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

// Formularios públicos de acceso: obligatoriedad visible y validación nativa.
test.describe('formularios de acceso', () => {
  test('el login marca los campos obligatorios y los valida', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('button', { name: 'Iniciar sesión' }).first().click();

    await expect(page.getByText('Los campos marcados con * son obligatorios.')).toBeVisible();
    const email = page.locator('input[name="email"]');
    const password = page.locator('input[name="password"]');
    await expect(email).toHaveAttribute('required', '');
    await expect(email).toHaveAttribute('aria-required', 'true');
    await expect(password).toHaveAttribute('required', '');

    await page.getByRole('button', { name: 'Iniciar sesión' }).last().click();
    expect(await email.evaluate((el: HTMLInputElement) => el.validity.valueMissing)).toBe(true);
    await expect(email).toBeFocused();
  });

  test('el registro exige todos los campos, consentimientos y no tiene violaciones axe', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('button', { name: 'Crear cuenta' }).first().click();

    await expect(page.getByText('Los campos marcados con * son obligatorios.')).toBeVisible();
    for (const name of ['first_name', 'last_name', 'email', 'password']) {
      const field = page.locator(`input[name="${name}"]`);
      await expect(field).toHaveAttribute('required', '');
      await expect(field).toHaveAttribute('aria-required', 'true');
    }
    // CountrySelect es un control personalizado: expone aria-required en el disparador
    // y mantiene el valor en un input oculto con nombre.
    await expect(page.locator('button[aria-haspopup="listbox"]')).toHaveAttribute('aria-required', 'true');
    await expect(page.locator('input[type="hidden"][name="country"]')).toHaveValue(/^(CU|RU)$/);
    await expect(page.locator('input[name="accept_terms"]')).toHaveAttribute('required', '');
    await expect(page.locator('input[name="accept_privacy"]')).toHaveAttribute('required', '');

    const results = await new AxeBuilder({ page })
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
      .analyze();
    expect(results.violations).toEqual([]);
  });

  test('la leyenda y los asteriscos se traducen al ruso', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('radio', { name: 'Русский' }).click();
    await page.getByRole('button', { name: 'Создать аккаунт' }).first().click();
    await expect(page.getByText('Поля, отмеченные *, обязательны для заполнения.')).toBeVisible();
  });
});
