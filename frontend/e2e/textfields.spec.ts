import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { mockApi, seedSession } from './helpers';

const shots = 'C:/Users/Kenneth/AppData/Local/Temp/opencode';

async function openAppMenu(page: import('@playwright/test').Page) {
  await page.locator('main').first().waitFor({ state: 'visible' });
  const toggle = page.getByRole('button', { name: /Abrir menú|Открыть меню/i });
  if ((await toggle.count()) === 0) return;
  const alreadyOpen = await page.locator('#app-menu').evaluate((el) => el.classList.contains('is-open')).catch(() => false);
  if (alreadyOpen) return;
  await toggle.click();
  // Los controles del menú lateral quedan fuera del viewport mientras
  // dura la transición de 250 ms: espera a que el panel esté asentado.
  await page.waitForFunction(() => {
    const menu = document.querySelector('#app-menu');
    return !!menu && Math.abs(menu.getBoundingClientRect().left) < 1;
  });
}

async function openProfileEditor(page: import('@playwright/test').Page) {
  await seedSession(page, 'customer');
  await mockApi(page);
  await page.goto('/');
  await openAppMenu(page);
  await page.locator('#app-menu').getByRole('button', { name: /Mi perfil/i }).evaluate((el: HTMLElement) => el.click());
  await expect(page.getByRole('button', { name: /Editar perfil/i })).toBeVisible();
  await page.getByRole('button', { name: /Editar perfil/i }).click();
  await expect(page.locator('input[name="first_name"]')).toBeVisible();
}

const readStyle = (el: Element) => {
  const c = getComputedStyle(el);
  return {
    background: c.backgroundColor,
    radius: c.borderRadius,
    border: c.borderColor,
    shadow: c.boxShadow,
    color: c.color,
    fontSize: c.fontSize,
    fontWeight: c.fontWeight,
  };
};

test('los inputs de texto comparten el estilo del combobox y de la fecha', async ({ page }) => {
  await openProfileEditor(page);
  const input = page.locator('input[name="first_name"]');
  const date = page.locator('.ui-date-trigger');
  const select = page.locator('.ui-select-trigger').first();

  const inputStyle = await input.evaluate(readStyle);
  const dateStyle = await date.evaluate(readStyle);
  const selectStyle = await select.evaluate(readStyle);

  console.log('input :', JSON.stringify(inputStyle));
  console.log('date  :', JSON.stringify(dateStyle));
  console.log('select:', JSON.stringify(selectStyle));

  expect(inputStyle.background).toBe(dateStyle.background);
  expect(inputStyle.background).toBe(selectStyle.background);
  expect(inputStyle.radius).toBe(dateStyle.radius);
  expect(inputStyle.radius).toBe(selectStyle.radius);
  expect(inputStyle.border).toBe(dateStyle.border);
  expect(inputStyle.border).toBe(selectStyle.border);
  expect(inputStyle.shadow).toBe(dateStyle.shadow);
  expect(inputStyle.shadow).toBe(selectStyle.shadow);
  expect(inputStyle.color).toBe(dateStyle.color);
  expect(inputStyle.fontSize).toBe(dateStyle.fontSize);
  expect(inputStyle.fontWeight).toBe(dateStyle.fontWeight);
  expect(parseFloat(inputStyle.radius)).toBeGreaterThan(20);

  // Foco: mismo anillo que el combobox.
  await input.focus();
  // Espera a que termine la transición de 200 ms.
  await page.waitForTimeout(350);
  const focused = await input.evaluate((el) => {
    const c = getComputedStyle(el);
    return {
      border: c.borderColor,
      shadow: c.boxShadow,
      background: c.backgroundColor,
    };
  });
  expect(focused.border).not.toBe(dateStyle.border);
  expect(focused.shadow).toContain('0px 0px 0px 3px');
  expect(focused.background).not.toBe(inputStyle.background);

  await page.locator('.pf-card').screenshot({ path: `${shots}/textfields-profile.png` });

  // Estado inválido: conserva el rojo del sistema sobre los tokens.
  await input.evaluate((el) => el.setAttribute('aria-invalid', 'true'));
  await page.waitForTimeout(250);
  const invalidBorder = await input.evaluate((el) => getComputedStyle(el).borderColor);
  expect(invalidBorder).toBe('rgb(217, 45, 53)');
  await input.evaluate((el) => el.removeAttribute('aria-invalid'));
});

