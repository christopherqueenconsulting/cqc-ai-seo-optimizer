# Upgrading

Notes for sites that update CQC AI SEO Optimizer, move between install sources, or run an older version. For release notes, see [CHANGELOG.md](../CHANGELOG.md).

## Install folder and release zips

The plugin installs in the folder `cqc-ai-seo-optimizer`. That is the WordPress.org slug the plugin was submitted under. The main file is still `cqc-yoast-optimizer.php`, and the options and tracking table keep their names, so settings and history carry over.

Release assets:

| Asset | Releases | Installs in |
|---|---|---|
| `cqc-ai-seo-optimizer.zip` | 1.8.0 and every later release. The workflow also attaches it to an older release the first time that tag is deployed again. | `cqc-ai-seo-optimizer` |
| `cqc-ai-seo-optimizer-1.7.0.zip`, `cqc-ai-seo-optimizer-1.8.0.zip` | 1.7.0 and 1.8.0 (uploaded by hand) | `cqc-ai-seo-optimizer` |
| `cqc-yoast-optimizer.zip` | 1.5.0 to 1.8.0 | `cqc-yoast-optimizer` (the old folder) |

A site still in the old `cqc-yoast-optimizer` folder moves once. Follow *Moving the site to the cqc-ai-seo-optimizer folder (one time)* in [RELEASING.md](RELEASING.md#moving-the-site-to-the-cqc-ai-seo-optimizer-folder-one-time).

`README.md` is not part of the plugin build (`.distignore`), because `readme.txt` is the directory readme. A `README.md` that an earlier deploy left in the plugin folder stays there, because the deploy does not delete excluded files. It is harmless, and you can remove it over SFTP or SSH.

## Moving from the GitHub copy to the WordPress.org copy

The GitHub release zip and the WordPress.org copy install in the same folder, `cqc-ai-seo-optimizer`, so WordPress treats them as one plugin. To switch a site to updates from WordPress.org:

1. If this repository's release workflow deploys to that site, stop it first. Remove the `SFTP_REMOTE_PATH` secret from the `production` environment (*Settings > Environments > production*), or point it at another site. Otherwise the next release merge writes this repository's build over the folder that WordPress.org updates. After that, every release run ends with a red deploy job ("SFTP_REMOTE_PATH is missing or is not the plugin folder ..."). This is expected. The package job still attaches the zip.
2. Accept a WordPress.org update only after <https://wordpress.org/plugins/cqc-ai-seo-optimizer/> is a live plugin page (not a search page) that lists **Contributors** `frostbyte07`, the owner's account.
   - Until then, treat any update WordPress offers for this plugin as hostile, and do not install it. The main file has no `Update URI` header, so WordPress asks WordPress.org for updates by folder name. Whoever holds the slug `cqc-ai-seo-optimizer` there controls what an update installs.
   - Keep **Enable auto-updates** off for this plugin (on multisite, in **Network Admin > Plugins**).
3. Once the listing is live and is the owner's, update from the **Plugins** screen. The update replaces the files in the same folder. There is no second copy to remove, and the settings and tracking table stay.

**Never keep two copies active in different folders.** They declare the same PHP functions and classes, so activating the second one fails with a fatal error. Both also use the same options, table and cron events.

Remove a stray copy over SFTP or SSH, never with **Delete** on the Plugins screen. Delete runs `uninstall.php`, which erases the settings and tracking table that the active copy shares. See [CONFIGURATION.md](CONFIGURATION.md#uninstall).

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
