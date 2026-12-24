# Fixwell website (WordPress)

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

Coming with the first slice: one command to start it and one to run all tests.

## Configuration

Settings come from environment variables. Copy `.env.example` to `.env` and fill it
in. No secret is stored in this repository.

## Licence

MIT
