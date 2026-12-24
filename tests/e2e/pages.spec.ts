import { expect, test } from '@playwright/test';

const hours = ['Monday to Friday, 8:00 to 18:00', 'Saturday, 9:00 to 14:00', 'Closed on Sunday'];

const services = [
  { id: 'plumbing', card: 'About plumbing', price: '$85' },
  { id: 'electrical', card: 'About electrical', price: '$95' },
  { id: 'cleaning', card: 'About cleaning', price: '$60' },
  { id: 'appliance-repair', card: 'About appliances', price: '$75' },
];

const figures = ['15', '4,800', '12'];

test.describe('home', () => {
  test('leads with its heading, the two actions and the opening hours', async ({ page }) => {
    await page.goto('/');
    const main = page.getByRole('main');

    await expect(main.getByRole('heading', { level: 1 })).toHaveText(
      'Home repairs done right, the first time',
    );
    await expect(main.getByRole('link', { name: 'Book a visit' }).first()).toHaveAttribute(
      'href',
      '/contact/',
    );
    await expect(main.getByRole('link', { name: 'See services' })).toHaveAttribute(
      'href',
      '/services/',
    );
    await expect(main.getByRole('heading', { name: 'Opening hours' })).toBeVisible();
  });

  test('has four service cards that point at sections of Services', async ({ page }) => {
    await page.goto('/');
    for (const { id, card } of services) {
      await expect(page.getByRole('main').getByRole('link', { name: card })).toHaveAttribute(
        'href',
        `/services/#${id}`,
      );
    }

    await page.goto('/services/');
    for (const { id } of services) {
      await expect(page.locator(`[id="${id}"]`)).toHaveCount(1);
    }
  });

  for (const javaScriptEnabled of [true, false]) {
    test.describe(javaScriptEnabled ? 'with JavaScript' : 'without JavaScript', () => {
      test.use({ javaScriptEnabled });

      test('shows the figures as text', async ({ page }) => {
        await page.goto('/');

        for (const figure of figures) {
          await expect(page.getByRole('main').getByText(figure, { exact: true })).toBeVisible();
        }
      });
    });
  }
});

test('services gives each service a price and a way to book', async ({ page }) => {
  await page.goto('/services/');

  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Services');
  for (const { id, price } of services) {
    const section = page.locator(`[id="${id}"]`);
    await expect(section.getByText(`From ${price} per visit`)).toBeVisible();
    await expect(section.getByRole('link', { name: /^Book / })).toHaveAttribute('href', '/contact/');
  }
});

test('about names the team and shows no pictures of people', async ({ page }) => {
  await page.goto('/about/');
  const main = page.getByRole('main');

  await expect(main.getByRole('heading', { level: 1 })).toHaveText('About Fixwell');
  for (const name of ['Marta Ilves', 'Deon Achterberg', 'Priya Vanterpool', 'Tomas Leclair-Nowak']) {
    await expect(main.getByRole('heading', { name, exact: true })).toBeVisible();
  }
  await expect(main.locator('img')).toHaveCount(0);
});

test('contact gives the phone, email, address and the hours the footer gives', async ({ page }) => {
  await page.goto('/contact/');
  const main = page.getByRole('main');

  await expect(main.getByRole('heading', { level: 1 })).toHaveText('Contact us');
  await expect(main.getByRole('link', { name: '555-0100' })).toHaveAttribute(
    'href',
    'tel:+15555550100',
  );
  await expect(main.getByRole('link', { name: 'hello@example.com' })).toHaveAttribute(
    'href',
    'mailto:hello@example.com',
  );
  await expect(main.getByText('14 Lantern Quay, Northbay')).toBeVisible();
  for (const area of [main, page.getByRole('contentinfo')]) {
    const list = area.getByRole('list').filter({ hasText: 'Closed on Sunday' });
    await expect(list.getByRole('listitem')).toHaveText(hours);
  }
});

