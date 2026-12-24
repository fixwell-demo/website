import { expect, type Locator, type Page, test } from '@playwright/test';

const items = [
  { name: 'Home', path: '/' },
  { name: 'Services', path: '/services/' },
  { name: 'About', path: '/about/' },
  { name: 'Advice', path: '/advice/' },
  { name: 'Contact', path: '/contact/' },
];
const names = items.map(({ name }) => name);

const mainMenu = (page: Page) => page.getByRole('navigation', { name: 'Main menu' });
const footerMenu = (page: Page) => page.getByRole('navigation', { name: 'Footer menu' });
const menuToggle = (page: Page) => page.getByRole('button', { name: 'Menu', exact: true });

/** What sets the highlighted menu item apart from the others. */
function itemStyle(link: Locator) {
  return link.evaluate((element) => {
    const style = getComputedStyle(element);
    return [style.backgroundColor, style.borderTopColor, style.color, style.textDecorationLine].join(
      ' | ',
    );
  });
}

async function mainMenuStyles(page: Page, isMobile: boolean) {
  if (isMobile) {
    await menuToggle(page).click();
  }
  const links = mainMenu(page).getByRole('link');
  await expect(links).toHaveText(names);
  return Promise.all((await links.all()).map(itemStyle));
}

async function expectFocusIndicator(focused: Locator) {
  await expect(focused).toBeFocused();
  const indicator = await focused.evaluate((element) => {
    const { outlineStyle, outlineWidth, boxShadow } = getComputedStyle(element);
    return (outlineStyle !== 'none' && parseFloat(outlineWidth) > 0) || boxShadow !== 'none';
  });
  expect(indicator).toBe(true);
}

test.describe('desktop menu', () => {
  test.skip(({ isMobile }) => isMobile, 'the menu is collapsed on a phone');

  test('lists the pages in order', async ({ page }) => {
    await page.goto('/');

    await expect(mainMenu(page).getByRole('link')).toHaveText(names);
  });

  for (const { name, path } of items) {
    test(`leads to ${name} and marks it as current`, async ({ page }) => {
      await page.goto('/no-such-page/');

      await mainMenu(page).getByRole('link', { name, exact: true }).click();

      await expect(page).toHaveURL(path);
      await expect(mainMenu(page).locator('[aria-current="page"]')).toHaveText(name);
    });
  }

  test('has a phone link beside it', async ({ page }) => {
    await page.goto('/');

    await expect(page.getByRole('banner').getByRole('link', { name: '555-0100' })).toHaveAttribute(
      'href',
      'tel:+15555550100',
    );
  });

  test('has a logo, named after the site, that links home', async ({ page }) => {
    await page.goto('/about/');

    await page.getByRole('banner').getByRole('link', { name: 'Fixwell Home Services' }).click();

    await expect(page).toHaveURL('/');
  });
});

test.describe('phone menu', () => {
  test.skip(({ isMobile }) => !isMobile, 'only a phone collapses the menu');

  test('has a toggle that controls the menu', async ({ page }) => {
    await page.goto('/');
    const toggle = menuToggle(page);

    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(toggle).toHaveAttribute('aria-controls', /\S/);
    const controlled = await toggle.getAttribute('aria-controls');
    await expect(page.locator(`[id="${controlled}"]`)).toHaveCount(1);
    await expect(mainMenu(page)).toBeHidden();
  });

  test('opens on a click and closes on Escape, returning focus', async ({ page }) => {
    await page.goto('/');
    const toggle = menuToggle(page);

    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(mainMenu(page).getByRole('link')).toHaveText(names);
    await page.keyboard.press('Tab');
    await expect(mainMenu(page).getByRole('link').first()).toBeFocused();
    await page.keyboard.press('Escape');

    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(toggle).toBeFocused();
    await expect(mainMenu(page)).toBeHidden();
  });

  test('navigates from an open menu', async ({ page }) => {
    await page.goto('/');
    await menuToggle(page).click();

    await mainMenu(page).getByRole('link', { name: 'About', exact: true }).click();

    await expect(page).toHaveURL('/about/');
  });

  test.describe('without JavaScript', () => {
    test.use({ javaScriptEnabled: false });

    test('is open and has no toggle', async ({ page }) => {
      await page.goto('/');

      await expect(mainMenu(page).getByRole('link', { name: 'Services' })).toBeVisible();
      await expect(menuToggle(page)).toBeHidden();
    });
  });

  test('is open and has no toggle when its script fails to load', async ({ page }) => {
    await page.route('**/assets/js/navigation.js*', (route) => route.abort());
    await page.goto('/');

    await expect(mainMenu(page).getByRole('link', { name: 'Services' })).toBeVisible();
    await expect(menuToggle(page)).toBeHidden();
  });
});

