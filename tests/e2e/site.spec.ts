import AxeBuilder from '@axe-core/playwright';
import { expect, type Page, test } from '@playwright/test';

const views = [
  { path: '/', status: 200 },
  { path: '/services/', status: 200 },
  { path: '/about/', status: 200 },
  { path: '/contact/', status: 200 },
  { path: '/advice/', status: 200 },
  { path: '/spring-plumbing-checks/', status: 200 },
  { path: '/no-such-page/', status: 404 },
  { path: '/?s=plumbing', status: 200 },
];

async function expectNoViolations(page: Page, state: string) {
  // Colours cross-fade for a moment after a click (the parent theme puts a transition on every
  // button); a scan in the middle of that reads a contrast no visitor is left with.
  await page.evaluate(() => Promise.all(document.getAnimations().map((animation) => animation.finished)));

  const { violations } = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
    .analyze();
  const report = violations.map(({ id, impact, help, nodes }) => {
    const targets = nodes.slice(0, 5).map((node) => `  ${node.target.join(' ')}`);
    return [`${id} (${impact}): ${help}`, ...targets].join('\n');
  });

  expect(report, `${state}\n${report.join('\n')}`).toEqual([]);
}

for (const { path, status } of views) {
  test.describe(path, () => {
    test('has its status, landmarks and demo notice, and no horizontal scroll', async ({
      page,
    }) => {
      const response = await page.goto(path);

      expect(response?.status()).toBe(status);
      await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
      await expect(page.getByRole('main')).toHaveCount(1);
      await expect(page.getByRole('banner')).toHaveCount(1);
      await expect(page.getByRole('contentinfo')).toHaveCount(1);
      // The main menu is collapsed on a phone, hence includeHidden.
      const landmarks = { includeHidden: true };
      await expect(page.getByRole('navigation', landmarks)).toHaveCount(2);
      for (const name of ['Main menu', 'Footer menu']) {
        await expect(page.getByRole('navigation', { ...landmarks, name })).toHaveCount(1);
      }
      const notice = page.getByRole('note', { name: 'Demo notice' });
      await expect(notice).toBeVisible();
      await expect(notice).toHaveText('Fictional company, demo data');
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow).toBeLessThanOrEqual(0);
    });

    test('requests nothing from another origin', async ({ page }) => {
      const requested: string[] = [];
      page.on('request', (request) => requested.push(request.url()));

      await page.goto(path);
      await page.waitForLoadState('networkidle');

      const { origin } = new URL(page.url());
      const foreign = requested.filter((url) => {
        const target = new URL(url);
        return !['data:', 'blob:'].includes(target.protocol) && target.origin !== origin;
      });
      expect(foreign, `requests to other origins:\n${foreign.join('\n')}`).toEqual([]);
    });

    test('has no accessibility violations', async ({ page, isMobile }) => {
      await page.goto(path);
      await expectNoViolations(page, 'as loaded');

      if (isMobile) {
        const toggle = page.getByRole('button', { name: 'Menu', exact: true });
        await toggle.click();
        await expect(toggle).toHaveAttribute('aria-expanded', 'true');
        await expectNoViolations(page, 'with the menu open');
      }
    });
  });
}
