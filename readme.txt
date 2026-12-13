=== Heirloom Gallery – Private Media Archive ===
Contributors: adamsisco
Tags: photo gallery, archive, albums, people tagging, private
Requires at least: 5.8
Tested up to: 7.2
Stable tag: 1.2.0
Requires PHP: 7.4
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A self-hosted photo archive with smart organization, tagging, bulk actions, analytics, and private sharing—complete control on your server.

== Description ==

Heirloom Gallery is a self-hosted WordPress plugin for organizing, preserving, and sharing your photo collections with complete privacy. Your photos stay on your server. No cloud uploads, no data collection, no tracking.

Keep your family photos secure and organized with:
- Unlimited photo uploads
- Smart people tagging and album organization
- EXIF data extraction (date + camera info)
- Private shareable galleries with access control
- User permission management
- Photo restoration from trash
- Bulk image actions and management
- Gallery analytics and engagement tracking

All data stays on your server. No external cloud services or API calls. No fees beyond hosting.

= Free Features =

* Upload and organize unlimited photos
* Create albums and manage collections
* Tag people in photos for easy discovery
* Set gallery visibility to private or public
* Restore deleted photos from trash (within a time window)
* User role management (3 user roles)
* Advanced user role management with capability overrides
* Responsive design for mobile viewing
* View engagement analytics (views, likes, comments)

= Add-Ons =

Extend Heirloom Gallery with powerful add-ons:

