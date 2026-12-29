=== Eidothea Image Optimizer ===
Contributors: johnpapast
Tags: image optimization, webp, avif, compress images, performance
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.24.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Compress JPEG, PNG and WebP on your server. Create WebP and AVIF copies, check what browsers load and restore verified originals. No account needed.

== Description ==

Eidothea Image Optimizer helps you make images smaller and check what visitors actually download. Start with one Media Library image, compare the result on a published page, then decide whether to optimize the rest of your library.

Compression runs on your WordPress server. There is no signup, API key, monthly image quota or external optimization service. Your hosting resources and installed encoders determine which formats and workloads are available.

= Start with one image =

* Try a JPEG or PNG before starting a bulk run. Compare file sizes and review the result.
* Optionally check a page that uses the image. See which file your browser selected and how many bytes it received when the browser reports them.
* Choose lossless, balanced, maximum or custom quality. Exclude individual files, folders or thumbnail sizes.

= Optimize your Media Library =

* Compress JPEG, PNG and WebP files. During compression, Eidothea replaces a file only when the result is smaller.
* Generate WebP and AVIF copies on supported hosts. Use picture tags with fallback images, configure Apache or nginx rules, or just create the files.
* Process new uploads in the background and existing images in bulk.
* Since 1.20.0, you can open the bulk error count to review up to eight recent failures, match event numbers to the support report and retry selected images after the run finishes.
* On single sites, scan additional image folders and spot large files. Optimize independent images in uploads/eidothea-images or restore an original at the same URL.
* Use WordPress images in posts, WooCommerce galleries and variations, and page builders such as Elementor.
* Manage images with Media Library actions and WP-CLI. Check server capabilities in Site Health and preview a redacted support report before downloading it.

= Find out why a page still loads a large image =

A product card can display an image at 180 CSS pixels while the browser downloads a 1600-pixel file. Compressing that file only solves part of the problem.

**Responsive Image Advisor** ranks oversized image requests for mobile and desktop. It shows the selected file, displayed dimensions and a suggested size based on pixel density. If the page already offers a suitable smaller file, check the theme’s `sizes` attribute before generating another thumbnail.

**Cache Intelligence** compares local image references in the HTML returned to a visitor and a signed-in browser. Check for differences, clear the page cache with your usual tool, then run the comparison again.

**Page delivery checks** show browser selections alongside separate public HTTP samples where available. Save a baseline for up to three published pages and recheck after changing your settings.

= Keep a way back =

Enable **Keep original backup** to retain verified originals for byte-for-byte recovery. **Recovery Readiness** checks recorded backups and thumbnails, flags interrupted operations, shows the last server protection result and estimates space for a restore. The check leaves your files unchanged.

You can also replace a large image while keeping its attachment ID. A same-format replacement keeps the existing image and thumbnail URLs. When replacing PNG with WebP, WordPress uses new WebP URLs and the old PNG URLs continue to serve PNG. Replacement uploads are limited to 10 MB and 10 megapixels. You may need to clear browser or CDN caches.

= Compatibility and limits =

Eidothea works with local uploads. Network filesystems and media offloaded to remote storage are unsupported. Eidothea does not include a CDN.

Compatible Imagick installations can preserve wide-gamut colour profiles, create smaller WebP copies of supported animated GIFs and compress animated WebP with an original backup. Eidothea verifies animation frames and leaves unsupported animations, CMYK images and EXIF-rotated JPEG originals unchanged.

= Who was Eidothea? =

In Homer's Odyssey, Eidothea is a sea nymph and the daughter of Proteus, the shape-shifting Old Man of the Sea. She meets Menelaus on the island of Pharos, off Egypt, where he is stranded without wind on the way home from Troy.

Only Proteus can tell him how to leave, and Proteus avoids questions by turning into animals, water and fire. Eidothea hides Menelaus and three companions under seal skins and tells them to hold on through every change, until her father returns to his own shape.