test.describe('keyboard', () => {
  test('the first stop is a visible skip link that leads into the content', async ({ page }) => {
    await page.goto('/');
    const skip = page.getByRole('link', { name: 'Skip to content' });

    await page.keyboard.press('Tab');
    await expect(skip).toBeFocused();
    await expect(skip).toBeInViewport({ ratio: 1 });
    // Clipped to a pixel until focused.
    expect((await skip.boundingBox())?.height).toBeGreaterThan(20);
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');

    await expect(page.getByRole('main').getByRole('link').first()).toBeFocused();
  });

  test('every control in the header shows where the focus is', async ({ page, isMobile }) => {
    await page.goto('/');
    if (isMobile) {
      await menuToggle(page).click();
    }
    const controls = page.getByRole('banner').locator('a[href], button').filter({ visible: true });
    // Logo, five menu links and the phone link, plus the toggle on a phone.
    await expect(controls).toHaveCount(isMobile ? 8 : 7);

    // Start from the skip link, so that every control is reached by keyboard.
    await page.getByRole('link', { name: 'Skip to content' }).focus();
    for (const control of await controls.all()) {
      await page.keyboard.press('Tab');
      await expectFocusIndicator(control);
    }
  });

  test('a link in the dark footer shows where the focus is', async ({ page }) => {
    await page.goto('/');
    const links = footerMenu(page).getByRole('link');

    await links.nth(0).focus();
    await page.keyboard.press('Tab');

    await expectFocusIndicator(links.nth(1));
  });
});

test.describe('highlighted item', () => {
  for (const path of ['/no-such-page/', '/?s=plumbing']) {
    test(`is none on ${path}`, async ({ page, isMobile }) => {
      await page.goto(path);

      await expect(page.locator('[aria-current]')).toHaveCount(0);
      const styles = await mainMenuStyles(page, isMobile);
      expect(new Set(styles).size).toBe(1);
    });
  }

  for (const path of ['/spring-plumbing-checks/', '/category/uncategorized/']) {
    test(`is Advice on ${path}`, async ({ page, isMobile }) => {
      await page.goto(path);

      const styles = await mainMenuStyles(page, isMobile);
      const advice = names.indexOf('Advice');
      const others = styles.filter((_, index) => index !== advice);
      expect(new Set(others).size).toBe(1);
      expect(others).not.toContain(styles[advice]);
    });
  }
});

test.describe('footer menu', () => {
  test('has the same links as the main menu', async ({ page }) => {
    await page.goto('/');
    const links = footerMenu(page).getByRole('link');

    await expect(links).toHaveText(names);
    for (const [index, { path }] of items.entries()) {
      const href = await links.nth(index).getAttribute('href');
      expect(new URL(href ?? '', page.url()).pathname).toBe(path);
    }
  });

  test('changes a link colour on hover', async ({ page }) => {
    await page.goto('/');
    const link = footerMenu(page).getByRole('link', { name: 'Services' });
    const resting = await link.evaluate((element) => getComputedStyle(element).color);

    await link.hover();

    await expect(link).not.toHaveCSS('color', resting);
  });
});
