# Fixwell website (WordPress)

[![CI](https://github.com/fixwell-demo/website/actions/workflows/ci.yml/badge.svg)](https://github.com/fixwell-demo/website/actions/workflows/ci.yml)

The public website and shop of the fictional Fixwell Home Services: WordPress, Elementor, a custom theme and plugin, WooCommerce.

Part of the **Fixwell demo lab** by Andrei Hurjui. Fixwell is a fictional company
and all data is made up.

## What is in here

- **WordPress** in Docker, reproducible from this repository
- **Elementor** pages built from exported templates, plus a custom Elementor widget
- A custom **theme** (child of Hello Elementor) and a custom **plugin** (`fixwell-connect`)
- **WooCommerce** shop with fictional products
- Forms and orders sent to other systems through signed webhooks and the REST API
- A documented **hardening** checklist, applied by script

## Demonstrated features

| Feature | Status |
|---|---|
| A complete WordPress site, reproducible from code | planned |
| Elementor pages from templates, and a custom Elementor widget | planned |
| Custom theme: child of Hello Elementor with template parts | planned |
| Custom plugin: settings, REST routes, WP-CLI command, tests | planned |
| WooCommerce shop with fictional products and test payments | planned |
| Forms and orders sent to other systems by signed webhook and REST | planned |
| Security hardening and maintenance checklist, applied by script | planned |

`showcase.yml` lists each feature with its live address, how to try it, and where
its source and tests are.

## Running it locally

**Requirements:** Docker with Compose, GNU Make, Node 22+, PHP 8.2+ with Composer, openssl.

Start it with `make up provision`, then open http://localhost:8080. `make up` creates
`.env` with random secrets if there is none, and starts WordPress and MariaDB. `make provision`
installs WordPress, the pinned theme and plugins, and seeds the fictional pages and posts.
Running `make provision` again creates nothing twice. Each run enforces the pinned versions,
the site address, and the admin password and email from `.env`; it moves published content
to the `fixwell-team` author, and it stops if there is an administrator other than the configured one.

Run every check with `make test`. It runs lint, the `.env` generator and showcase tests,
then starts the stack, provisions it, runs the provisioning test and the Playwright smoke tests.

| Target | What it does |
|---|---|
| `make down` | Stop the stack and keep the data |
| `make reset` | Delete all data, then start and provision again |
| `make wp cmd="plugin list"` | Run WP-CLI in the helper container |
| `make lint` | Check the PHP (PHPCS), the shell scripts (ShellCheck) and the Compose file |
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
| WordPress core | 7.2 | `provision/core.txt` |
| Hello Elementor (theme, parent of the active `fixwell` theme) | 3.5.2 | `provision/themes.txt` |
| Elementor (plugin, active) | 4.4.4 | `provision/plugins.txt` |
| WooCommerce (plugin, inactive) | 11.4.1 | `provision/plugins.txt` |

## Tests

| File | What it checks |
|---|---|
| `tests/make-env.test.sh` | `bin/make-env.sh` on a copy of the repo: file mode, secret length and uniqueness, defaults, and that a second run changes nothing |
| `tests/showcase.test.mjs` | `showcase.yml` against the hub's schema, the project name, unique skill slugs and that every path exists |
| `tests/provision.test.sh` | The running site: pinned themes and plugins, options, seeded content, menu, and that provisioning is idempotent and repairs a drifted plugin |
| `tests/e2e/smoke.spec.ts` | In a browser at desktop (1280 px) and phone (375 px) widths: pages load without horizontal scroll, the demo notice and `noindex` markers are present, and the menu navigates |

CI (`.github/workflows/ci.yml`) runs lint, these tests and the `composer audit` and
`npm audit` dependency checks on every pull request.

## Configuration

Settings come from environment variables. `make env` creates `.env` from `.env.example`
with random secrets. No secret is stored in this repository.

## Licence

MIT