The plugin carries her name because it works with the same idea. Your images can take a lighter form, as WebP or AVIF, and the original is there to return to while its backup exists.

== Installation ==

1. Install and activate Eidothea Image Optimizer. If you previously used Helios or Kirke, follow the migration instructions below first.
2. Open **Stoa → Eidothea Image Optimizer → Server checks**. Confirm that your host supports the formats you want and that original backups are protected.
3. Try one image from the Media Library and review its size and quality.
4. In **Settings**, open **Check delivery on selected pages** and enter a published page URL to see what your browser loads.
5. Make an independent site backup before starting bulk optimization. Review any errors on the Overview screen.

On WordPress 6.9 or later, picture mode also checks the rendered template for images printed directly by page builders. On WordPress 6.8, picture mode uses the standard attachment and content filters.

= Moving from Helios or Kirke =

1. Back up the site and let any running optimization finish.
2. Deactivate the earlier installation on the same site or network. Leave it installed and inactive. Its WordPress Delete action removes settings and image records that Eidothea still uses.
3. Install and activate Eidothea Image Optimizer. Open its settings to confirm your configuration. Your existing media, backups and generated image URLs carry over.

If you need to roll back after optimizing images with Eidothea, restore the site backup from before the switch. Earlier versions use different storage for new image backups. To remove the inactive copy, ask your host to remove only its plugin files.

== Credits ==

Londrina Solid by the Londrina Solid Authors is bundled under the SIL Open Font License 1.1. The original font and its license are included in `assets/fonts/`. Eidothea artwork provenance is documented in `ASSET-LICENSES.txt`.

== Frequently Asked Questions ==

= Are my images sent to another server? =

Image processing runs on your server. Eidothea requests two small test files to verify backup privacy. When you run delivery or image-size checks, it requests pages or public image URLs from your site, including URLs served by your configured CDN. Browser-based checks load your selected pages and their usual resources. Eidothea does not send files to an image optimization service.

= Do I need an account or paid image credits? =

No. Your server processes the images. Check CPU, memory, disk space and encoder support with your host before optimizing a large library.

= Why does the browser choose a large file when a smaller one exists? =

The browser uses the available `srcset` candidates, the layout width described by `sizes` and the screen density. For a 180-pixel slot, a 480-pixel candidate can cover a 2× screen. A 3× screen needs about 540 pixels, so the browser may choose a larger file. Review the theme at several widths before changing its markup.

= Does Responsive Image Advisor change my images or theme? =

No. The preview ranks measured requests by excess pixels. It samples up to six images per viewport at 390 and 1366 pixels and allows at least 2× density for mobile. Zoom images, art-directed pictures and uncertain crops are excluded from the ranking. Adding an eligible responsive size is a separate action.

= Can I check whether visitors see old image URLs? =

Open **Settings → Cache Intelligence** and compare a published page on your site. Differences can come from caching or personalized content. The comparison does not purge caches or verify the image bytes served by a CDN. WooCommerce cart, checkout and account pages are excluded.

= Can I optimize images outside the Media Library? =

On a single site, open **Image folders outside Media Library** from Overview. Approve up to five existing folders relative to wp-content. For optimization, create uploads/eidothea-images under wp-content and place independent images there. Use the standard uploads location and keep registered attachments out of this folder. Scan in batches and review JPEG, PNG and WebP files up to 4 MiB and 12 megapixels. Other eligible folders outside uploads are read-only. Protected directories, other uploads folders and linked files are skipped.

Exclude a path to prevent optimization or optimize one file at its existing URL. Eidothea stores up to 64 MiB of originals in the database across all approved folders. Encoded backups need additional space. Exclusion still allows restoration. Removing a folder blocks access but keeps originals. Approve the folder again to restore them.

= Can I retry only the images that failed? =

