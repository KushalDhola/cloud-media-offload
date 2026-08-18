=== Cloud Media Offload ===
Contributors: kushaldhola
Tags: cloud storage, media offload, cdn, s3, cloudflare r2
Requires at least: 5.8
Tested up to: 7.0
Stable tag: 1.0.0
Requires PHP: 7.4
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Offload WordPress media to cloud storage (R2, S3, DigitalOcean, B2, Wasabi, Bunny, Linode). Serve via CDN, save disk space.

== Description ==

**Cloud Media Offload** automatically uploads your WordPress media library to your preferred cloud storage provider and rewrites URLs to serve files from your CDN. This saves server disk space, improves page load speeds, and provides reliable media delivery worldwide.

= Supported Providers =

* **Cloudflare R2** — Zero egress fees, global edge network
* **Amazon S3** — Industry standard, global regions
* **DigitalOcean Spaces** — Simple, built-in CDN, flat pricing
* **Backblaze B2** — Ultra-cheap storage, free egress via Cloudflare
* **Wasabi** — Hot storage, zero egress fees
* **Bunny.net Storage** — Blazing fast CDN, low cost
* **Linode Object Storage** — Akamai-backed, global clusters

= Key Features =

* **Auto-offload on upload** — Media files and all thumbnail sizes are uploaded to cloud storage automatically.
* **CDN URL rewriting** — All media URLs (including `srcset` for responsive images) are rewritten to point to your CDN or public storage URL.
* **Bulk offload** — Push your entire existing media library to the cloud with one click. Live progress tracking included.
* **Bulk restore** — Download all media back to your server and remove from cloud storage if you need to switch.
* **Smart cleanup** — Optional orphan cleanup for product images with a configurable grace period. If re-used, they're rescued automatically.
* **Unattached media scanner** — Find and delete images not used by any post, product, page, or vendor profile.
* **Local storage removal** — Optionally delete local copies after offloading to free up server disk space.
* **Lightweight** — No AWS SDK dependency. Uses a built-in AWS Signature V4 signer with the WordPress HTTP API.
* **WooCommerce aware** — Tracks product featured images and gallery images for smart cleanup.

= How It Works =

1. Select your cloud storage provider.
2. Enter your credentials and bucket/zone name.
3. Set your public CDN URL.
4. Save settings and click "Test Connection".
5. Enable auto-offload — new uploads go straight to the cloud.
6. Use "Bulk Offload" to migrate your existing media library.

== Installation ==

1. Upload the `cloud-media-offload` folder to `/wp-content/plugins/`.
2. Activate the plugin through the "Plugins" menu in WordPress.
3. Go to **Settings > Cloud Offload**.
4. Select your storage provider and enter your credentials.
5. Enter your public CDN URL / custom domain.
6. Click "Save Settings", then "Test Connection".
7. (Optional) Use "Bulk Offload" to upload existing media.

== Frequently Asked Questions ==

= Which storage provider should I choose? =

* **Cloudflare R2** — Best for zero egress fees and integration with Cloudflare CDN.
* **AWS S3** — Best for enterprise-grade reliability and broad tooling.
* **DigitalOcean Spaces** — Best for simplicity with built-in CDN.
* **Backblaze B2** — Best for lowest storage costs. Pair with Cloudflare CDN for free egress.
* **Wasabi** — Best for hot storage without egress fees.
* **Bunny.net** — Best for global CDN performance at low cost.
* **Linode** — Best for users already on Akamai/Linode infrastructure.

= Can I switch providers later? =

Yes. Use "Bulk Restore" to download all media back to your server, update your provider credentials, then "Bulk Offload" to re-upload to the new provider.

= Is WooCommerce required? =

No. The plugin works with any WordPress site. WooCommerce-specific features (product gallery tracking, smart cleanup) activate automatically when WooCommerce is present.

= Will this break my existing images? =

No. The plugin only modifies how URLs are served. If you deactivate the plugin, WordPress reverts to serving media from your local server (as long as local files haven't been removed).

= Is my data safe? =

Yes. The plugin uses WordPress's built-in HTTP API with industry-standard authentication (AWS Signature V4 for S3-compatible providers, AccessKey for Bunny.net). Credentials are stored in your WordPress database options table.

= Can I migrate from an older offload plugin? =

If you're upgrading from the legacy R2 Offload plugin, Cloud Media Offload includes a one-click migration tool that imports your existing settings and metadata.

== Screenshots ==

1. Provider selection — visual card picker for all 7 providers.
2. Delivery Settings — Set Public URL / CDN Domain, path prefix, remove local copy, and optional smart orphan cleanup.
3. Media statistics — real-time dashboard of your offload progress.
4. Bulk offload — one-click upload with live progress bar and log.
5. Smart cleanup — orphaned image management with grace periods.

== Changelog ==

= 1.0.0 =
* Initial release.
* Support for 7 cloud storage providers: Cloudflare R2, AWS S3, DigitalOcean Spaces, Backblaze B2, Wasabi, Bunny.net, Linode.
* Auto-offload on upload with all thumbnail sizes.
* CDN URL rewriting including srcset and post content.
* Bulk offload and bulk restore tools.
* Optional smart cleanup with configurable grace period.
* Unattached media scanner.
* Migration tool from legacy plugin.
* Lightweight AWS Signature V4 implementation (no SDK required).

== Upgrade Notice ==

= 1.0.0 =
First release.