**[Custom Fields Add-on](https://checkout.freemius.com/product/35405/)**
Add unlimited custom metadata fields to your Heirloom Gallery photos.
* Create unlimited custom metadata fields (text, textarea, number, dropdown)
* Position fields above or below standard image metadata
* Drag-and-drop field reordering
* Full field management via admin dashboard

**[Engagement Add-on](https://checkout.freemius.com/product/36370/)**
Add likes and comments to your Heirloom Gallery photos.
* Enable likes and comments on photos
* Track engagement analytics (views, likes, comments)
* User permissions via role-based access control
* Users can edit and delete their own comments

= Security & Privacy =

* All photos stored locally on your WordPress server
* No external API calls or cloud syncing
* WordPress permission system integration
* Nonce-based AJAX request protection
* User access control basid on user capabilities
* Proper file type validation
* Prepared SQL statements throughout

== Installation ==

1. Download the plugin from the WordPress plugin repository
2. Upload to `/wp-content/plugins/` or install through WordPress admin
3. Activate the plugin through the WordPress Plugins menu
4. Navigate to the new "Gallery Manager" page to get started uploading and organizing your photos

== Frequently Asked Questions ==

= Will my photos be backed up to the cloud? =
No. Heirloom Gallery keeps all your photos on your server only. We don't upload, sync, or backup photos anywhere else.

= Can I share galleries with others? =
Yes! You can share individual photos, albums, or personal albums. Each share gets a unique private link that you can send to anyone to view those images. You can deactivate shares at any time to stop access.

= What photo formats are supported? =
JPG, PNG, WebP, GIF, and HEIC are supported. HEIC photos from iPhones are automatically converted to JPEG in the browser (Chrome, Firefox, Safari) before upload, so users can upload directly from their device without manual conversion.

= What metadata can I track for photos? =
Heirloom Gallery tracks comprehensive metadata for each photo including title, caption, date taken, location, certainty level, albums, and people tags. For users who need additional custom fields, the Custom Fields Add-on allows you to create unlimited custom metadata fields.

= Is there a file size limit? =
By default, the WordPress file upload limit applies (usually 32MB). Admins can adjust this in Settings.

= How do I restore deleted photos? =
Deleted photos go to trash. Go to the Trash section in your dashboard and restore them. After a certain period, they can be permanently deleted.

= Can multiple people manage the gallery? =
Yes! Heirloom Gallery includes role-based user management. You can add multiple users and customize what each role can see and do. Restrict specific capabilities like uploading, deleting, sharing, or editing to maintain control over who has access to what.

= Can I perform bulk operations on photos? =
Yes! Bulk actions save time when managing large collections. You can select multiple photos and quickly add an album, tag people, add location data, or set the date taken all at once.

= What happens to the EXIF data in my photos? =
Heirloom Gallery automatically extracts and uses certain EXIF data from your photos, including the date taken and camera information when available. You can disable EXIF data extraction in the plugin settings if you prefer.

= Does the plugin work on mobile? =
Yes! Heirloom Gallery is fully responsive and works on all devices including mobile phones. However, managing the gallery is typically easier on a tablet or larger screen. Viewing shared galleries works great on mobile.

= Do I need the add-ons to use Heirloom Gallery? =
No! Heirloom Gallery is a fully functional plugin on its own with everything you need to organize, tag, and share your photos. The add-ons (Custom Fields Add-on and Engagement Add-on) are optional enhancements for power users who want additional capabilities.

= Do you offer support? =
For detailed documentation and help, visit our knowledge base at https://wpheirloom.com/gallery/docs/

== Screenshots ==

1. Main gallery view
2. Single image view with metadata
3. Organize Library
4. Sharing section
5. Manage Users - customize user's capabilities
6. Settings and configuration options

== Changelog ==

= 1.2.0 =
* **Feature:** Added full HEIC/HEIF image support for iPhone photos
* **Feature:** Safari browsers auto-convert HEIC to JPEG in browser before upload
* **Feature:** Chrome, Firefox, and Edge support HEIC upload with WordPress 7.1+ server-side conversion
* **Improvement:** Updated upload UI to reflect HEIC support and browser compatibility
* **UI:** Made HEIC troubleshooting guide collapsible to reduce visual clutter
* **Fix:** Fixed modal z-index and visibility issues in Safari 17.5+
* **Fix:** Modal no longer blocks gallery interaction when hidden

= 1.1.0 =
* **Security:** Added comprehensive image domain access checks to all AJAX endpoints that modify images
* **Security:** Fixed restricted user permission vulnerabilities in bulk image operations
* **Improvement:** Albums and people filter dropdowns now properly respect user collection boundaries
* **Fix:** Hidden preserve model now correctly maintains out-of-scope tags when restricted users edit images
* **Fix:** Collection access filtering no longer blocks restricted users from viewing their allowed collections
* **Code Quality:** Fixed all PHPCS WordPress coding standards violations
* Updated "Tested up to" to WordPress 7.2

= 1.0.0 =
* Initial release
* Full-featured photo organization with smart people and album tagging
* Private shareable galleries with complete user permission control

== Upgrade Notice ==

= 1.1.0 =
Important security update. Restricted users can now only view, edit, and delete images within their allowed collections. All AJAX endpoints have been hardened with permission checks.

= 1.0.0 =
Initial release of Heirloom Gallery - your private photo archive on WordPress.

== Support ==

For detailed help and documentation:
- Visit our [Knowledge Base](https://wpheirloom.com/gallery/docs/)

== License ==

This plugin is licensed under the GPL v2 or later. See LICENSE.txt for details.

== Dependencies ==

**Third-Party Libraries:**
- **Dropzone.js** (v5.x) - JavaScript file upload library
  - License: MIT
  - Repository: https://www.dropzonejs.com/
  - Included as: `/assets/js/dropzone.min.js` (minified)
  - Source: https://github.com/dropzone/dropzone

**Native Browser APIs Used:**
- **createImageBitmap()** - Modern browser API for HEIC/HEIF image conversion
  - Supported in: Safari (all versions), Chrome 50+, Firefox 42+, Edge 15+
  - Used to convert HEIC/HEIF files to JPEG before upload
  - If browser doesn't support it, files are uploaded as-is and handled by WordPress

**Plugin Source Code:**
- All plugin JavaScript files (`dashboard.js`, `gallery.js`, `gallery-admin.js`) are non-minified source code included directly in the plugin for transparency and maintainability.
- All PHP source code is unobfuscated and available within the plugin directory.
- No build tools are required; the plugin works directly from the included source files.