After the bulk run finishes, open the error count on **Overview**. Review the file and reason, fix the underlying problem, select eligible images and click **Retry selected images**. The report keeps details for up to eight recent failures. A notice explains when older runs lack details.

= How do I check an original before restoring it? =

Open **Settings → Recovery Readiness**. Enter an attachment ID or leave it blank to review recorded images three at a time. The check compares checksums, image dimensions and formats. It includes a 64 MiB reserve in the space estimate. Check hosting quotas separately and run **Server checks** again if access rules have changed.

= Can I restore an optimized image? =

You can restore an optimized Media Library image while its verified backup is still available. Use the Media Library for selected images or WP-CLI for bulk restores. Keep an independent site backup. Deleting a Media Library image also removes its associated copies and backups.

= How much disk space do backups use? =

Media Library originals use disk space when Keep original backup is enabled. The Original backups screen shows their total. Deleting a backup removes the option to restore that original with Eidothea.

= Can visitors open the original files? =

On Apache and LiteSpeed, Eidothea writes a rule and checks whether the site blocks access. On nginx, ask your host to install the rule shown in Eidothea. Check the result under Eidothea → Original backups. Site Health also reports whether access protection needs attention.

= What happens when I remove the plugin? =

Restore any originals you want to use before removing Eidothea. For Media Library images, use the Restore action.

Uninstall removes settings and scheduled work. Optimized files remain at their existing URLs. Media Library backups and WebP/AVIF copies stay on disk, along with the rule protecting the backups.

= Why was an image left unchanged? =

The Media Library shows the reason for each image. The most common one is that the file was already as small as possible.

= Does it work with a CDN? =

Picture tags need no special CDN support. With server rules, the CDN must respect the Vary: Accept header.

= What does my host need to enable? =

1. Enable GD or Imagick. WebP and AVIF require the corresponding encoder. Wide-gamut photos and animated GIF/WebP processing require Imagick with the appropriate format support.
2. Provide a PHP CLI that matches the site's PHP version and has the image extensions enabled. Eidothea needs PHP process functions including `proc_open` and `proc_terminate`, plus the `timeout` utility or CLI `pcntl_alarm` and `pcntl_signal` to stop slow work safely.
3. Open Eidothea → Server checks to see what the site detected and what to ask your host to enable.

= Which diagnostics can WordPress tools read? =

On WordPress 6.9 or later, administrators can discover the read-only abilities
helios/queue-status, helios/image-format-support and helios/delivery-sample-status
through the WordPress Abilities API. Use WordPress REST authentication and the
manage_options capability for the selected site. The abilities read existing
records. They do not start an optimization, run a delivery check or change settings.
The existing Eidothea REST API and WP-CLI commands still work on WordPress 6.8.

== Screenshots ==

1. Overview shows library progress and estimated download savings.
2. Try one image and compare file sizes before optimizing the library.
3. Server checks show available image formats and hosting requirements.
4. Responsive Image Advisor ranks oversized requests and highlights a smaller candidate already available in the page markup.
5. Cache Intelligence compares image references for visitors and signed-in users on a sample page.
6. Recovery Readiness verifies an original backup and estimates the disk space needed to restore it.
7. Select individual images to retry after reviewing two example failures in a bulk run.

== Changelog ==

= 1.24.0 =
* Scan approved local image folders on single sites. Optimize, exclude and restore independent files in uploads/eidothea-images. Other eligible folders are read-only in the Directory build.

= 1.23.0 =
* Rank oversized image requests for mobile and desktop by excess pixels. Preview target dimensions and check existing responsive candidates before adding sizes.

= 1.22.0 =
* Check original backups and thumbnails, interrupted operations, the last privacy check and estimated restore space from Settings without modifying files.

= 1.21.0 =
* Compare local image references and cache signals on the same published page with and without sign-in cookies. Recheck after clearing your page cache to see whether differences remain.

