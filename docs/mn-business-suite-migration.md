# MN Business Suite 1.0.0 — Legacy Data Migration

When MN Business Suite is activated, it performs a backward-compatible migration from the former MN Business Management identifiers.

- Legacy `mnbm_` custom tables are renamed to `mnbs_` tables when no destination table exists.
- If both legacy and new tables exist with matching column layouts, rows are copied with `INSERT IGNORE`; the legacy table is retained.
- Legacy options are copied to the `mnbs_` option namespace; old options are retained.
- Legacy `_mnbm_` post metadata is copied to `_mnbs_` metadata; old metadata is retained.
- Existing landing-page posts are moved from the old custom post type slug to `mnbs_landing`.
- Existing staff role slugs are deliberately retained so existing user-role assignments are not broken; the new MNBS capabilities are added to those roles.

The migration does not delete legacy tables, options, metadata, orders, products, stock, or financial records. If table schemas conflict, the old table is retained and the conflict is recorded in `mnbs_legacy_migration_collisions`. If a table migration fails, the migration remains eligible for retry and the affected table suffixes are stored in `mnbs_legacy_migration_errors`.

**Before upgrading:** take a full website and database backup. Deactivate the old MN Business Management plugin first, but do not delete its files until the new plugin is activated and its data has been checked. Install and activate the `mn-business-suite` folder. Verify staff access, landing pages, reports, orders, and integrations before removing the old plugin files.

Automatic updates require a public GitHub repository URL and a release asset named `mn-business-suite.zip`. GitHub connection has not been configured in this package.
