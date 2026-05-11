=== Content Views Tracker ===
Contributors: acaballerop
Tags: views, counter, analytics, shortcode, post meta
Requires at least: 6.2
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Track and display WordPress content view counts with historical stats.

== Description ==

Content Views Tracker tracks views in post meta, stores daily history, and exposes the result through the `[content_views]` and `[post_views]` shortcodes.

What it does:

* Tracks views only for the selected content types.
* Prevents repeated counts from the same browser for a configurable number of minutes.
* Lets you decide whether logged-in users should count as views.
* Displays the counter with a shortcode.
* Lets you configure a default label, optional custom icon, and output order.
* Includes a chart in the admin area with daily evolution by post for each content type.

== Installation ==

1. Upload the `content-views-tracker` folder to the `/wp-content/plugins/` directory, or install the plugin through the WordPress admin.
2. Activate the plugin through the `Plugins` screen in WordPress.
3. Open `Settings > Content Views Tracker`.
4. Select the content types you want to track.
5. Configure the unique view window, label, icon, and display order.
6. Add the `[content_views]` shortcode to your content or templates where needed.

== Upgrade Notice ==

= 0.3.0 =

Rebrands the plugin as Content Views Tracker and adds historical admin charts by content type.

== Changelog ==

= 0.3.0 =

* Renamed the plugin to Content Views Tracker.
* Added a daily stats table for historical views.
* Added an admin chart with 30-day evolution by post and content type.
* Kept shortcode compatibility with `[post_views]`.
