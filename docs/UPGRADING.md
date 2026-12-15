# Upgrading

Notes for sites that update CQC AI SEO Optimizer, move between install sources, or run an older version. For release notes, see [CHANGELOG.md](../CHANGELOG.md).

## Install folder and release zips

The plugin installs in the folder `cqc-ai-seo-optimizer`. That is the plugin's WordPress.org slug. The main file is still `cqc-yoast-optimizer.php`, and the options and tracking table keep their names, so settings and history carry over.

Release assets:

| Asset | Releases | Installs in |
|---|---|---|
| `cqc-ai-seo-optimizer.zip` | 1.8.0 and every later release. The workflow also attaches it to an older release the first time that tag is deployed again. | `cqc-ai-seo-optimizer` |
| `cqc-ai-seo-optimizer-1.7.0.zip`, `cqc-ai-seo-optimizer-1.8.0.zip` | 1.7.0 and 1.8.0 (uploaded by hand) | `cqc-ai-seo-optimizer` |
| `cqc-yoast-optimizer.zip` | 1.5.0 to 1.8.0 | `cqc-yoast-optimizer` (the old folder) |

A site still in the old `cqc-yoast-optimizer` folder moves once. If you installed it by hand, follow [Moving a site from the old cqc-yoast-optimizer folder](#moving-a-site-from-the-old-cqc-yoast-optimizer-folder) below. If this repository's release workflow deploys to the site, follow *Moving the site to the cqc-ai-seo-optimizer folder (one time)* in [RELEASING.md](RELEASING.md#moving-the-site-to-the-cqc-ai-seo-optimizer-folder-one-time) instead.

`README.md` is not part of the plugin build (`.distignore`), because `readme.txt` is the directory readme. A `README.md` that an earlier deploy left in the plugin folder stays there, because the deploy does not delete excluded files. It is harmless, and you can remove it over SFTP or SSH.

## Updating a GitHub install

Once the WordPress.org listing is live, update from the **Plugins** screen instead; see [Moving from the GitHub copy to the WordPress.org copy](#moving-from-the-github-copy-to-the-wordpressorg-copy). Use these steps when your copy is in the `cqc-ai-seo-optimizer` folder and you keep installing from GitHub. If it is in the old `cqc-yoast-optimizer` folder, follow [Moving a site from the old cqc-yoast-optimizer folder](#moving-a-site-from-the-old-cqc-yoast-optimizer-folder) instead.

1. Read the notes below for every version between yours and the new one. On 1.5.x, make the list in [Long posts cut by earlier versions](#long-posts-cut-by-earlier-versions) before you update.
2. Cancel any background run: **CQC AI SEO > Bulk Update**, then **Cancel**.
3. Download the new `cqc-ai-seo-optimizer.zip` from the [latest release](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases/latest).
4. Go to **Plugins > Add New > Upload Plugin** (on multisite, in **Network Admin**) and upload the zip. When WordPress says the plugin is already installed, choose **Replace current with uploaded**.
5. Check the result:
   - **Plugins** shows the new version.
   - **CQC AI SEO > Settings** still shows your provider and **Apply mode**.
   - The **Dashboard** still lists earlier rows.

**The way back.** To return to the version you had:

1. Download that version's zip that installs in `cqc-ai-seo-optimizer`: `cqc-ai-seo-optimizer.zip` from its release, or `cqc-ai-seo-optimizer-1.7.0.zip` or `cqc-ai-seo-optimizer-1.8.0.zip` for those two versions. Never use `cqc-yoast-optimizer.zip` for this: it installs a second copy in the old folder.
2. Upload it the same way as step 4 and choose **Replace current with uploaded**.
3. If wp-admin does not load after an update, rename the `cqc-ai-seo-optimizer` folder over SFTP (for example to `cqc-ai-seo-optimizer-off`) so WordPress stops loading it, then put the previous version's files back in a folder named `cqc-ai-seo-optimizer`. The error is in the PHP error log, or in `wp-content/debug.log` when `WP_DEBUG_LOG` is on. Then remove the `cqc-ai-seo-optimizer-off` folder over SFTP. Never use **Delete** on its Plugins entry: Delete runs `uninstall.php`, which erases the settings, API keys and tracking table. Last, open **Plugins** and check that CQC AI SEO Optimizer is active (network-active on multisite if it was before). If WordPress deactivated it while the folder was missing, activate it again.
4. Going back does not undo a change to the tracking table's structure. The table version (`CQC_YO_DB::DB_VERSION`) was `1.0.0` from 1.5.0 to 1.8.1. The next release after 1.8.1 sets it to `1.1.0` and adds an `attempts` column. An older version ignores that column, so going back needs no database step.

Before the WordPress.org listing is live, keep **Enable auto-updates** off. See [Moving from the GitHub copy to the WordPress.org copy](#moving-from-the-github-copy-to-the-wordpressorg-copy).

## Moving a site from the old cqc-yoast-optimizer folder

Use these steps if you installed the plugin by hand from a `cqc-yoast-optimizer.zip` and only need wp-admin and SFTP (or your host's file manager). The two folders are two plugins to WordPress, but they share the same settings, tracking table and scheduled events, so nothing has to be copied.

1. Read the notes below for every version between yours and the new one. On 1.5.x, make the list in [Long posts cut by earlier versions](#long-posts-cut-by-earlier-versions) first. In **CQC AI SEO > Settings**, note the **Default provider** and the **Apply mode**.
2. Cancel any background run: **CQC AI SEO > Bulk Update**, then **Cancel**.
3. Go to **Plugins > Add New > Upload Plugin** (on multisite, in **Network Admin**) and upload `cqc-ai-seo-optimizer.zip` from the [latest release](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases/latest). **Do not click Activate** on the screen that follows. Both copies declare the same PHP functions, so activating the new one while the old one is active fails with a fatal error.
4. On **Plugins**, deactivate the old copy, the active entry whose folder is `cqc-yoast-optimizer`. To see an entry's folder, hover its **Deactivate** link and read the `plugin=` value. On multisite, use **Network Deactivate** if it was network-active. If it is active on single sites instead, deactivate it on the Plugins page of each of those sites. To find them with WP-CLI: `wp site list --field=url`, then `wp plugin list --status=active --url=<site URL>` for each. Without WP-CLI: **Network Admin > Sites**, then open each site's **Plugins** page.
5. Activate the new copy, the entry whose folder is `cqc-ai-seo-optimizer`: network-wide if the old one was network-active, otherwise on each site where the old one was active.
6. Check the result before you remove anything:
   - **Plugins** shows the new copy active and the old copy inactive, on every site where the old copy was active. Step 7 deactivates the plugin on any site you missed.
   - **CQC AI SEO > Settings** shows the provider and **Apply mode** you noted.
   - The **Dashboard** still lists earlier rows.
7. Remove the old `cqc-yoast-optimizer` folder from `wp-content/plugins` over SFTP or with your host's file manager. **Never** use **Delete** on the Plugins screen. Delete runs `uninstall.php`, which erases the settings, API keys and tracking table that the new copy uses.

**The way back.** Until you remove the old folder, deactivate the new copy and activate the old one again, the same way as steps 4 and 5. If activating the new copy fails in step 5, do this and stop.

## Moving from the GitHub copy to the WordPress.org copy

WordPress.org approved the plugin on 2026-12-15. Each release is published there from the same build as the GitHub release zip, and both install in the same folder, `cqc-ai-seo-optimizer`, so WordPress treats them as one plugin. A site in that folder gets updates from WordPress.org on the **Plugins** screen like any other plugin:

1. Check that <https://wordpress.org/plugins/cqc-ai-seo-optimizer/> is a live plugin page (not a search page) that lists **Contributors** `frostbyte07`, the owner's account. The page goes live with the first release published there. Until then, treat any update WordPress offers for this plugin as hostile, and do not install it: the main file has no `Update URI` header, so WordPress asks WordPress.org for updates by folder name.
2. Update from the **Plugins** screen. The update replaces the files in the same folder. There is no second copy to remove, and the settings and tracking table stay. You can turn **Enable auto-updates** on now if you want (on multisite, in **Network Admin > Plugins**).
3. If this repository's release workflow deploys to the site, keep auto-updates off there and follow *A site this repository deploys* in [RELEASING.md](RELEASING.md#a-site-this-repository-deploys) instead.

To go back to installing from GitHub, there is nothing to move: it is the same plugin in the same folder. Turn **Enable auto-updates** off for it, so WordPress.org does not replace the version you install, then upload a release's `cqc-ai-seo-optimizer.zip` and choose **Replace current with uploaded**, as in the update steps above. The **Plugins** screen still offers WordPress.org updates for it; install them only when you mean to.

WordPress.org offers only a higher version. To go back, use the GitHub zip of the version you want (see *The way back* above) and keep auto-updates off until a fixed release is out.

**Never keep two copies active in different folders.** They declare the same PHP functions and classes, so activating the second one fails with a fatal error. Both also use the same options, table and cron events.

Remove a stray copy over SFTP or SSH, never with **Delete** on the Plugins screen. Delete runs `uninstall.php`, which erases the settings and tracking table that the active copy shares. See [CONFIGURATION.md](CONFIGURATION.md#uninstall).

## Upgrading past 1.8.1: the tracking table gets an `attempts` column

The first release after 1.8.1 sets the table version (`CQC_YO_DB::DB_VERSION`) to `1.1.0`. On the first page load after the update, the plugin adds the column `attempts` to `{prefix}cqc_yo_tracking` (for example `wp_cqc_yo_tracking`). The column counts failed attempts, so a post that keeps failing is retried with a growing delay instead of on every sweep.

If the database user may not alter tables, the column is not added. The plugin then leaves the stored version (the option `cqc_yo_db_version`) at `1.0.0` and tries again on every request. Each failed try writes `could not add the attempts column` to the PHP error log. Until the column exists, the plugin keeps working without the retry delay.

To check and fix it by hand:

1. Back up the database first.
2. Check for the column, with your site's table prefix: `SHOW COLUMNS FROM wp_cqc_yo_tracking LIKE 'attempts';`, or with WP-CLI: `wp db query "SHOW COLUMNS FROM $(wp db prefix)cqc_yo_tracking LIKE 'attempts'"`. On multisite, add `--url=<site URL>` to both `wp` commands. No row means the column is missing.
3. Add it as a user with ALTER rights: `ALTER TABLE wp_cqc_yo_tracking ADD COLUMN attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0;`. This is the same definition the plugin uses.
4. Load any wp-admin page. The plugin finds the column and records version `1.1.0`. Check with `wp option get cqc_yo_db_version`, which should print `1.1.0`.

## Upgrading to 1.8.0

1.8.0 adds WordPress AI (Connectors) as a provider. Sites with saved settings keep their provider. On a site whose settings were never saved, WordPress AI is preselected when it is available. Pick another provider before you save if you do not want posts sent to your Connectors provider. Nothing is sent through WordPress AI until the settings are saved once.

## Upgrading to 1.7.0

The plugin was renamed from CQC Yoast SEO Optimizer to CQC AI SEO Optimizer, and the admin menu now reads CQC AI SEO. Updating in place keeps your settings and tracking table.

## Upgrading from 1.5.x to 1.6.0

1.6.0 adds the AI-style phrase guard, and it is **on by default for existing installs**. After you upgrade:

- Auto runs hold a flagged post as a draft instead of writing it live.
- A flagged post costs up to 2 model calls (the first answer plus one retry). This also applies to **Preview**.
- Changes that were pending before the upgrade were never scanned. They carry no flags, and **Apply all** applies them as before.
- To turn the guard off, untick **AI-style phrase guard** under CQC AI SEO > Settings. The prompt rules, the retry and the draft hold stop. **Apply all** then also applies changes that were flagged earlier.

### Long posts cut by earlier versions

Before 1.6.0, a post longer than 18,000 bytes was cut before sending, and the model's shorter body could be accepted. From 1.6.0, long posts get no body rewrite, and **Apply to live post** or **Apply all** drops a stored body change for a long post unless it only adds alt text.

Make this list **before you upgrade**. The Dashboard keeps one row per post, and the first sweep after the upgrade re-processes posts an earlier version wrote live, which overwrites their rows.

- **Posts that may have lost their end.** A post that was over 18,000 bytes and was optimized in **Auto** mode, or whose pending change was applied with **Apply to live post** or **Apply all**, may now be about 18,000 bytes or shorter. So do not search by current size.
  - In 1.5.0 the Dashboard history does not say that the body changed. An Auto run recorded status "optimized" with the detail "Changes applied live to the post and Yoast fields.". **Apply to live post** and **Apply all** recorded status "applied" with the detail "Pending changes applied live by admin.".
  - The body change shows in the row's **View** or **Review** block as "Body content". Before upgrading, open that block for rows with either status, and list the posts whose block shows "Body content".
  - After upgrading, compare each listed post with the last revision from before that write. When WordPress revisions were on, a revision was saved before each live write, so restore the full text from the post's **Revisions** screen. Restore after the upgrade, not on 1.5.x, where another Auto run could cut the post again.
- **Draft revisions.** Do not restore a revision made by a **Draft** run for a post over 18,000 bytes without checking that it is complete.

### Which posts can be sent

1.6.0 limits which posts are sent to the provider to published, password-free posts of a publicly viewable post type:

- **Preview** by post ID no longer works for drafts, pending, scheduled, private or password-protected posts.
- A scheduled post is picked up once it publishes: by the next cron sweep, or on save when **Assess a post shortly after it is saved** is on.
- Pending changes for a post that is no longer published and public, or that now has a password, are not applied. Discard them on the Dashboard, or publish the post again first.

Earlier versions sent password-protected published posts in bulk runs and on save, and **Preview** by post ID sent any post that was not in the trash.

### One more pass for posts written by earlier versions

From 1.6.0, after the plugin writes a post live, it records the post as written, so the next sweep skips it until it changes. Rows written by earlier versions still hold the older record.

So after upgrading, each post that an earlier version wrote live, and that is still in the "ok" window or has no focus keyphrase, is processed once more. That is one or two model calls per post, plus one more live write in Auto mode. Then it settles. To review that pass instead, set **Apply mode** to **Draft** before upgrading.

### OpenRouter attribution headers

Up to 1.5.x, every OpenRouter request sent your site's home URL in `HTTP-Referer` and the plugin name in `X-Title`. OpenRouter can list attributed apps publicly. From 1.6.0 the plugin sends no attribution headers. If you used OpenRouter with an earlier version, check its app listings for your site.

### Settings switched off by a save

Before 1.6.0, saving Settings while Polylang or the translation plugin was inactive switched **Language (Polylang)** or **Re-translate on apply** off. Settings already switched off that way stay off. Open Settings with those plugins active and check them.
