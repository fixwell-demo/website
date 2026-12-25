import AxeBuilder from '@axe-core/playwright';
import { type APIRequestContext, expect, type Page, test } from '@playwright/test';
import Ajv2020 from 'ajv/dist/2020';
import addFormats from 'ajv-formats';
import { execFileSync } from 'node:child_process';
import { randomInt } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

// Tests with @writes in their title send inquiries; leave them out with --grep-invert @writes.
// MOCK_RECEIVER_URL is set for the development stack (see the Makefile). Without it the delivery
// is checked through the public runs address, as for the production image.
const mock = process.env.MOCK_RECEIVER_URL;
const root = resolve(__dirname, '../..');

const sent = 'Thank you. Your request has been received.';

const required = ['Name', 'E-mail', 'Service', 'How can we help?', 'I agree'];
const optional = ['Phone', 'Preferred date', 'Postcode'];

type Run = { input: string; output: string; result: string };
type Received = {
  headers: Record<string, string>;
  event: { id: string; data: { message: string } };
};

// What tells this inquiry from the others, also after masking: the end of the phone number and
// the length of the message are all of them that the runs show.
function inquiry() {
  const digits = String(randomInt(100)).padStart(2, '0');
  const length = randomInt(100, 1900);
  const message = `Browser test ${randomInt(1e9)}: the tap drips. `.padEnd(length, 'x');

  return {
    message,
    phone: `555-01${digits}`,
    isIn: (run: Run) =>
      run.input.includes(`phone=***${digits} `) &&
      run.input.includes(`message="${length} characters"`),
  };
}

async function runsOf(request: APIRequestContext, matches: (run: Run) => boolean) {
  const response = await request.get('/wp-json/fixwell/v1/runs');
  expect(response.status()).toBe(200);
  const { runs } = (await response.json()) as { runs: Run[] };
  return runs.filter(matches);
}

async function received(request: APIRequestContext, message: string) {
  const response = await request.get(`${mock}/received`);
  const all = (await response.json()) as { events: Received[]; refused: Received[] };
  const mine = (entry: Received) => entry.event.data.message === message;
  return { events: all.events.filter(mine), refused: all.refused.filter(mine) };
}

async function fillAndSend(page: Page, { message, phone }: { message: string; phone: string }) {
  await page.goto('/contact/');
  const form = page.locator('form.fx-form');
  await form.getByLabel('Name').fill('Ines D.');
  await form.getByLabel('E-mail').fill('ines@example.com');
  await form.getByLabel('Phone').fill(phone);
  await form.getByLabel('Service').selectOption('plumbing');
  await form.getByLabel('How can we help?').fill(message);
  await form.getByLabel('I agree').check();
  // A person needs time to fill a form: what arrives within 3 seconds is taken for a bot.
  await page.waitForTimeout(3100);
  await form.getByRole('button', { name: 'Send request' }).click();
  await expect(page.getByRole('status').filter({ hasText: sent })).toBeVisible();
}

