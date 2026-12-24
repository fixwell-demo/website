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
  const menu = page.getByRole('navigation', { name: 'Main menu' });

  for (const name of ['Home', 'Services', 'About', 'Advice', 'Contact']) {
    await expect(menu.getByRole('link', { name, exact: true })).toBeVisible();
  }
  await menu.getByRole('link', { name: 'Services', exact: true }).click();

  await expect(page).toHaveURL(/\/services\/$/);
});

// WordPress marks the posts page as a parent of every non-page view.
for (const { path, highlighted } of [
  { path: '/spring-plumbing-checks/', highlighted: 1 },
  { path: '/category/uncategorized/', highlighted: 1 },
  { path: '/no-such-page/', highlighted: 0 },
  { path: '/?s=plumbing', highlighted: 0 },
  { path: '/about/', highlighted: 0 },
]) {
  test(`menu highlights the blog only inside it: ${path}`, async ({ page }) => {
    await page.goto(path);

    await expect(page.locator('.fx-header .current_page_parent')).toHaveCount(highlighted);
  });
}

test('posts page shows its introduction, and other archives do not', async ({ page }) => {
  const intro = 'Seasonal tips on looking after your home.';
  await page.goto('/advice/');
  await expect(page.getByRole('main').getByText(intro)).toBeVisible();

  await page.goto('/category/uncategorized/');
  await expect(page.getByRole('main').getByText(intro)).toHaveCount(0);
});

test('the whole post card leads to the post', async ({ page }) => {
  await page.goto('/advice/');
  const card = page.locator('.fx-post-card').first();
  const href = await card.getByRole('link').getAttribute('href');
  const box = await card.boundingBox();

  await card.click({ position: { x: box!.width - 8, y: box!.height - 8 } });

  await expect(page).toHaveURL(href!);
});

test('search results offer a large enough way home', async ({ page }) => {
  await page.goto('/?s=plumbing');
  const link = page.getByRole('main').getByRole('link', { name: 'Go to the home page' });

  expect((await link.boundingBox())!.height).toBeGreaterThanOrEqual(44);
});

test('footer shows the opening hours, Sunday included', async ({ page }) => {
  await page.goto('/about/');

  await expect(page.getByRole('contentinfo').getByText('Closed on Sunday')).toBeVisible();
});

test('embedded view asks nothing of other hosts', async ({ request }) => {
  // A post: Elementor serves a page's embed address with the page template instead.
  const html = await (await request.get('/spring-plumbing-checks/embed/')).text();

  expect(html).toContain('class="wp-embed');
  expect(html).not.toContain('s.w.org');
});

test.describe('phone menu without JavaScript', () => {
  test.use({ javaScriptEnabled: false, viewport: { width: 375, height: 812 } });

  test('is open', async ({ page }) => {
    await page.goto('/');

    await expect(
      page.getByRole('navigation', { name: 'Main menu' }).getByRole('link', { name: 'Services' }),
    ).toBeVisible();
  });
});

test('phone menu is open when its script fails to load', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.route('**/assets/js/navigation.js*', (route) => route.abort());
  await page.goto('/');

  await expect(
    page.getByRole('navigation', { name: 'Main menu' }).getByRole('link', { name: 'Services' }),
  ).toBeVisible();
  await expect(page.getByRole('button', { name: 'Menu', exact: true })).toBeHidden();
});

test('search results describe a page by its summary', async ({ page }) => {
  await page.goto('/?s=plumbing');

  await expect(
    page.getByRole('main').getByText('What we repair and clean, typical jobs and prices per visit.'),
  ).toBeVisible();
});
