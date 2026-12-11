=== Robo Watermark ===
Contributors: robosoft
Tags: watermark, gallery, images, protect images, robo gallery
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Text and image watermarks for your gallery images, with live preview, automatic backups and one-click restore of the originals.

== Description ==

Robo Watermark adds a text and/or image watermark to the images in your Media Library, with a focus on images used in Robo Gallery galleries. Before the first watermark is applied, a clean copy of every file is saved, so you can change the watermark at any time or remove it completely.

Plugin page, screenshots and download: [robogallery.co/robo-watermark](https://www.robogallery.co/robo-watermark/)

= Features =

* **Text and image watermarks**, separately or together. Each has its own position (any corner or the center) and opacity. Text can use one of 8 built-in fonts with Cyrillic support (Roboto, Roboto Bold, Open Sans, Montserrat Bold, Oswald, PT Serif, Lobster, Roboto Mono), in any size and color, optionally on a brush stroke or highlight background. For Chinese, Japanese and Korean text a matching Noto font is offered for download.
* **Rotation and tiling**: rotate the watermark and repeat it across the whole image with adjustable spacing (at least 15 px; at most 1,000 copies per image, so with a small watermark on a large image the spacing is increased).
* **Choose what to watermark**: the full-size image or the thumbnails shown in galleries; all Media Library images or only images used in Robo Gallery.
* **Large uploads covered**: when WordPress scales a big upload down to a "-scaled" copy, it keeps the uploaded original at a public address. In full-size mode that original gets the watermark too, so the clean picture cannot be opened from its URL.
* **Works with the WordPress image editor**: crop, rotate or scale a watermarked image in Media → Edit image or in the block editor. The edit starts from the clean original, so the watermark is applied once and never doubles, and both "Restore image" and **Restore originals** still bring back clean files.
* **Automatic watermarking** of new uploads, with an on/off switch at the top of the settings that shows the current state.
* **Bulk processing** of existing images with a progress bar, a stop button and a re-apply option for changed settings.
* **Backups and restore**: the watermark is always applied to the clean backup copy, so it never doubles. "Restore originals" brings back the original files.
* **Live preview** of unsaved settings on a test image.
* **Media Library picker** for the watermark image.
* **Activity log** with pages and an errors-only filter. A weekly cleanup keeps the latest 1,000 entries.
* **System check**: image libraries, image formats, directory permissions, memory and whether the backups are protected from public access.

= Requirements =

* PHP GD extension. Text watermarks also need GD with FreeType support.
* JPEG and PNG support in GD (GIF and WebP are optional).
* Write access to the uploads directory.

The **System check** button on the plugin page verifies all of this.

== Installation ==

1. Upload the plugin ZIP in **Plugins → Add New → Upload Plugin**, or copy the `robo-watermark` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Open **Robo Watermark** in the admin menu, configure the watermark and click **Save changes**.
4. To watermark images that are already in the Media Library, click **Apply watermark** in the "Existing images" section.

= nginx =

Backups are stored in `wp-content/uploads/robo-watermark-backup-<random characters>/`. The random part makes the clean originals impossible to find from image URLs. On Apache, public access is also denied by an `.htaccess` file. nginx ignores `.htaccess`, so for full protection add this to your site configuration:

`location ^~ /wp-content/uploads/robo-watermark-backup { deny all; }`

The System check shows a warning if the web server serves files from the backup directory.

== Frequently Asked Questions ==

= Can I remove the watermark later? =

Yes. Click **Restore originals** in the "Existing images" section. The clean copies saved before the first watermark replace the watermarked files.

= I changed the settings. How do I update images that are already watermarked? =

Click **Apply watermark** with the **Re-apply to images that are already watermarked** option checked. The new watermark is applied to the clean backup copy, so the old one does not stay underneath.

= How do I pause watermarking? =

Use the switch in the **Watermark** card at the top of the settings. It takes effect at once, no need to save. While it is off, the settings are grayed out, new uploads are not watermarked and bulk processing is unavailable until you turn it back on. Already watermarked images stay as they are; use **Restore originals** to remove the watermark from them.

= Why was a new upload not watermarked? =

With "Only images used in Robo Gallery" selected, a freshly uploaded image is not part of any gallery yet. Add it to a gallery, then run **Apply watermark**.

= Can I edit a watermarked image in Media → Edit image? =

Yes. The editor opens the clean original, and the edited image gets the watermark when you save it. An image that had no watermark stays clean after editing.

= Which images are skipped? =

Images larger than 60 megapixels, and watermark images larger than 16 megapixels or 10 MB. The log shows every skipped file.

= What happens when I uninstall the plugin? =

Settings, the log and the processing marks are removed. Backups of the originals are kept on purpose, so the clean images are never lost. To get them back, click **Restore originals** before uninstalling, or reinstall the plugin and do it then.

== Source code ==

The settings page is a React app written in TypeScript and bundled with Vite. The plugin loads the minified `build/settings.js`; the same build without minification is shipped next to it as `build/settings.unpack.js`, so the code can be read and checked.

== Third-party resources ==

Fonts shipped in the `fonts/` folder, each with its license file next to it:

* Roboto, Roboto Bold: Apache License 2.0, https://github.com/googlefonts/roboto
* Open Sans: SIL Open Font License 1.1, https://github.com/googlefonts/opensans
* Montserrat Bold: SIL Open Font License 1.1, https://github.com/JulietaUla/Montserrat
* Oswald: SIL Open Font License 1.1, https://github.com/googlefonts/OswaldFont
* PT Serif: SIL Open Font License 1.1, https://github.com/google/fonts/tree/main/ofl/ptserif
* Lobster: SIL Open Font License 1.1, https://github.com/impallari/The-Lobster-Font
* Roboto Mono: SIL Open Font License 1.1, https://github.com/googlefonts/RobotoMono

Fonts downloaded on request (not shipped because of their size):

* Noto Sans SC, TC, JP, KR (Chinese, Japanese, Korean): SIL Open Font License 1.1, https://github.com/notofonts/noto-cjk

= External service: Google Fonts =

When the watermark text has Chinese, Japanese or Korean characters, the settings page offers to download a Noto font for them. Only after the administrator confirms, the site downloads that one font file (5.5-10 MB) from Google Fonts (https://fonts.google.com, served from fonts.gstatic.com) into `wp-content/uploads/robo-watermark-fonts/`. The download is made by the server once; visitors' browsers never load anything from Google. The request is a plain file download: no data about the site or its users is sent. The file is used only if its size and SHA-256 checksum match the expected version. Google terms: https://policies.google.com/terms, privacy: https://policies.google.com/privacy, Google Fonts privacy FAQ: https://developers.google.com/fonts/faq/privacy

== Changelog ==

= 2.4.0 =
* Initial release.
* Text and image watermarks, alone or together: position, size, opacity, rotation, spacing and tiling, with a live preview.
* 8 built-in fonts with Cyrillic support; Noto fonts for Chinese, Japanese and Korean are downloaded only if you agree.
* A background under the text: a brush stroke or a plain highlight, in any color and opacity.
* Watermark the full-size image or the thumbnails, all images or only those used in Robo Gallery.
* Automatic watermark on upload, bulk processing of existing images and an on/off switch.
* A clean copy of every image is backed up before the first watermark; one-click restore, and the watermark never doubles.
* Images edited in Media → Edit image or in the block editor are edited from the clean original.
* System check for image libraries, formats, directory permissions, memory and backup protection.
* Processing log with pages and an errors-only filter, cleaned up weekly.