= 1.20.0 =
* Open the error count to inspect up to eight recent failures and match their event numbers to the support report. A notice explains when older runs lack details.
* Retry selected failed images after a run finishes. Other failures remain listed and completed images stay untouched.
* Show the failed thumbnail size when known and reject invalid or oversized encoder jobs before launch.

= 1.19.0 =
* Optionally compare the browser-selected image URL, format and transfer size on a published page before and after the single-image trial. Mobile and desktop results flag cached or unavailable measurements.

= 1.18.14 =
* Block direct HTTP access to the entire private work directory and verify it with a separate HTTP probe.

= 1.18.13 =
* Protect ownership and recovery records with site-specific, unguessable filenames. Migrate existing records on the next locked write.

= 1.18.12 =
* Use long random names for private staging files during optimization, replacement and recovery.
* Align the Directory readme with the packaged Media Library features.

= 1.18.11 =
* Keep the first private backup key when multiple workers initialize image storage at the same time.

= 1.18.10 =
* Move legacy Media Library ownership records and retained originals into private work storage when they are next updated.
* Use site-specific, unguessable filenames for retained Media Library originals.
* Limit the WordPress.org build to Media Library file operations.

= 1.18.9 =
* Adopt the Eidothea name and slug while preserving settings, media and existing backup records.
* Address the Directory review feedback on notices, input validation, storage, output buffering and package contents.

= 1.18.8 =
* Show the Kirke name and active status in Stoa when an earlier companion plugin provides the overview.

= 1.18.7 =
* Restore the Kirke header, typography and tabs when WordPress opens Kirke through Media or Stoa.

= 1.18.6 =
* Align the plugin folder, main file and translation domain with kirke-image-optimizer.
* Safely switch from the old installation while retaining saved settings, media records and generated image URLs.

= 1.18.5 =
* Use the Kirke name for settings and support downloads, backup help, and the bundled license notice.

= 1.18.4 =
* Rename Helios Image Optimizer to Kirke Image Optimizer in English and Greek.
* Introduce the original Kirke character and update the dashboard, plugin artwork, and WordPress Directory graphics.
* Keep the existing installation path, settings, backups, and generated image URLs compatible with earlier releases.

= 1.18.3 =
* Bundle the upstream Londrina Solid font and its official SIL Open Font License 1.1.
* Clarify the supported PNG-to-WebP replacement and the behavior of existing PNG URLs.

= 1.18.2 =
* Declare WordPress 7.2 compatibility in the readme and validate the WordPress Plugin Directory package on WordPress 7.2.

= 1.18.1 =
* Focus the Helios overview on library progress, storage saved on the server, and estimated visitor download savings.
* Show additional WebP and AVIF savings in both dashboards. Put the before-and-after sizes and calculation details in expandable sections in English and Greek.

