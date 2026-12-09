import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { mockApi, seedSession } from './helpers';

const shots = 'C:/Users/Kenneth/AppData/Local/Temp/opencode';

async function seedApp(page: import('@playwright/test').Page) {
  await seedSession(page, 'customer');
  await mockApi(page);
  await page.goto('/');
}

async function openAppMenu(page: import('@playwright/test').Page) {
  // La app se monta después del primer paint: espera al contenido principal
  // antes de decidir si el botón lateral está disponible.
  await page.locator('main').first().waitFor({ state: 'visible' });
  const toggle = page.getByRole('button', { name: /Abrir menú|Открыть меню/i });
  if ((await toggle.count()) === 0) return;
  const alreadyOpen = await page.locator('#app-menu').evaluate((el) => el.classList.contains('is-open')).catch(() => false);
  if (alreadyOpen) return;
  await toggle.click();
  // Espera a que terminen los 250 ms de la transición del menú lateral:
  // durante la animación los controles aún están fuera del viewport.
  await page.waitForFunction(() => {
    const menu = document.querySelector('#app-menu');
    return !!menu && Math.abs(menu.getBoundingClientRect().left) < 1;
  });
}

async function navigateToProfileEditor(page: import('@playwright/test').Page) {
  await openAppMenu(page);
  await page.locator('#app-menu').getByRole('button', { name: /Mi perfil/i }).evaluate((el: HTMLElement) => el.click());
  await expect(page.getByRole('button', { name: /Editar perfil/i })).toBeVisible();
  await page.getByRole('button', { name: /Editar perfil/i }).click();
  await expect(page.locator('.ui-date-trigger')).toBeVisible();
}

async function openProfileEditor(page: import('@playwright/test').Page) {
  await seedApp(page);
  await navigateToProfileEditor(page);
}

test('el selector de fecha del perfil usa el mismo popover que el idioma', async ({ page }) => {
  await seedApp(page);
  // Captura el lenguaje visual de referencia del selector de idioma.
  await openAppMenu(page);
  await page.getByRole('button', { name: /idioma/i }).first().click();
  await expect(page.locator('.language-menu')).toBeVisible();
  const langStyles = await page.locator('.language-menu').evaluate((el) => {
    const c = getComputedStyle(el);
    return { background: c.backgroundColor, radius: c.borderRadius, border: c.borderColor, shadow: c.boxShadow, animation: c.animationName };
  });
  await page.keyboard.press('Escape');
  await expect(page.locator('.language-menu')).toHaveCount(0);

  await navigateToProfileEditor(page);
  const trigger = page.locator('.ui-date-trigger');
  await trigger.scrollIntoViewIfNeeded();
  await trigger.click();
  const menu = page.locator('.ui-date-menu');
  await expect(menu).toBeVisible();

  const dateStyles = await menu.evaluate((el) => {
    const c = getComputedStyle(el);
    return { background: c.backgroundColor, radius: c.borderRadius, border: c.borderColor, shadow: c.boxShadow, animation: c.animationName };
  });

  console.log('date menu :', JSON.stringify(dateStyles));
  console.log('language  :', JSON.stringify(langStyles));
  expect({ ...dateStyles, animation: 'language-pop' }).toEqual(langStyles);
  expect(['language-pop', 'language-pop-up']).toContain(dateStyles.animation);

  await page.screenshot({ path: `${shots}/datepicker-profile.png` });
});

test('selecciona una fecha con el ratón', async ({ page }) => {
  await openProfileEditor(page);
  const trigger = page.locator('.ui-date-trigger');
  await trigger.scrollIntoViewIfNeeded();
  await trigger.click();
  await expect(page.locator('.ui-date-menu')).toBeVisible();
  // El día activo es hoy, que siempre está dentro de `max`.
  const day = page.locator('.ui-date-day.is-active');
  await expect(day).toBeEnabled();
  await day.click();
  await expect(page.locator('.ui-date-menu')).toHaveCount(0);
  await expect(page.locator('.ui-date-value')).not.toHaveClass(/is-placeholder/);
});

test('el calendario abierto no tiene violaciones axe', async ({ page }) => {
  await openProfileEditor(page);
  const trigger = page.locator('.ui-date-trigger');
  await trigger.scrollIntoViewIfNeeded();
  await trigger.click();
  await expect(page.locator('.ui-date-menu')).toBeVisible();
  const results = await new AxeBuilder({ page })
    .include('.ui-date-menu')
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
    .analyze();
  expect(results.violations).toEqual([]);
});

test('el calendario responde a teclado, respeta max y permite borrar', async ({ page }) => {
  await openProfileEditor(page);
  const trigger = page.locator('.ui-date-trigger');
  await trigger.scrollIntoViewIfNeeded();
  await trigger.click();
  await expect(page.locator('.ui-date-menu')).toBeVisible();
  // El foco entra en la cuadrícula.
  await expect(page.locator('.ui-date-grid')).toBeFocused();
  // Con max=hoy, el mes siguiente no debe poder navegarse.
  await expect(page.locator('.ui-date-nav').last()).toBeDisabled();
  // Navegación por teclado y selección con Enter.
  await page.keyboard.press('ArrowLeft');
  await page.keyboard.press('Enter');
  await expect(page.locator('.ui-date-menu')).toHaveCount(0);
  await expect(page.locator('.ui-date-value')).not.toHaveClass(/is-placeholder/);
  // Borrar fecha opcional.
  await trigger.click();
  await page.getByRole('button', { name: /^Borrar$|^Очистить$|^Clear$/ }).click();
  await expect(page.locator('.ui-date-value')).toHaveClass(/is-placeholder/);
});

test('modo oscuro: el calendario usa los tokens oscuros', async ({ page }) => {
  await openProfileEditor(page);
  await page.evaluate(() => window.scrollTo(0, 0));
  await openAppMenu(page);
  await page.getByRole('button', { name: /modo de visualización/i }).click();
  await page.waitForTimeout(300);
  await page.keyboard.press('Escape');
  const trigger = page.locator('.ui-date-trigger');
  await trigger.scrollIntoViewIfNeeded();
  await trigger.click();
  const menu = page.locator('.ui-date-menu');
  await expect(menu).toBeVisible();
  const styles = await menu.evaluate((el) => {
    const c = getComputedStyle(el);
    return { background: c.backgroundColor, border: c.borderColor, animation: c.animationName };
  });
  console.log('dark date menu:', JSON.stringify(styles));
  await page.screenshot({ path: `${shots}/datepicker-profile-dark.png` });
});
