=== PixelKeep ===
Contributors: kirbratilla
Tags: images, optimization, compression, performance, media
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted image optimization with Imagick or GD. WebP and AVIF, backups and restore. No external APIs, no accounts, no limits.

== Description ==

PixelKeep compresses your Media Library on your own server. Your images never leave it.

* Compresses JPEG, PNG, GIF and WebP files, keeping transparency and animation.
* Backs up each original and restores it byte for byte.
* Works in the background, so uploads stay fast and bulk runs continue after you close the browser.
* Never replaces a file with a larger one, and always removes GPS location data.
* Creates WebP and AVIF copies and serves them through picture elements, with your original as the fallback.
* Includes presets, a before and after comparison, and WP-CLI commands.
* Searchable history with CSV export, a chart of real savings, maintenance tools and Site Health checks.
* Supports multisite with network defaults and per-site settings.
* Can use pngquant, oxipng, jpegoptim, cwebp and avifenc if your server has them.

== Installation ==

1. Upload the plugin and activate it.
2. Go to PixelKeep → Bulk Optimization and click Scan library.
3. Click Optimize pending images.

New uploads are optimized automatically. On Nginx, add the rule shown on the plugin's pages to fully block the backup folder.

== Privacy ==

PixelKeep does not contact any external server, does not track anything, and adds nothing to your public pages. All processing happens on your own server. To keep background work moving, the plugin's bundled Action Scheduler library sends requests to your own site.

== Source code and libraries ==

All PHP, JavaScript and CSS in this plugin is unminified source. To rebuild the package, run `composer install` and `bin/build.sh`.

PixelKeep bundles [Action Scheduler](https://actionscheduler.org/) (GPL-3.0-or-later).

== Frequently Asked Questions ==

= Does it create WebP and AVIF? =

Yes, once you turn them on under Settings → Modern formats. Your originals stay as they are, and browsers that support neither format load the original. A copy is only kept when it is smaller, so with Lossless WebP on, most photos get none. With it off, a PNG gets the smaller of a lossy and a lossless copy.

= What does my server need? =

PHP 8.2 or newer, WordPress 6.9 or newer, and the Imagick or GD extension. Imagick is preferred: GD cannot process animation or convert colors to sRGB.

= Can I undo it? =

Yes, while backups are on, which is the default. Use Restore on one image, on selected images in the Media Library, or on all images from the Bulk Optimization page.

= Does it run programs on my server? =

Only if you turn on Use local programs, which is off by default. It then starts pngquant, oxipng, jpegoptim, cwebp or avifenc if they are already installed. The plugin does not download or include any of them, and images stay on your server.

= Why was an image skipped? =

The Media Library shows the reason. Common ones are a file too large for the available memory, and an animated image on a server that only has GD. Skipped files are not changed at all.

== Screenshots ==

1. Overview: space saved, how much smaller the WebP copies are, and space saved per day.
2. Media Library: status, sizes, savings and formats for each image, with filters.
3. Details for one image: every size before and after, including its WebP copies.
4. Bulk Optimization: scan the library, optimize pending images or restore all originals.
5. Format Conversion: WebP and AVIF copies and how they are delivered.
6. Settings: presets, with every option explained and unsafe ones disabled with a reason.
7. History: search, filter and export every processed file.
8. Tools: rebuild records, verify backup checksums and find orphaned backups.

== Changelog ==

= 1.3.1 =
* Fixed: on WooCommerce products with variations, the product image did not change when a shopper picked one.

= 1.3.0 =
* The Overview now shows how much smaller your WebP and AVIF copies are, apart from the space saved on originals.
* PNG images get the smaller of a lossy and a lossless WebP copy. Existing PNG images are listed under Format Conversion, so you can convert them again.
* First-run steps on the Overview page, which you can hide.
* History shows which WebP copies are lossless.
* Image details open at the top, also for images with many sizes.

= 1.2.1 =
* New icon and admin menu icon.
* Updated screenshots.
* Tested with WordPress 7.2.

= 1.2.0 =
* WebP and AVIF delivery now covers images in themes, page builders and templates. Tested with Divi 5; builder editors are left alone.
* History search, filters and CSV export.
* Chart of space saved per day.
* New tools: rebuild records, verify backups, find orphaned backups.
* Site Health tests and debug information.
* Multisite network defaults with per-site settings.
* Optional local programs, off by default.
* Action Scheduler updated to 4.2.0. WordPress 6.9 or newer is now required.

= 1.1.0 =
* Added WebP and AVIF copies, picture delivery, optional server rules, and the Format Conversion page.
* Added `wp pixelkeep convert`.
* The backup warning now comes from a real test, and notices appear only where they are relevant.

= 1.0.0 =
* First release.
