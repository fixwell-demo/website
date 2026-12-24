// Is the site up, and is it marked as a demo?
import { expect, test } from '@playwright/test';

test('home page is up', async ({ page }) => {
  const response = await page.goto('/');

  expect(response?.status()).toBe(200);
  await expect(page).toHaveTitle(/Fixwell Home Services/);
});

for (const path of ['/', '/services/', '/about/', '/contact/']) {
  test(`${path} shows the demo notice`, async ({ page }) => {
    await page.goto(path);
    const notice = page.getByRole('note', { name: 'Demo notice' });

    await expect(notice).toBeVisible();
    await expect(notice).toHaveText('Fictional company, demo data');
  });
}

test('embedded view of a page shows the demo notice', async ({ page }) => {
  await page.goto('/services/embed/');

  await expect(page.getByRole('note', { name: 'Demo notice' })).toHaveText(
    'Fictional company, demo data',
  );
});

test('home page asks search engines not to index it', async ({ page }) => {
  await page.goto('/');

  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/);
});

test('home page sends the x-robots-tag header', async ({ request }) => {
  const response = await request.get('/');

  expect(response.headers()['x-robots-tag']).toBe('noindex, nofollow, noarchive');
});

test('menu leads to the services page', async ({ page, isMobile }) => {
  await page.goto('/');
  if (isMobile) {
    await page.getByRole('button', { name: 'Menu', exact: true }).click();
  }

  await page
    .getByRole('navigation', { name: 'Main menu' })
    .getByRole('link', { name: 'Services', exact: true })
    .click();

  await expect(page).toHaveURL('/services/');
});