test('el textarea usa los mismos tokens con radio de panel', async ({ page }) => {
  await openProfileEditor(page);
  const inputStyle = await page.locator('input[name="first_name"]').evaluate(readStyle);
  const textareaStyle = await page.evaluate(() => {
    const textarea = document.createElement('textarea');
    textarea.placeholder = 'Notas';
    document.querySelector('.modern-form')?.appendChild(textarea);
    const c = getComputedStyle(textarea);
    const style = {
      background: c.backgroundColor,
      radius: c.borderRadius,
      border: c.borderColor,
      shadow: c.boxShadow,
      color: c.color,
      fontSize: c.fontSize,
      fontWeight: c.fontWeight,
      placeholder: getComputedStyle(textarea, '::placeholder').color,
    };
    textarea.remove();
    return style;
  });
  console.log('textarea:', JSON.stringify(textareaStyle));
  expect(textareaStyle.background).toBe(inputStyle.background);
  expect(textareaStyle.border).toBe(inputStyle.border);
  expect(textareaStyle.shadow).toBe(inputStyle.shadow);
  expect(textareaStyle.color).toBe(inputStyle.color);
  expect(parseFloat(textareaStyle.radius)).toBeGreaterThan(12);
  expect(parseFloat(textareaStyle.radius)).toBeLessThan(24);
});

test('la calculadora alinea la altura del input con su combobox', async ({ page }) => {
  test.setTimeout(90_000);
  await mockApi(page);
  await page.goto('/');
  const amount = page.locator('.calculator-amount');
  const select = page.locator('.calculator-field .ui-select-trigger').first();
  await expect(amount).toBeVisible();
  const amountBox = await amount.boundingBox();
  const selectBox = await select.boundingBox();
  console.log('calculator boxes:', JSON.stringify({ amountBox, selectBox }));
  expect(amountBox?.height).toBe(selectBox?.height);
  expect(amountBox?.height).toBeGreaterThan(48);
  await page.locator('.landing-calculator').screenshot({ path: `${shots}/textfields-calculator.png` });

  // Axe sobre la calculadora con los campos ya unificados.
  const results = await new AxeBuilder({ page })
    .include('.calculator')
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
    .analyze();
  expect(results.violations).toEqual([]);
});

test('la pantalla de acceso usa el mismo lenguaje visual', async ({ page }) => {
  await mockApi(page);
  await page.goto('/');
  await page.getByRole('button', { name: /Ya tengo una cuenta|У меня уже есть аккаунт|I already have an account/i }).first().click();
  const email = page.locator('input[name="email"]');
  await expect(email).toBeVisible();
  const emailStyle = await email.evaluate(readStyle);
  const langStyle = await page.locator('.language-trigger').evaluate(readStyle);
  console.log('auth input:', JSON.stringify(emailStyle));
  console.log('auth lang :', JSON.stringify(langStyle));
  expect(emailStyle.background).toBe(langStyle.background);
  expect(emailStyle.border).toBe(langStyle.border);
  expect(emailStyle.shadow).toBe(langStyle.shadow);
  expect(parseFloat(emailStyle.radius)).toBeGreaterThan(20);
  await page.locator('.auth-form-wrap').screenshot({ path: `${shots}/textfields-auth.png` });
});

test('modo oscuro: los campos de texto usan los tokens oscuros', async ({ page }) => {
  await mockApi(page);
  await page.goto('/');
  await openAppMenu(page);
  await page.getByRole('button', { name: /modo de visualización/i }).click();
  await page.waitForTimeout(300);
  await page.keyboard.press('Escape');
  const amount = page.locator('.calculator-amount');
  const select = page.locator('.calculator-field .ui-select-trigger').first();
  const amountStyle = await amount.evaluate(readStyle);
  const selectStyle = await select.evaluate(readStyle);
  console.log('dark input :', JSON.stringify(amountStyle));
  console.log('dark select:', JSON.stringify(selectStyle));
  expect(amountStyle.background).toBe(selectStyle.background);
  expect(amountStyle.border).toBe(selectStyle.border);
  expect(amountStyle.shadow).toBe(selectStyle.shadow);
  expect(amountStyle.background).not.toBe('rgb(255, 255, 255)');
  await page.locator('.landing-calculator').screenshot({ path: `${shots}/textfields-calculator-dark.png` });
});
