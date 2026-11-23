=== RabbitLoader ===
Contributors: yoginetwork
Tags: performance, pagespeed, cache, optimization
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 4.0.3
License: GPLv2 or later

RabbitLoader WordPress connection and performance dashboard.

== Description ==

The v6 rebuild keeps the proven v5 connection flow and introduces the redesigned RabbitLoader WordPress admin UI.

Connected navigation:
* Dashboard
* Optimization
* Usage
* Settings
* Help

The dashboard continues to read the existing RabbitLoader report/overview data.

== Changelog ==

= 4.0.3 =
* Improve JavaScript injection reliability.
* Fix incomplete HTML handling during cache warmup.
* Prevent refresh after failed cache writes.
* Prevent cache-write exceptions from corrupting page responses.

= 4.0.1 =
* Remove the Optimization Profile / Rabbit Run / Bunny Hop block.
* Keep Optimization focused on the URL list.
* Tighten admin spacing, cards and tables using the proven legacy RabbitLoader visual proportions.
* Use the legacy RabbitLoader Manrope typography and #0076CE primary blue.

= 6.0.0 =
* Keep the working RabbitLoader popup connection and credential storage.
* Replace placeholder RL branding with RabbitLoader logo treatment.
* Move primary UI branding from green to RabbitLoader blue.
* Add five-tab connected admin shell.
* Keep ME Mode and Purge All Pages on Dashboard.
* Move optimized URLs to the Optimization tab.
* Add Rabbit Run / Bunny Hop optimization-profile UI.
* Show unlimited bandwidth as an all-plan benefit instead of a metered usage card.
* Add dedicated Usage page and 30-day trend layout.
* Add Page Rules and Connection sections under Settings.
* Rebuild Help from the existing RabbitLoader crash-course video set.
* Mark not-yet-wired runtime controls as non-destructive UI preview controls.

= 5.0.0 =
* Connect popup and proof flow.
* Persist api_token/domain/did.
* Render connected dashboard from live report/overview data.
