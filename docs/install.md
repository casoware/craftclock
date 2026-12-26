# Install and update

## Install

1. Download `casoware-craftclock.zip` from the [latest release](https://github.com/casoware/craftclock/releases/latest). Use that file, not GitHub's "Source code" archives.
2. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**, choose the zip and install it.
3. Activate **Casoware CraftClock**.
4. Go to **Casoware → CraftClock** to set the lead time and the notice, or follow [Set it up](index.md#set-it-up).

## Install over an existing copy

Upload the new zip the same way. WordPress shows both versions and offers **Replace current with uploaded**. Replacing keeps all settings and everything stored on orders, because both live in the database under names that do not change between versions.

## Update

The plugin checks its GitHub releases through WordPress's own update system. A new version appears on the **Plugins** and **Dashboard → Updates** screens and installs with **Update now**. Auto-updates can be turned on as for any other plugin.

- Drafts and prereleases are ignored.
- A successful check is cached for one hour, a failed one for 15 minutes.
- If GitHub cannot be reached, that check is skipped. The storefront and checkout are not affected.
- The check sends the plugin name and version to GitHub, not your site's address. When you install an update, WordPress itself downloads the zip from GitHub and sends its usual user agent, which includes the site address.

## Remove

If a plugin that tells waiting customers is [connected to CraftClock](availability.md#connect-another-plugin), activate the connection first and CraftClock last. Turning CraftClock on can make items available again, and it asks before anybody is told. While CraftClock is off, the other plugin decides alone.

Deactivating the plugin removes its labels and notices. Deleting it leaves the settings and the data stored on orders in the database, so a later reinstall picks up where you left off.

If another system sent [stock adjustments](rest-api.md#adjust), their IDs of the last 30 days stay too, in the table `cwcc_adjustments` (with your site's table prefix). In a network each site has its own table, and WordPress removes it with the site.
