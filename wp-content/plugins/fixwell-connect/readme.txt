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

This version holds the plugin's core: validation of a submission, the `inquiry.created` event,
its HMAC-SHA256 signature, masking of personal values and submission limits. It adds nothing to a
site yet.

== Installation ==

Run `composer install --no-dev` in the plugin directory, then activate the plugin.
