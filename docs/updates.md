# Updates

CoreCommerce updates itself from signed packages. A shop owner presses one button in the admin panel (**Updates**, a tab of the settings page) and the core is replaced safely. No Composer and no file copying.

## What an update contains and what it never touches

An update package contains only files the core owns:

- `src/`, `packages/framework/`, `vendor/`, `bin/`, `bootstrap/`, `scripts/cron/`
- `themes/default/`, `themes/modern/` and `themes/minimal/`, `public/assets/`, `modules/Mailer/`
- `database/migrations/`, `database/rollbacks/`, `database/schema.sql`
- `public/index.php`, `cron_manager.php`, `version.json`, `composer.json`, `composer.lock`

It never contains or changes: `.env`, `config.php`, `storage/`, `public/uploads/`, `plugins/`, your own themes and modules (do not give your own theme the slug `default`, `modern` or `minimal`: those folders belong to the core and are replaced by updates). A package that contains a file outside the owned zones is refused as a whole, even if it is signed.

## How it is made safe

- **Signature.** Every package has a manifest (version, requirements, the SHA-256 and size of every file) signed with Ed25519. The shop checks the signature against its trusted public keys before it reads anything else, then checks every file against the manifest.
- **Safe zip.** Unsafe names (`..`, absolute paths, symlinks), duplicate names and zip-bomb sizes are rejected.
- **Pre-flight checks.** PHP version and extensions, write access to every file that will be replaced, free disk space for the new files and the backup, and no other update in progress.
- **Two phases.** Phase 1 (old code): verify again, put the shop in maintenance mode, dump the database, unpack to a staging folder, copy every file that will change into a backup, then swap the files (`public/index.php` last). If anything fails, the files are put back. Phase 2 (new code): run the database migrations, clear caches, record the update, reopen the shop. If a migration fails you choose: repeat it, or roll the files back.
- **Plugin warnings.** A release may list the lowest plugin versions that work with it. Installed plugins older than that are reported on the update page. It is a warning only: you decide whether to update the plugin or switch it off.

## Where updates come from

`config.php` decides (not the admin panel, on purpose):

```php
'updates' => [
    'source' => 'remote',                                  // or 'local'
    'server_url' => 'https://corecommerce.website/remote', // serves updates.json
    'trusted_keys' => [],                                  // extra public keys (base64)
],
```

- `remote`: packages are downloaded from the update server. The shop checks for a new version once a day (a cron task) and shows a badge on the **Updates** tab.
- `local`: packages are read from the folder `storage/local_updates/`. Useful for testing and for shops without Internet access.

A shop trusts the public key built into `src/Update/TrustedKeys.php` plus anything in `updates.trusted_keys`. A fork or a company with its own update server adds its own public key there.

## From the command line

For big databases and for hosts that kill a web request after 30 seconds:

```bash
php bin/console update:status      # version, source, last check, prepared package, unfinished update
php bin/console update:check       # ask the update server for a newer version
php bin/console update:prepare     # download and verify the package (installs nothing)
php bin/console update:install     # phase 1, then phase 2 in a new process
php bin/console update:finish      # phase 2 only (also to repeat it after a failed migration)
php bin/console update:rollback    # put the old files back
```

If an update is interrupted by a crash, `update.lock` stays and says how far it got; it is never removed automatically.

## For developers who work with a fork

The button in the admin panel is for shop owners who install CoreCommerce from the release archive. If you keep your shop in a fork of the repository, update it with git instead and do not use the button, because it replaces core files from a package and that would go against your git history.

```bash
git remote add upstream https://github.com/coordinatescms-ai/corecommerce.git   # once
git fetch upstream --tags
git merge v1.0.1                      # the version you want
composer install --no-dev --optimize-autoloader
php bin/console migrate               # runs the new database migrations
```

Keep your own changes in `plugins/`, `modules/` and your own theme folder. A merge conflict appears only when you edited the same core file as the new version did, so the less you change in `src/`, the easier every update is.

## Publishing an update (for the maintainer)

A shop owner never needs this. Run it on a machine that holds the private key.

```bash
php bin/release keygen --out=release.key     # once: the private key goes to the file, the public key is printed
php bin/release build --key=release.key --out=release-out --changelog=changelog.json
```

- Put the printed public key into `src/Update/TrustedKeys.php` (`BUILT_IN`) before the first release. **Keep the private key out of the project and out of git.**
- The version is taken from `version.json`. `changelog.json` looks like `{"en": ["..."], "uk": ["..."], "de": ["..."]}`.
- Useful options: `--min-php=8.1`, `--security` (marks a security release), `--plugins-min=name=version,...` (lowest plugin versions that work with this core), `--previous=old.zip` (fills the list of files to delete on the shop), `--base-url=...`, `--root=...`.
- The command writes `release-out/packages/corecommerce-<version>.zip`, signs the manifest and adds the release to `release-out/updates.json`. Upload the whole `release-out` folder to the update server.
