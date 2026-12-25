=== Fixwell Connect ===
Contributors: ahurjui
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.1.0
License: MIT

Stores contact form inquiries and sends them to other systems as signed webhooks.

== Description ==

Fixwell is a fictional company. This is a working demo lab by Andrei Hurjui; all data is made up.

The plugin provides the `[fixwell_contact_form]` shortcode, private storage of inquiries, the signed
`inquiry.created` webhook with retries and a masked run log, REST routes under `fixwell/v1`, a
settings page and the `wp fixwell demo` commands. The receiver and the shared secret come from the
environment (`FIXWELL_WEBHOOK_URL`, `FIXWELL_WEBHOOK_SECRET`).

== Installation ==

Run `composer install --no-dev` in the plugin directory, then activate the plugin.
