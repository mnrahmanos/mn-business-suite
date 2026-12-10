# Module 14 — Security, Backup & Update (v3.7.4)

- Admin-only Security & Backup screen (`manage_options`) with nonce-protected settings and backup actions.
- Login success/failure events and selected admin module visits are written to the `mnbs_security_log` table.
- Raw IP addresses are not stored; a keyed HMAC hash is stored instead. Failed-login account identifiers are also represented by a keyed hash rather than storing the submitted username in clear text.
- Plugin diagnostic flag is separate from WordPress `WP_DEBUG` and never enables public error display.
- Plugin database backup exports only tables matching the active WordPress prefix plus `mnbs_` to an SQL download. Rows are fetched in bounded batches to reduce peak PHP memory usage. A row-count manifest is included.
- Backup downloads are throttled per administrator to one start per minute.
- The SQL export includes `DROP TABLE IF EXISTS` statements for the exported plugin tables. Restore only to the intended database after taking a separate full-site backup. The export excludes WordPress core tables, media/uploads, themes, `wp-config.php`, and other plugin data.
- Restore is intentionally not automated; validate backups and test restoration on staging before relying on them.
- Existing WordPress roles/capabilities and module-specific authorization remain in effect. This module does not claim to retrofit permission checks into every existing endpoint.
- A nonce- and capability-protected “Run Safe Schema Check / Migration” action reruns the existing installer/dbDelta routine. It does not restore deleted records, roll back code, or update plugin files.
- Compatibility screen checks WordPress 6.2+, PHP 7.4+, WooCommerce activation, recorded DB schema version and wp-content writability. These checks are informational, not a guarantee of compatibility with every theme/plugin or host.
- Secrets remain in their existing provider-specific module settings; this module does not migrate or re-encrypt existing credentials.
- GitHub Releases-based automatic updater is included. Configure a public repository URL under Security & Backup > Automatic Plugin Updates. The updater reads the latest non-draft GitHub release and requires an attached asset named `mn-business-suite.zip`; the asset must contain the `mn-business-suite/` plugin directory with the main plugin file inside it. Version tags may use a `v` prefix. WordPress performs installation through its native Plugin Upgrader.
- Update metadata is cached for six hours; use Check for Plugin Updates Now to clear the cache and query immediately. The updater uses HTTPS and WordPress HTTP APIs. Public repositories only; private-repository tokens are not supported.
- No repository is preconfigured in the distributed ZIP. Until the site owner enters their repository URL and publishes a correctly structured release asset, no automatic update can be discovered. Automatic rollback is not provided; back up and test on staging before applying updates.

## Operational cautions
Keep downloaded backups encrypted and off-site. The SQL export contains business and customer data. Limit access, follow the site's privacy policy and applicable law, and test restore procedures on staging. No automatic rollback or full-site backup is provided.