= 1.18.0 =
* Replace a PNG attachment with WebP while keeping the attachment ID. WordPress uses new WebP URLs and the existing full-size and thumbnail URLs stay usable (#100).
* Keep the previous files privately for exact restoration and request a scoped refresh for changed image URLs and known pages. Explain the format change and restore workflow in English and Greek (#100).

= 1.17.1 =
* Run the first-image trial with backups off when WebP or AVIF is enabled and available. The original and its thumbnails remain unchanged (#99).
* Compare full-size WebP and AVIF copies with the matching fallback. Explain when no smaller copy is available and distinguish required checks from optional format support in English and Greek (#99).

= 1.17.0 =
* Read bulk queue progress without scanning the media library. Refresh library totals separately and load image IDs in small pages while retaining existing queued jobs (#101).
* Defer new encoding work when PHP memory is low. Show the last progress, scheduled waits and delayed background processing in English and Greek (#101).
* Reuse repeated image file checks during each Picture mode render and report conflicting or duplicate preloads in the delivery audit when the browser observes them (#101).

= 1.16.1 =
* Keep the compatibility listing in the WordPress readme and link to the public Helios project as the plugin homepage.
* Place the diagnostics question in the FAQ and explain when backup privacy, image sizing and delivery checks make requests. Clarify format requirements for preserving colour profiles.
* Validate the Directory package with Plugin Check 2.2.0.

= 1.16.0 =
* Expose saved queue status, recorded WebP and AVIF support and the latest delivery sample summary to authorized administrators on WordPress 6.9 or newer (#93).
* Return explicit missing or stale evidence without running encoders or probes, scheduling work, or returning paths, credentials or raw reports (#93).
* Provide English and Greek ability labels. The existing Helios REST and WP-CLI interfaces remain available on WordPress 6.8.

= 1.15.0 =
* Save one dated delivery baseline for up to three published pages, including the WooCommerce shop and product pages. Recheck the same pages at fixed mobile and desktop viewport sizes (#92).
* See changed image URLs, fallbacks and known response-size differences. Browser evidence stays separate from anonymous HTTP probes, with explicit partial and unavailable results (#92).
* The English and Greek workflow is manual. Baselines stay on the site for up to 30 days and can be removed at any time. Rechecks leave images and cache settings untouched.

= 1.14.0 =
* Select up to five existing Media Library images and preview the proposed dimensions, an actual sample and separate size estimates. Review and apply one image at a time (#91).
* Keep attachment IDs, public image URLs and existing thumbnail geometry. Hold images with known or uncertain full-size use, unsupported formats or unverified originals (#91).
* Stage the resized main file and existing modern copies with a private recovery journal. Restore the exact pre-resize files and WordPress metadata, and invalidate only changed images and known affected pages (#91).
* Provide the new workflow in English and Greek.

= 1.13.0 =
* Export a versioned settings profile and preview compression, formats and queue pacing on another site. Keep site-specific protections, delivery, exclusions and schedules. Flag unsupported encoders and apply settings without starting optimization (#88).
* Check active ShortPixel, Imagify and Smush installations separately from old optimization records. Review bounded Media Library samples for matching records, backup candidates and unknown files (#90).
* Explicitly exclude reviewed images from optimization or undo exclusions. The audit and exclusion workflow leave image files, third-party backups and queues untouched (#90).
* Provide the new workflows in English and Greek.

= 1.12.0 =
* Try Helios on one selected image and review the result before starting the library rollout. Skip or resume the trial without resetting settings (#68).
* Preview and download a redacted support report with server capabilities, settings, recent error codes and bounded delivery evidence (#69).
* Create smaller lossless WebP animations from eligible GIF files or optimize eligible animated WebP files. Verify the composited frames, timing and loops in the isolated worker (#70).
* Provide the new dashboard tools in English and Greek.

= 1.9.1 =
* Place the server notice below the WordPress screen title and add the native close button.
* Show before-and-after download estimates, explain how much of the savings comes from WebP/AVIF, and distinguish downloads from compression of original files on the server.
* Use the clearer wording in English and Greek in the WordPress widget and Helios Overview.

= 1.9.0 =
* Rank optimization opportunities using recorded sizes, sampled delivery, dimensions, format gaps and actionable failures.
* Inventory attachment files and retained versions in bounded batches with shared paths counted once. Review an exact verified file plan before deleting a withdrawn Helios size.
* Review exact byte duplicates and known WordPress usage clues without merging references or removing images.
* Record image optimization, restoration, replacement and recovery actions with bounded retention. Show the new screens in English and Greek.

= 1.8.0 =
* Save or reset compression presets and quality values per image, including its eligible thumbnails. Reprocessing uses verified originals.
* Compare original, current, WebP and AVIF files with synchronized zoom and pan. Request a private sample to review an explained preset recommendation before applying it.
* Opt into an encoding policy that balances WebP and AVIF savings against processing cost, with compatible Picture-tag fallbacks and updated download estimates.
* Provide the new administrator controls in English and Greek.

= 1.7.2 =
* Replace the separate setup guide with three steps built into Settings, in English and Greek.
* Show recommendations next to the relevant choices and offer an expandable review before saving on desktop and mobile.

= 1.7.1 =
* Record ownership when creating a responsive size, allow reversible withdrawal from WordPress candidate lists, and require recent page checks plus administrator confirmation before deleting verified unused files.
* Keep older sizes without creation evidence and files with changed bytes or existing references protected. Show the cleanup workflow in English and Greek.

= 1.7.0 =
* Compare selected image dimensions at mobile and desktop widths with density-aware sizing recommendations and estimated savings.
* Diagnose responsive candidate gaps and add individual opt-in sizes through the bounded image worker.
* Report observed image or text LCP with loading recommendations, in English and Greek.

= 1.6.3 =
* Shorten interface copy across Overview, Settings, backups, image replacement, Media Library, dashboard widget and plugin details in English and Greek.
* Add numbered setup and recovery guidance, with expandable delivery, cache, queue, statistics and thumbnail-use details.
* Keep primary actions, privacy warnings, file limits and irreversible-deletion warnings visible while reducing technical clutter.

= 1.6.2 =
* Present server limitations with a short impact explanation and expandable technical details.
* Guide site owners through three numbered steps, with a ready-to-send support message and separate cPanel, Plesk and shared-hosting instructions.
* Update Greek translations and reduce spacing and line length in the server checks panel.

= 1.6.1 =
* Resolve Plugin Check findings with a fixed prepared statistics query, sanitized attachment inputs, ordered translation placeholders and narrowly documented native transaction/worker exceptions.
* Bootstrap the isolated worker through fixed shell-free CLI arguments, guard its entry point and keep job variables out of global scope.
* Update Greek translations for current Helios screens, queue controls, delivery/cache diagnostics, image replacement and dashboard statistics; bundle the Greek fallback in both build targets.
* Require a clean pinned Plugin Check run on the packaged WordPress.org target in CI.

= 1.6.0 =
* Add administrator-selected browser delivery samples for published pages, distinguishing on-disk variants, HTML candidates, browser selection and bounded anonymous HTTP evidence.
* Invalidate only changed image URLs and known affected pages through scoped Super Page Cache, WP Super Cache, W3 Total Cache, LiteSpeed and owner-configured URL adapters, with bounded retries and honest dispatch status.
* Add optional site-timezone queue windows, overnight/DST handling, inter-image deferral, bounded batches and latest per-image active-work outcomes without weakening encoder limits.
* Establish reproducible real WordPress, builder, WooCommerce and cache integration release gates alongside the existing PHP safety matrix.

= 1.5.1 =
* Lower shared widget style specificity so the Helios Overview four/two/one-column layout overrides apply correctly, preserving the widget layout.
* Display-only correction; download calculations and image files are unchanged.

= 1.5.0 =
* Show the same estimated WebP/AVIF download statistics in Helios Overview and the WordPress dashboard widget using one shared rendered component.
* Refresh download statistics with existing AJAX media/bulk responses and adapt the Overview card to narrow layouts.
* Preserve the distinction between recorded download estimates and measured visitor traffic; no image reoptimization or settings migration.

= 1.4.0 =
* Show estimated visitor download reduction, download bytes avoided and additional WebP/AVIF savings alongside original-file compression.
* Apply enabled AVIF preference and WebP/original fallback per recorded file, including thumbnails; count each file once and respect disabled delivery.
* Index existing reports in bounded batches without encoding or scanning files; refresh derived totals when reports change and remove them on uninstall.
* Clearly distinguish the recorded library estimate from measured visitor traffic and verified page/cache delivery.

= 1.3.0 =
* Add an administrator dashboard widget with original-file reduction, space saved, recorded sizes before/after compression and library completion.
* Show pending images and images needing attention, with links to Helios and the Media Library.
* Handle empty and not-yet-optimized libraries without presenting missing results as measured savings; load scoped styles only on the main dashboard.

= 1.2.0 =
* Show the recorded total size before compression alongside library count, space saved and average reduction, including recorded image thumbnails.
* Refresh the metric after media actions and bulk progress; use a two-column metric grid on narrow screens.

= 1.1.0 =
* Promote the tested rc.8 feature set to the owner-requested 1.1 release line; runtime image-processing behavior is unchanged from rc.8.
* Configurable cumulative per-image time budget with isolated workers, safe interruption and continued bulk processing.
* Replace heavy images while preserving attachment IDs, original URLs and existing thumbnail paths, with private previous versions and interrupted-commit recovery.
* Actionable server capability checks, opt-in inline background AVIF/WebP delivery and correct modern-format MIME types.
* Reconcile released changelog history, archive shipped fragments and validate consistent version metadata during packaging.

= 1.0.0-rc.8 =
* Isolated image workers with a configurable 20-second cumulative attachment budget, independent watchdog and one active encoder per site.
* Stop and quarantine heavy/interrupted images, continue bulk work, and offer same-ID/same-URL replacement including existing thumbnail filenames.
* Stage replacement files before commit, retain verified private previous versions and recover interrupted transactions.
* Opt-in inline CSS background image-set delivery, explicit-format MIME rules and bounded public delivery/cache diagnostics.

= 1.0.0-rc.7 =
* Detect missing image engines, media PHP extensions and per-engine WebP/AVIF codec limitations.
* Show administrator notices, shared Site Health results, hosting instructions, a support message and a protected manual recheck.

= 1.0.0-rc.6 =
* Skip formats that cannot preserve a source colour profile with the installed Imagick codecs.
* Report real failures before another size can yield and mask them.

= 1.0.0-rc.5 =
* Extend Apache/nginx private-backup rules to GIF originals and previous-original copies.
* Correct GIF format labels and AVIF skip explanations.

= 1.0.0-rc.4 =
* One encoding operation per web/cron step, server-side presets and legacy backup recovery in bulk.
* Authenticated REST automation, CLI aliases/settings, theme-aware size observations and static GIF conversion.
* Conditional picture recovery script, safe JPEG normalization and AVIF size-policy updates.

= 1.0.0-rc.3 =
* Redesigned overview/settings/backups views, safer backup deletion and preserved exclusions.
* Explicit legacy-original selection, per-format comparison, working media panels in editors and WebP fallback when a size has no AVIF.
* Validated WordPress upgrades, restore, galleries and delivery workflows; public-distribution gates remain separate.

= 1.0.0-rc.2 =
* Protect original backups and state files on Apache/LiteSpeed; provide nginx rules and verify protection through HTTP probes.
* Authenticated original comparison and fallback for cached markup after modern copies are removed.

= 1.0.0-rc.1 =
* Handle image swaps and whole-page builder markup without duplicate wrapping.
* Recover killed backup creation, pause on low disk space and quarantine repeated process failures.
* Path exclusions, explicit old-backup cleanup, neutral-artwork directory build and verified nginx rules.

= 0.3.0-beta.1 =
* Smaller-only optimization, colour-profile protection, presets, static WebP uploads and safe modern-format probes.
* Responsive picture sources, optional server rules, WP-Cron queue, WP-CLI commands and media cleanup.

= 0.2.0-beta.1 =
* Verified backup ownership, upload containment, local locks and resumable per-item queue checkpoints.
* Explicit interrupted-restore recovery and deduplication of shared thumbnail paths.
* Scoped STOA navigation, approved internal artwork and maintained product documentation.

= 0.1 =
* Bootstrapped the plugin entry point and activation defaults.
* Added a converter pipeline for upload compression and WebP/AVIF sidecar generation with Imagick/GD detection.
* Added a Helios-themed settings screen with WebP, AVIF, quality, original backup, and bulk optimization controls.
* Added a future-ready optimization action hook for reporting.

