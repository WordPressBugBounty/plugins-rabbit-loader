=== RabbitLoader - WordPress Speed & Performance Optimization ===
Contributors: yoginetwork
Tags: image cdn, lazy load, webp, pagespeed, core web vitals
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 5.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Speed up WordPress with an image CDN, automatic WebP and AVIF delivery, lazy loading, font optimization and PageSpeed Insights reports.

== Description ==

RabbitLoader helps improve WordPress website performance by optimizing image delivery, reducing unnecessary resource loading and improving the visitor experience.

RabbitLoader connects your WordPress website to its cloud optimization platform, allowing you to manage website performance and monitor optimization through a centralized dashboard.

= Image CDN and Optimization =

* Deliver images through the RabbitLoader CDN.
* Automatic WebP and AVIF image delivery.
* Synchronize WordPress media library images.
* Reduce image transfer sizes through modern image formats.
* Deliver images from CDN locations closer to your visitors.

= Lazy Loading =

* Lazy-load images below the fold.
* Reduce unnecessary initial resource loading.
* Improve initial page rendering.

= Google Fonts Optimization =

* Optimize Google Fonts loading with font-display swap.
* Keep text visible while fonts are loading.

= PageSpeed Insights and Core Web Vitals =

* Monitor website performance.
* View PageSpeed Insights comparisons.
* Synchronize and monitor individual website pages.
* Identify opportunities for further performance improvements.

= Centralized Dashboard =

* Monitor image optimization and synchronization.
* View account and plan usage.
* Manage website connection settings.
* Access the RabbitLoader cloud dashboard.

Learn more at https://rabbitloader.com/

== Installation ==

1. Install RabbitLoader from the WordPress plugin directory.
2. Activate the plugin.
3. Open RabbitLoader from the WordPress administration menu.
4. Sign in to your RabbitLoader account or create a new account.
5. Connect your website and complete the setup.

Existing RabbitLoader users can upgrade while retaining their existing account connection.

== Frequently Asked Questions ==

= Do I need a RabbitLoader account? =

Yes. RabbitLoader connects your website to its cloud-based optimization and CDN services.

= Does RabbitLoader support WebP and AVIF? =

Yes. RabbitLoader supports automatic delivery of images in modern image formats.

= Does RabbitLoader include page caching? =

Version 5.0.0 focuses on image CDN delivery, lazy loading, font optimization and performance monitoring. The previous RabbitLoader page caching engine is no longer included.

= Will I lose my existing RabbitLoader connection after updating? =

Version 5.0.0 includes migration functionality designed to retain existing website connections.

= Where can I manage my website? =

You can manage your website through the WordPress plugin or the RabbitLoader dashboard at https://dashboard.rabbitloader.com/.

= Are all optimization controls currently available? =

Some controls, including Public/Pause, page-level optimization switches and purge controls, are currently interface previews and are not yet operational.

== External Services ==

RabbitLoader connects to its cloud services to provide image synchronization, CDN delivery, account management and performance reporting.

PageSpeed Insights comparisons use Google's PageSpeed Insights service.

== Changelog ==

= 5.0.2 =
* Improved JavaScript combination, async and delay optimization.
* Improved JavaScript dependency handling.
* Improved critical CSS and asynchronous CSS delivery.
* Improved automatic optimization scheduling and compatibility.

= 5.0.1 =
* Connections from older plugin versions are renewed automatically. No reconnect needed.
* Sites asked to reconnect by 5.0.0 resume syncing after the update.
* The homepage is always optimized, on every plan.
* Pageview counting no longer depends on page caching.

= 5.0.0 =
* Rebuilt RabbitLoader WordPress plugin.
* Introduced the new image CDN with automatic WebP and AVIF delivery.
* Added image lazy loading and Google Fonts optimization.
* Redesigned Overview, Pages and Settings interfaces.
* Added aggregate image reporting and plan usage information.
* Added independent page synchronization.
* Added PageSpeed Insights performance comparisons.
* Updated dashboard integration.
* Added migration functionality for existing website connections.
* Removed the legacy page caching and optimization engine.

= 4.0.3 =
* Improved JavaScript injection reliability.
* Fixed incomplete HTML handling during cache warmup.
* Prevented refresh after failed cache writes.
* Prevented cache-write exceptions from corrupting page responses.

= 4.0.1 =
* Improved the WordPress administration interface.
* Simplified the optimization interface.
* Improved dashboard navigation and layout.

== Upgrade Notice ==

= 5.0.1 =
Renews connections from older versions automatically. Recommended for all sites.

= 5.0.0 =
Major plugin rebuild introducing image CDN, modern image formats, lazy loading, font optimization and performance reporting. The previous page caching engine has been removed. Existing account connections are designed to be retained during migration.