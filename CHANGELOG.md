# Changelog

All notable changes to **Inklura Backups** are documented here. The format is
based on [Keep a Changelog](https://keepachangelog.com/) and the project adheres
to [Semantic Versioning](https://semver.org/).

## [0.2.0] - 2026-06-13

### Added

- **Single `.zip` archive per backup.** Each backup is now packaged into one
  `archive.zip` (via `ZipArchive`) containing `content.xml` plus the JSON
  metadata, and — when enabled — the actual upload files. Controlled by new
  settings:
  - **Package each backup as a single .zip** (on by default).
  - **Also include the actual upload files** (off by default).
  - **Per-file size cap** and **total uploads size cap** (MB; `0` = unlimited),
    applied to upload files only.
  - Falls back gracefully when `ZipArchive` is unavailable — the per-file backup
    (`content.xml` + manifest) still works and the option is disabled in the UI.
- **Integrity checksums.** `meta.json` now records `sha256` checksums of the
  durable files (`content.xml`, `media-manifest.json`, `archive.zip`). The admin
  list shows a per-backup integrity status (Verified / Modified / Missing /
  Not recorded).
- **Email notifications** on backup completion (success **and** failure),
  configurable recipient (defaults to the site admin email) and on/off toggle.
  Sent via the bext mail path over loopback when available, falling back to
  `wp_mail()`.
- **Uploads exclude patterns.** A newline-separated list of glob patterns
  (e.g. `cache/*`, `*.log`) applied to both the manifest scan and the `.zip`.
- **"Download full .zip"** row action alongside the existing content.xml /
  manifest downloads (path-traversal-safe, capability + nonce checked).
- **Archive size** and **integrity status** columns in the admin backup list.
- **Restore.** A new per-backup **Restore** action re-imports the backup's WXR
  (`content.xml`) into the live site behind a strong typed confirmation
  (`RESTORE`), capability (`import`/`manage_options`), and nonce. Media files are
  **not** restored (best-effort note shown); attachments in the WXR are skipped
  (`fetch_attachments = false`) so no remote files are fetched. Requires the
  WordPress Importer plugin; a clear error is shown if it is missing.
- **Network defaults** page extended with all of the new settings.

### Changed

- `meta.json` schema extended with `archive`, `checksums`, `checksum_algo`, and
  richer `includes` flags.
- Media manifest now records `excluded_files` and the active `exclude` patterns.

### Tests

- Expanded the WP-free unit suite from 3 to 6 files (135 assertions): zip
  entry-list planning (excludes + caps), real `ZipArchive` build, `sha256`
  checksums + integrity verification, exclude-pattern matching, settings
  sanitization (caps/email/flags), the integer clamp helper, WXR
  well-formedness (hostile content), download Content-Type mapping, and
  download-filename / traversal validation. Every test file prints `all passed`.

### Security

- The download whitelist (`Store::is_allowed_download_file`) now also covers
  `archive.zip` and rejects any name containing a path separator or `..`.
- Restore and download handlers enforce capability + nonce + strict
  path-traversal protection; restore additionally requires a typed confirmation.

## [0.1.0]

- Initial release: scheduled + on-demand WXR content backups, uploads manifest,
  `meta.json` summary, retention pruning, protected storage, admin UI
  (download/delete), multisite-safe per-blog backups, optional bext queue
  offload, and self-hosted auto-updates for normal-plugin installs.

[0.2.0]: https://github.com/webdesign29/inklura-backups/releases/tag/v0.2.0
[0.1.0]: https://github.com/webdesign29/inklura-backups/releases/tag/v0.1.0
