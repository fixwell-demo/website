# Fixwell website (WordPress)

[![CI](https://github.com/fixwell-demo/website/actions/workflows/ci.yml/badge.svg)](https://github.com/fixwell-demo/website/actions/workflows/ci.yml)

The public website and shop of the fictional Fixwell Home Services: WordPress, Elementor, a custom theme and plugin, WooCommerce.

Part of the **Fixwell demo lab** by Andrei Hurjui. Fixwell is a fictional company
and all data is made up.

## What is in here

When finished, the project contains:

- **WordPress** in Docker, reproducible from this repository
- **Elementor** pages built from exported templates, plus a custom Elementor widget
- A custom **theme** (child of Hello Elementor) and a custom **plugin** (`fixwell-connect`)
- **WooCommerce** shop with fictional products
- Forms and orders sent to other systems through signed webhooks and the REST API
- A documented **hardening** checklist, applied by script

Today the repository has WordPress with provisioning, the `fixwell` child theme, the
Elementor pages (Home, Services, About, Contact), the demo notice as a must-use plugin and the
`fixwell-connect` plugin with the contact form and its signed webhook. The custom widget, the shop,
the order webhook and the hardening checklist are not in the repository yet.

## Demonstrated features

| Feature | Status |
|---|---|
| A complete WordPress site, reproducible from code | [live](https://site.fixwelldemo.com/) |
| Elementor pages from templates, and a custom Elementor widget | planned |
| Custom theme: child of Hello Elementor with template parts | [live](https://site.fixwelldemo.com/advice/) |
| Custom plugin: settings, REST routes, WP-CLI command, tests | planned |
| WooCommerce shop with fictional products and test payments | planned |
| Forms and orders sent to other systems by signed webhook and REST | planned |
| Security hardening and maintenance checklist, applied by script | planned |

`showcase.yml` lists each feature with its live address, how to try it, and where
its source and tests are.

## Running it locally

**Requirements:** Docker with Compose, GNU Make, Node 22+, PHP 8.2+ with Composer, openssl.

Start it with `make up provision`, then open http://localhost:8080. `make up` creates
`.env` with random secrets if there is none (and appends to an older one what it lacks), installs the
plugin's Composer autoloader, and starts WordPress, MariaDB and the mock receiver. `make provision`
installs WordPress, the pinned parent theme and plugins, activates the `fixwell` theme and the
`fixwell-connect` plugin, seeds the fictional pages and posts and sends three fictional inquiries to
the mock receiver. Running `make provision` again creates and sends nothing twice. Each run enforces the
pinned core, plugin and parent theme versions, the site address, the admin password and email from `.env`,
the content author (`fixwell-team`), the menus, the page summaries and the Elementor kit settings.
It stops if there is an administrator other than the configured one. An Elementor page template is applied
when its file has changed; a page edited in the Elementor editor is left as it is until it is exported with
`make export-templates` or the site is reset with `make reset`.

Run every check with `make test`. It runs lint, the `.env` generator, showcase and event contract
tests, then starts the stack, runs the plugin's PHP tests, provisions the site, runs the provisioning
test and the browser tests.

| Target | What it does |
|---|---|
| `make env` | Create `.env` with random secrets (never overwrites) |
| `make up` | Start WordPress, the database and the mock receiver |
| `make provision` | Install and configure the site |
| `make down` | Stop the stack and keep the data |
| `make reset` | Delete all data, then start and provision again |
| `make wp cmd="plugin list"` | Run WP-CLI in the helper container |
| `make export-templates` | Write the Elementor pages back to `provision/elementor/templates/` |
| `make test-php` | Run the plugin's PHP tests (needs `make up`) |
| `make lint` | Check the PHP (PHPCS), the shell scripts (ShellCheck) and the Compose file |
| `make test` | Run all checks, including the provisioning and browser tests |
| `make deps` | Install the development tools (Composer, npm, Chromium for Playwright) |

`make help` lists every target.

**Admin login:** `make env` generates the admin password into `.env` on first run. The
admin user name is fixed as `fixwell-admin`. Neither is stored in the repository.

**Port:** set `WP_PORT` in `.env` (default `8080`, bound to `127.0.0.1`). Also set `WP_HOME`
to the same address, as provisioning and the smoke tests use it.

## What provisioning pins

| Component | Version | Pinned in |
|---|---|---|
| WordPress image | `wordpress:7.2.0-php8.3-apache` | `compose.yml` |
| WP-CLI image | `wordpress:cli-3.0.1-php8.3` | `compose.yml` |
| MariaDB image | `mariadb:11.8.10` | `compose.yml` |
| Node image (mock receiver) | `node:22.24.0-alpine3.25` | `compose.yml` |
| Composer image (plugin autoloader in the image) | `composer:2.11.4` | `deploy/Dockerfile` |
| WordPress core | 7.2 | `provision/core.txt` |
| Hello Elementor (theme, status `parent`) | 3.5.2 | `provision/themes.txt` |
| Elementor (plugin, status `active`) | 4.4.4 | `provision/plugins.txt` |
| WooCommerce (plugin, status `inactive`) | 11.4.1 | `provision/plugins.txt` |
| `fixwell` (child theme, in this repository) | 1.0.0 | `wp-content/themes/fixwell/style.css` |

## Theme

The `fixwell` child theme of Hello Elementor lives in `wp-content/themes/fixwell/`. It provides:

- a header with a menu that collapses on narrow screens, and a footer with the contact details and opening hours
- templates for the posts page, single posts, post cards, search results and the 404 page
- design tokens in `theme.json` (colours, the heading font, spacing)
- the heading font, Manrope, self-hosted in `assets/fonts/` with its SIL Open Font License in the same folder
- `fx-*` utility classes in `assets/css/theme.css`, used by the Elementor templates

The theme loads nothing from another host, and Elementor's Google Fonts output is turned off.

## Elementor pages

Home, Services, About and Contact are Elementor pages. Their templates are committed under
`provision/elementor/templates/` in Elementor's export format. The kit (colours, fonts and
container width) is in `provision/elementor/kit.json`. Provisioning applies both through
`provision/elementor/apply.php`. It writes a template only when its file has changed since the
last run, and it reads back what Elementor stored before recording the template as applied.
Only free Elementor widgets are used.

**Changing a page:**

1. Edit the page in the Elementor editor on the local site (http://localhost:8080).
2. Run `make export-templates`. It writes the template file of every Elementor page.
3. Commit the template files that changed.

**Adding a page:** add a row marked `elementor` to `provision/content/pages.tsv`, create the page with that
slug and build it in the editor, run `make export-templates`, update the page lists in
`tests/provision.test.sh`, then commit the new template (provisioning stops while an `elementor` row has
no template file).

A committed template file can also be imported into Elementor's template library with
Elementor's own importer, for example `wp elementor library import <file>`.

## Plugin

`wp-content/plugins/fixwell-connect/` is the site's own plugin. It provides:

- the contact form, `[fixwell_contact_form]`, on the Contact page: a plain HTML form that works
  without JavaScript, with a nonce, a honeypot, a minimum and maximum age and submission limits
  (5 an hour for one address, 200 a day for the site)
- private storage of inquiries, listed in wp-admin for administrators only
- an `inquiry.created` webhook (`contracts/inquiry.created.json`) signed with HMAC-SHA256, tried up
  to three times, each attempt recorded with personal values masked
- REST routes under `fixwell/v1`: `runs` (public, masked), `demo-receiver` (accepts signed events)
  and `inquiries` (administrators)
- a settings page, and `wp fixwell demo seed` / `wp fixwell demo reset --yes`

**Try the form locally:** after `make up provision`, open http://localhost:8080/contact/ and send it
with made-up details (wait a few seconds after the page loads: faster is treated as a bot). The
delivery appears at http://localhost:8080/wp-json/fixwell/v1/runs.

**Mock receiver:** `tests/mock-receiver/server.mjs` stands in for the system that receives the events.
It checks the signature and the timestamp and keeps the last accepted events in memory, at
http://127.0.0.1:8081/received (port: `MOCK_RECEIVER_PORT`). Its log, one line per request without
the body, is `docker compose logs mock-receiver`. In the development stack WordPress cannot call
itself, so its scheduler does not run: a retry that is due (a minute after the first attempt) is
made with `make wp cmd="fixwell deliver"`.

The receiver and the secret come from `FIXWELL_WEBHOOK_URL` and `FIXWELL_WEBHOOK_SECRET`; without a
secret nothing is sent and the run says so. The plugin's PHP tests run with `make test-php`: unit
tests, and integration tests on the WordPress test library in a database of their own.

## Deployment

The `main` branch is deployed to `https://site.fixwelldemo.com` as an immutable image: the code is
read-only on the server and a new version is a new image. [docs/deploy.md](docs/deploy.md) describes
how it works, the server's variables and the first deploy. `make test-image` tests the production
image locally.

## Tests

| File | What it checks |
|---|---|
| `tests/make-env.test.sh` | `bin/make-env.sh` on a copy of the repo: file mode, secret length and uniqueness, defaults, that an older file gets only what it lacks, and that a second run changes nothing |
| `tests/showcase.test.mjs` | `showcase.yml` against the hub's schema, the project name, unique skill slugs and that every path exists |
| `wp-content/plugins/fixwell-connect/tests/unit/` | The plugin's logic without WordPress: signing, event building, validation, masking, rate limiting, configuration |
| `wp-content/plugins/fixwell-connect/tests/integration/` | The plugin on the WordPress test library: form, storage, delivery and retries, REST routes, settings page, WP-CLI commands, uninstall |
| `tests/contracts.test.mjs` | The event schemas, and that the events the plugin builds match them |
| `tests/provision.test.sh` | The running site: pinned versions, options, the admin account, seeded content, menus, the Elementor pages and the kit colours. It is also run against a damaged site (drifted versions, address, password, author, menu, page summaries, Elementor page templates, a deleted template hash, a stray administrator), and checks that a second provisioning run repairs each one and changes nothing. Failure cases must stop provisioning: an invalid template, an unknown widget and a missing template file. The plugin is active, the seeded inquiries reached the mock receiver signed, the public runs show nothing unmasked and the Contact page holds the form |
| `tests/e2e/smoke.spec.ts` | In a browser at desktop (1280 px) and phone (375 px) widths, as are the three files below: the site is up, shows the demo notice (the embedded view too), asks not to be indexed (`noindex` meta tag and `X-Robots-Tag` header) and its menu navigates |
| `tests/e2e/site.spec.ts` | On every page, a post, search results and a missing page: status, one heading and main landmark, named navigation, demo notice, no horizontal scroll, no request to another origin, and an accessibility scan (axe, WCAG 2.1 A and AA), on the phone also with the menu open |
| `tests/e2e/navigation.spec.ts` | The header and footer menus by mouse, keyboard and touch: order, current and highlighted items, the phone toggle (also without scripts or when the script fails to load), the skip link, focus indicators and hover |
| `tests/e2e/pages.spec.ts` | What each page says and links to: home, services and prices, team, contact details and opening hours, post cards, a post, search summaries, the missing page, and that the embedded view of a post stays on its own origin |
| `tests/e2e/contact-form.spec.ts` | The contact form: labels and markers, errors and keyboard use, HTML shown back as text, a signed delivery, a too-fast submission, a retry. Tests with `@writes` in their title send inquiries; `--grep-invert @writes` leaves them out |
| `tests/deploy.test.sh` | The production image: `deploy/compose.yml` against the server's rules, what a visitor cannot reach, non-root and read-only containers, pinned versions, concurrent traffic, the repair of a broken installation, a restart, the nightly reset and a failing step in it, a missing or empty `.env`, an interrupted database initialisation, the https settings, no secret in any log, the plugin (without development packages, seeded runs, a form submission, a start without the webhook secret, the visitor's address behind the proxy) and the browser tests against the image |

CI (`.github/workflows/ci.yml`) runs lint, these tests, the `composer audit` and `npm audit`
dependency checks, and builds and tests the production image on every pull request. On `main` it
also pushes the image and deploys it, once deploys are enabled.

## Configuration

Settings come from environment variables. `make env` creates `.env` from `.env.example`
with random secrets. No secret is stored in this repository.

## Licence

MIT
