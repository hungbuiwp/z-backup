=== Z Backup ===
Contributors: hungbuiwp
Tags: backup, restore, migration, wpress, clone
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore and migrate your site as .zbak, .wpress or .zip archives, with chunked uploads and serialization-safe URL replacement.

== Description ==

Z Backup creates a complete copy of your WordPress site (database and files) and restores it on the same or a different domain.

**Archive formats**

* **.zbak** – a single stream archive, the fastest option. Can also include WordPress core files.
* **.wpress** – the stream format used by All-in-One WP Migration. Files created by Z Backup can be imported with that plugin, and Z Backup can restore `.wpress` files created by it.
* **.zip** – a standard ZIP file with `database/database.sql`, `manifest.json` and your files, readable with any archive tool.

**Features**

* Streams archives in small chunks, so memory use stays flat even for multi-gigabyte sites.
* Live progress (percentage and current step) while backing up and restoring.
* Uploads backups in 2 MB chunks, so the server's upload size limit does not matter.
* Restores to a different domain or path: URLs and paths are replaced everywhere, including serialized PHP data and JSON-escaped values used by page builders.
* Converts table prefixes automatically when the source and destination sites use different prefixes.
* Integrity check for every backup (CRC32 for stream archives, ZIP consistency check for .zip files).
* Optionally keeps the password and login session of the current administrator after a restore.
* Backups are stored in `wp-content/uploads/z-backups`, protected from direct web access and given unguessable file names. Downloads go through an authenticated request.
* WP-CLI commands: `wp zbackup backup`, `wp zbackup restore`, `wp zbackup list`, `wp zbackup verify`.

Z Backup does not send any data to external services. Everything happens on your own server.

Z Backup is an independent project. It is not affiliated with, endorsed by or sponsored by ServMask or All-in-One WP Migration; those names are used only to describe file-format compatibility.

The source code is developed on GitHub: [github.com/hungbuiwp/z-backup](https://github.com/hungbuiwp/z-backup).

== Installation ==

1. Upload the `z-backup` folder to `/wp-content/plugins/`, or install the plugin from the Plugins screen.
2. Activate the plugin.
3. Open **Z Backup** in the admin menu, choose a format and click **Start backup**.

To move a site, install Z Backup on the destination site, upload the backup file in **Upload and restore**, and wait for the restore to finish.

== Frequently Asked Questions ==

= Which format should I choose? =

Use **.zbak** for regular backups. Choose **.wpress** when the backup will be imported with All-in-One WP Migration, or **.zip** when you want a file you can open with any archive tool.

= Is there a file size limit? =

Z Backup itself has no size limit: uploads are sent in 2 MB chunks and archives are processed as streams. Your disk space and the PHP/web server time limits of your host still apply. For very large sites, WP-CLI (`wp zbackup backup`) avoids web server timeouts.

= Will restoring overwrite my site? =

Yes. A restore replaces the database tables and files contained in the backup. Create a backup of the current site first if you might need it.

= I was logged out after a restore. Why? =

The restored database contains the users of the source site. Tick **Keep the password of the current account** before restoring to keep your current password and login session.

= Where are backups stored? =

In `wp-content/uploads/z-backups`. The folder contains `.htaccess` and `web.config` rules that block direct access on Apache and IIS. On Nginx, file names include a long random token so they cannot be guessed.

= Is wp-config.php included? =

No. `wp-config.php` is never backed up or overwritten, so the destination site keeps its own database credentials.

== Screenshots ==

1. Create a backup, upload and restore, and the list of stored backups.

== Changelog ==

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.0 =
First public release.
