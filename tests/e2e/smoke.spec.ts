import { expect, test } from '@playwright/test';

const pages = [
  { path: '/', heading: 'Home repairs done right, the first time', level: 1 },
  { path: '/services/', heading: 'Services', level: 1 },
  { path: '/about/', heading: 'About Fixwell', level: 1 },
  { path: '/contact/', heading: 'Contact us', level: 1 },
];

for (const { path, heading, level } of pages) {
  test.describe(path, () => {
    test('loads with its heading and no horizontal scroll', async ({ page }) => {
      const response = await page.goto(path);

      expect(response?.status()).toBe(200);
      await expect(page).toHaveTitle(/Fixwell Home Services/);
      await expect(page.getByRole('heading', { name: heading, exact: true, level })).toBeVisible();
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow).toBeLessThanOrEqual(0);
    });

    test('shows the demo notice', async ({ page }) => {
      await page.goto(path);
      const notice = page.getByRole('note', { name: 'Demo notice' });

      await expect(notice).toBeVisible();
      await expect(notice).toHaveText('Fictional company, demo data');
    });
  });
}

test('embedded view of a page shows the demo notice', async ({ page }) => {
  await page.goto('/services/embed/');

  await expect(page.getByRole('note', { name: 'Demo notice' })).toHaveText(
    'Fictional company, demo data',
  );
});

test('contact page shows the phone number and email address', async ({ page }) => {
  await page.goto('/contact/');

  // The header and footer repeat both, so look at the page's own content.
  const main = page.getByRole('main');
  await expect(main.getByText('555-0100')).toBeVisible();
  await expect(main.getByText('hello@example.com')).toBeVisible();
});

test('home page asks search engines not to index it', async ({ page }) => {
  await page.goto('/');

  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/);
});

test('home page sends the x-robots-tag header', async ({ request }) => {
  const response = await request.get('/');

  expect(response.headers()['x-robots-tag']).toBe('noindex, nofollow, noarchive');
});

test('primary menu leads to the services page', async ({ page }) => {
  await page.goto('/');
  // Narrow screens collapse the menu behind a toggle.
  const toggle = page.getByRole('button', { name: 'Menu', exact: true });
  if (await toggle.isVisible()) {
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  }
  // Role queries skip hidden elements, so this matches whichever menu is on screen.
  const menu = page.getByRole('navigation', { name: /^(Main|Mobile) menu$/ });

  for (const name of ['Home', 'Services', 'About', 'Advice', 'Contact']) {
    await expect(menu.getByRole('link', { name, exact: true })).toBeVisible();
  }
  await menu.getByRole('link', { name: 'Services', exact: true }).click();

  await expect(page).toHaveURL(/\/services\/$/);
});