test.describe('advice', () => {
  const intro = 'Seasonal tips on looking after your home.';

  test('introduces the posts, and other archives do not', async ({ page }) => {
    await page.goto('/advice/');
    const main = page.getByRole('main');
    await expect(main.getByRole('heading', { level: 1 })).toHaveText('Advice');
    await expect(main.getByText(intro)).toBeVisible();

    await page.goto('/category/uncategorized/');
    await expect(page.getByRole('main').getByRole('article')).not.toHaveCount(0);
    await expect(page.getByRole('main').getByText(intro)).toHaveCount(0);
  });

  test('has three cards with a title link, a date and an excerpt', async ({ page }) => {
    await page.goto('/advice/');
    const cards = page.getByRole('main').getByRole('article');

    await expect(cards).toHaveCount(3);
    for (const card of await cards.all()) {
      await expect(card.getByRole('heading').getByRole('link')).toBeVisible();
      await expect(card.locator('time')).toHaveText(/\d{4}/);
      await expect(card.getByRole('paragraph').last()).toHaveText(/\w+ \w+ \w+/);
    }
  });

  test('opens a post from anywhere on its card', async ({ page }) => {
    await page.goto('/advice/');
    const card = page.getByRole('main').getByRole('article').first();
    const href = await card.getByRole('link').getAttribute('href');
    const excerpt = card.getByRole('paragraph').last();
    await excerpt.scrollIntoViewIfNeeded();
    const box = await excerpt.boundingBox();

    // By coordinates: the title link covers the excerpt, which locator.click() refuses.
    await page.mouse.click((box?.x ?? 0) + 10, (box?.y ?? 0) + 10);

    await expect(page).toHaveURL(href ?? '');
  });

  test('outlines the focused card, which is large enough to tap', async ({ page }) => {
    await page.goto('/advice/');
    const links = page.getByRole('main').getByRole('article').getByRole('link');

    await links.nth(0).focus();
    await page.keyboard.press('Tab');
    await expect(links.nth(1)).toBeFocused();

    // The link's ::after is stretched over the card.
    const overlay = await links.nth(1).evaluate((element) => {
      const { outlineStyle, height } = getComputedStyle(element, '::after');
      return { outlineStyle, height: parseFloat(height) };
    });
    expect(overlay.outlineStyle).not.toBe('none');
    expect(overlay.height).toBeGreaterThanOrEqual(44);
  });
});

test('a post has a date and a way back to Advice', async ({ page }) => {
  await page.goto('/spring-plumbing-checks/');
  const main = page.getByRole('main');

  await expect(main.getByRole('heading', { level: 1 })).toHaveText(
    'Five plumbing checks to make each spring',
  );
  await expect(main.locator('time')).toHaveText(/\d{4}/);
  await main.getByRole('link', { name: 'Back to Advice' }).click();

  await expect(page).toHaveURL('/advice/');
});

test.describe('search', () => {
  test('finds the post and pages, describing a page by its summary', async ({ page }) => {
    await page.goto('/?s=plumbing');
    const results = page.getByRole('main').getByRole('article');

    await expect(
      results.getByRole('link', { name: 'Five plumbing checks to make each spring' }),
    ).toBeVisible();
    const servicesResult = results.filter({
      has: page.getByRole('link', { name: 'Services', exact: true }),
    });
    await expect(servicesResult.getByRole('paragraph')).toHaveText(
      'What we repair and clean, typical jobs and prices per visit.',
    );
  });

  test('offers a large enough way home', async ({ page }) => {
    await page.goto('/?s=plumbing');
    const link = page.getByRole('main').getByRole('link', { name: 'Go to the home page' });

    expect((await link.boundingBox())?.height).toBeGreaterThanOrEqual(44);
  });
});

test('a missing page says so and links home', async ({ page }) => {
  await page.goto('/no-such-page/');
  const main = page.getByRole('main');

  await expect(main.getByRole('heading', { level: 1 })).toHaveText('Page not found');
  await main.getByRole('link', { name: 'Go to the home page' }).click();

  await expect(page).toHaveURL('/');
});

test('the embedded view of a post has the notice and stays on its origin', async ({ page }) => {
  const requested: string[] = [];
  page.on('request', (request) => requested.push(request.url()));

  // A post: Elementor serves a page's embed address with the page template instead.
  await page.goto('/spring-plumbing-checks/embed/');
  await page.waitForLoadState('networkidle');

  await expect(page.getByRole('note', { name: 'Demo notice' })).toHaveText(
    'Fictional company, demo data',
  );
  await expect(page.locator('.wp-embed')).toBeVisible();
  const { origin } = new URL(page.url());
  const foreign = requested.filter(
    (url) => !url.startsWith('data:') && new URL(url).origin !== origin,
  );
  expect(foreign, `requests to other origins:\n${foreign.join('\n')}`).toEqual([]);
});
