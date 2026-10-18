# Z Backup

Back up, restore and migrate a WordPress site as **.zbak**, **.wpress** or **.zip** archives.

- **.zbak** – single stream archive, fastest; can include WordPress core.
- **.wpress** – stream format compatible with All-in-One WP Migration (import and export).
- **.zip** – standard ZIP with `database/database.sql`, `manifest.json` and site files.

## Features

- Chunked streaming: flat memory use for multi-GB sites.
- Live progress (percentage + current step) for backup and restore.
- 2 MB chunked uploads – server upload limits do not apply.
- Restore to another domain/path: serialization-safe URL and path replacement (including JSON-escaped values).
- Automatic table-prefix conversion.
- Integrity checks (CRC32 for stream archives, ZIP consistency for .zip).
- Optional: keep the current admin password and login session after restoring.
- Backups stored in `wp-content/uploads/z-backups`, protected from direct access, with unguessable names.
- WP-CLI: `wp zbackup backup|restore|list|verify`.
- English and Vietnamese UI.

## Requirements

WordPress 6.2+, PHP 7.4+ (ZipArchive for .zip archives).

## WP-CLI

```bash
wp zbackup backup --format=zbak
wp zbackup backup --format=wpress
wp zbackup list
wp zbackup verify <file>
wp zbackup restore <file> --yes
```

## License

GPLv2 or later. See [LICENSE](LICENSE).

Z Backup is an independent project and is not affiliated with ServMask or All-in-One WP Migration.

Developed by [Hùng Bùi](https://github.com/hungbuiwp).