test.describe('contact form', () => {
  test('labels every control, marks what is required and says it is a demo', async ({ page }) => {
    await page.goto('/contact/');
    const form = page.locator('form.fx-form');

    await expect(page.getByRole('heading', { level: 2, name: 'Request a visit' })).toBeVisible();
    for (const label of [...required, ...optional]) {
      await expect(form.getByLabel(label)).toBeVisible();
    }
    for (const [labels, marker] of [
      [required, '(required)'],
      [optional, '(optional)'],
    ] as const) {
      for (const label of labels) {
        await expect(form.locator('label', { hasText: label })).toContainText(marker);
      }
    }
    const unlabelled = await form.evaluate((element: HTMLFormElement) =>
      Array.from(element.elements)
        .filter((control) => !['hidden', 'submit'].includes((control as HTMLInputElement).type))
        .filter((control) => (control as HTMLInputElement).labels?.length !== 1)
        .map((control) => control.getAttribute('name')),
    );
    expect(unlabelled).toEqual([]);
    await expect(form.getByRole('button', { name: 'Send request' })).toBeVisible();
    await expect(form).toContainText('This is a demo site. Please do not enter real personal data.');
  });

  test('an empty submission says what is missing, field by field @writes', async ({ page }) => {
    await page.goto('/contact/');
    const form = page.locator('form.fx-form');
    // The browser's own check would stop it here; the server's is the one under test.
    await form.evaluate((element: HTMLFormElement) => (element.noValidate = true));
    await page.waitForTimeout(3100);
    await form.getByRole('button', { name: 'Send request' }).click();

    const summary = page.getByRole('alert').filter({ hasText: 'Your request was not sent.' });
    await expect(summary).toBeVisible();
    await expect(summary.getByRole('link')).toHaveCount(required.length);
    for (const field of ['name', 'email', 'service', 'message', 'consent']) {
      const control = page.locator(`#fixwell-${field}`);
      await expect(control).toHaveAttribute('aria-invalid', 'true');
      await expect(control).toHaveAccessibleDescription(/required/);
      await expect(page.locator(`#fixwell-${field}-error`)).toBeVisible();
    }

    const { violations } = await new AxeBuilder({ page })
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
      .analyze();
    expect(violations.map(({ id, help }) => `${id}: ${help}`)).toEqual([]);

    // The address ends in the form's fragment, so the keyboard carries on at the summary.
    await page.keyboard.press('Tab');
    const first = summary.getByRole('link').first();
    await expect(first).toBeFocused();
    await expect(first).toBeInViewport();
    await page.keyboard.press('Enter');
    await expect(page.locator('#fixwell-name')).toBeFocused();
  });

  test('shows submitted HTML back as text @writes', async ({ page }) => {
    const dialogs: string[] = [];
    page.on('dialog', (dialog) => {
      dialogs.push(dialog.message());
      void dialog.dismiss();
    });
    const values = {
      name: '"><script>alert(1)</script>',
      email: '<b>not an address</b>',
      phone: '"><img src=x onerror=alert(2)>',
      postcode: "'><b>NB</b>",
      message: '</textarea><img src=x onerror=alert(3)> [fixwell_contact_form]',
    };
    const injected = { ...values, service: '<b>roofing</b>', preferred_date: '<b>soon</b>' };

    await page.goto('/contact/');
    const form = page.locator('form.fx-form');
    await form.evaluate((element: HTMLFormElement, fields) => {
      element.noValidate = true;
      for (const [name, value] of Object.entries(fields)) {
        const control = element.elements.namedItem(name) as HTMLInputElement;
        if (control instanceof HTMLSelectElement) control.add(new Option(value, value));
        // A date or e-mail field would not take the text.
        else if (control instanceof HTMLInputElement) control.type = 'text';
        control.value = value;
      }
    }, injected);
    await page.waitForTimeout(3100);
    await form.getByRole('button', { name: 'Send request' }).click();

    await expect(page.getByRole('alert')).toBeVisible();
    for (const [name, value] of Object.entries(values)) {
      await expect(page.locator(`#fixwell-${name}`)).toHaveValue(value);
    }
    await expect(page.locator('form.fx-form')).toHaveCount(1);
    await expect(page.locator('.fx-form-wrap').locator('img, b, script')).toHaveCount(0);
    expect(dialogs).toEqual([]);
  });

  test('a request is stored and delivered, signed @writes', async ({ page, request }) => {
    const mine = inquiry();

    await fillAndSend(page, mine);

    if (mock) {
      const { events } = await received(request, mine.message);
      expect(events).toHaveLength(1);
      const [{ headers, event }] = events;

      const schema = readFileSync(resolve(root, 'contracts/inquiry.created.json'), 'utf8');
      // Union types such as ["string", "null"] are used by the contract.
      const ajv = new Ajv2020({ allErrors: true, allowUnionTypes: true });
      addFormats(ajv);
      const validate = ajv.compile(JSON.parse(schema));
      expect(validate(event), JSON.stringify(validate.errors)).toBe(true);
      expect(headers['x-fixwell-signature']).toMatch(/^sha256=[0-9a-f]{64}$/);
      expect(headers['x-fixwell-timestamp']).toMatch(/^\d+$/);
      expect(headers['x-fixwell-delivery']).toMatch(/^[0-9a-f-]{36}$/);
    } else {
      const runs = await runsOf(request, mine.isIn);
      expect(runs.map((run) => run.result)).toEqual(['ok']);
    }
  });

  test('a submission faster than a person looks sent and goes nowhere @writes', async ({
    request,
  }) => {
    const mine = inquiry();
    const html = await (await request.get('/contact/')).text();
    const hidden = (name: string) =>
      html.match(new RegExp(`name="${name}" value="([^"]*)"`))?.[1] ?? '';
    const action = html.match(/<form class="fx-form" method="post" action="([^"]+)"/)?.[1] ?? '';

    const response = await request.post(new URL(action).pathname, {
      maxRedirects: 0,
      form: {
        action: hidden('action'),
        fixwell_nonce: hidden('fixwell_nonce'),
        fixwell_rendered: hidden('fixwell_rendered'),
        page_url: hidden('page_url'),
        fixwell_website: '',
        name: 'Ines D.',
        email: 'ines@example.com',
        phone: mine.phone,
        service: 'plumbing',
        message: mine.message,
        consent: 'yes',
      },
    });

    expect(response.status()).toBe(303);
    expect(response.headers().location).toContain('fixwell_inquiry=sent');
    // Delivery happens before the answer, so there is nothing to wait for.
    expect(await runsOf(request, mine.isIn)).toEqual([]);
    if (mock) {
      expect(await received(request, mine.message)).toEqual({ events: [], refused: [] });
    }
  });

  test('a failed delivery is tried again with the same event @writes', async ({
    page,
    request,
  }) => {
    test.skip(!mock, 'Needs the mock receiver of the development stack.');
    const mine = inquiry();
    await request.post(`${mock}/mode`, { data: { fail: 1, match: mine.message } });

    await fillAndSend(page, mine);

    const first = await received(request, mine.message);
    expect(first.events).toEqual([]);
    expect(first.refused).toHaveLength(1);
    expect((await runsOf(request, mine.isIn)).map((run) => run.result)).toEqual(['error']);

    // The retry is due in a minute; WP-CLI runs it now.
    try {
      execFileSync(
        'docker',
        [
          ...['compose', 'run', '--rm', '-T', '--no-deps', 'wpcli'],
          ...['wp', 'cron', 'event', 'run', 'fixwell_connect_retry'],
        ],
        { cwd: root, stdio: 'pipe' },
      );
    } catch {
      // The same test in the other browser project may have run it already.
    }

    await expect
      .poll(async () => (await received(request, mine.message)).events.map((e) => e.event.id), {
        timeout: 20_000,
      })
      .toEqual([first.refused[0].event.id]);
    // Newest first: the failed attempt, then the second one. Both browser projects may run the
    // waiting retry at the same moment, which sends it twice; the receiver still keeps one event.
    await expect
      .poll(async () => {
        const runs = await runsOf(request, mine.isIn);
        return runs.map((run) => `${run.input.match(/attempt \d\/3/)?.[0]} ${run.result}`);
      })
      .toEqual(expect.arrayContaining(['attempt 2/3 ok', 'attempt 1/3 error']));
  });
});
