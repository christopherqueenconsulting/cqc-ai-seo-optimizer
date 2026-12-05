[![CI](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/ci.yml/badge.svg)](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/christopherqueenconsulting/cqc-ai-seo-optimizer/graph/badge.svg)](https://codecov.io/gh/christopherqueenconsulting/cqc-ai-seo-optimizer)
[![CodeQL](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/codeql.yml/badge.svg)](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/codeql.yml)
[![Semgrep](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/semgrep.yml/badge.svg)](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/semgrep.yml)
[![Release](https://img.shields.io/github/v/release/christopherqueenconsulting/cqc-ai-seo-optimizer)](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases)
[![License: GPL v2](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

**CQC AI SEO Optimizer** is a WordPress plugin that finds posts Yoast SEO rates **"ok"** (orange) and uses an LLM (WordPress AI through Settings > Connectors on WordPress 7.0+, or OpenAI, OpenRouter or Anthropic with your own key) to draft the fixes that should move them toward **"good"** (green): the meta description, SEO title, focus keyphrase, image alt text and body content.

Designed and built by Christopher Queen, Christopher Queen Consulting (CQC). It works on any WordPress site with Yoast SEO. It was built for christopherqueenconsulting.com.

Not affiliated with or endorsed by Yoast.

## WordPress.org

The plugin was submitted to the WordPress.org plugin directory on 2026-12-05 (zip `cqc-ai-seo-optimizer-1.8.0.zip`, automated scan passed, initial slug `cqc-ai-seo-optimizer`) and is awaiting review; see [issue #33](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues/33). The directory name is "CQC AI SEO Optimizer". It is not listed there yet, and the slug can still change during review. The directory readme is `readme.txt`, and its listing images are in `.wordpress-org/`. Until the plugin is listed, install it from GitHub Releases as described under *Install*. Release zips built after this change, and every deploy after it (including a dispatch of an older tag such as `v1.8.0`), use the folder `cqc-ai-seo-optimizer`, the same folder the directory copy uses, because Plugin Check and WordPress.org updates take the slug from the install folder. The main file name (`cqc-yoast-optimizer.php`), the options and the tracking table keep their existing names, so settings and history carry over. A site installed in the old `cqc-yoast-optimizer` folder moves once: see *Moving the site to the cqc-ai-seo-optimizer folder (one time)* in [docs/RELEASING.md](docs/RELEASING.md).

`README.md` is left out of the plugin build (`.distignore`), because `readme.txt` is the directory readme. The GitHub release zip no longer contains it, and the site deploy no longer copies it. A `README.md` an earlier deploy left in the plugin folder stays there, because the deploy does not delete excluded files; it is harmless, and you can remove it over SFTP or SSH.

### Moving a site from the GitHub copy to the directory copy

The GitHub release zip and the WordPress.org copy both install in the folder `cqc-ai-seo-optimizer`, so WordPress treats them as one plugin. (The `cqc-yoast-optimizer.zip` asset of releases 1.5.0 to 1.8.0 installs in the old `cqc-yoast-optimizer` folder. Releases 1.7.0 and 1.8.0 also carry a hand-uploaded `cqc-ai-seo-optimizer-1.7.0.zip` / `cqc-ai-seo-optimizer-1.8.0.zip` with the same files in the top folder `cqc-ai-seo-optimizer/`. Move a site in the old folder to the new folder first, as described in [docs/RELEASING.md](docs/RELEASING.md).) To switch a site in `cqc-ai-seo-optimizer` to updates from WordPress.org:

1. If this repository's release workflow deploys to that site, stop it first: remove the `SFTP_REMOTE_PATH` secret from the `production` environment (*Settings > Environments > production*), or point it at another site. Otherwise the next release merge writes this repository's build over the folder that WordPress.org updates. Once the secret is removed, every later release run ends with a red deploy job ("SFTP_REMOTE_PATH is missing or is not the plugin folder ..."). This is expected: the package job still attaches the zip, and *If a deploy fails* in `docs/RELEASING.md` does not apply.
2. Accept a WordPress.org update only after <https://wordpress.org/plugins/cqc-ai-seo-optimizer/> is a live plugin page (not a search page) and lists **Contributors** `frostbyte07`, the owner's account. Until then, treat any update WordPress offers for this plugin as hostile and do not install it: the main file has no `Update URI` header, so WordPress asks WordPress.org for updates by folder name, and whoever holds the slug `cqc-ai-seo-optimizer` there controls what an update installs. Keep **Enable auto-updates** off for this plugin (on multisite, in **Network Admin > Plugins**). Once the listing is live and is the owner's, update from the Plugins screen. The update replaces the files in the same folder. There is no second copy to deactivate or remove, and the settings and tracking table stay.

Never keep two copies of the plugin in different folders active at once: they declare the same PHP functions and classes, so activating the second one fails with a fatal error, and both use the same options, table and cron events. Remove a stray copy over SFTP or SSH, never with **Delete** on the Plugins screen: Delete runs `uninstall.php` and erases the settings and tracking table that the active copy shares (see *Uninstall*). The CI deploy only writes to a folder that ends in `/wp-content/plugins/cqc-ai-seo-optimizer`.

Check it yourself: [Releases](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases) (versioned zips and changelog) and the [CI workflow](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/ci.yml) (lint, unit tests, coverage).

## Why

Yoast's per-check advice ("meta description too short", "keyphrase not in introduction") is produced in JavaScript inside the post editor and is not stored. Fixing many "ok" posts therefore means opening each one, reading the advice and editing by hand. This plugin rebuilds an approximate list of those checks on the server, asks a model for the fixes, and shows you before/after so you can review and apply them in bulk.

## What this does not promise

- It works on Yoast's on-page checks only. It makes no promise about search rankings or traffic.
- No measured before/after results are published yet.
- The screenshots below use a stubbed model reply on a demo site, not a real provider.
- The checks are approximations of Yoast's, so a post the plugin considers fixed can still be rated "ok" by Yoast (see *How it reads Yoast*).

## What it does

- Scans published items of the post types you choose under **Settings** whose Yoast SEO score is in the "ok" window (41 to 70 by default). Settings lists every public post type, so you can pick Post, Page and Media (and any custom type). This README says "post" for any of them. Candidates are found with `post_status = publish`, and a Media item has status `inherit`, so the candidate search does not return it.
- Also targets posts that have **no focus keyphrase** set (a setting, on by default), suggesting one so a later pass can optimise the rest.
- **Polylang aware:** when Polylang is active, only posts in the site's **default language** are targeted (toggle in Settings, shown only while Polylang is active).
- **Translation refresh:** when changes are applied to the **live** default-language post, the plugin fires `do_action( 'cq_afi_retranslate_post', $post_id )`. An optional companion translation plugin (the Settings screen calls it *CQ Auto Featured Image + AI Translate*) listens on that hook and re-translates the other-language versions. The toggle is shown only while that plugin is active.
- Both toggles (Polylang default language only, and re-translate on apply) appear in Settings only while their plugin is active. When the row is hidden, the saved value is kept, not reset.
- Runs approximations of some of Yoast's own checks on the server to produce a concrete list of issues (see *How it reads Yoast*).
- Sends the post and issue list to your chosen LLM and asks for targeted fixes.
- Saves the result **as a draft / revision by default**. The live post is not changed until you approve. (You can switch to auto-apply in settings.)
- Tracks every post it has assessed in a custom database table. From 1.6.0, a handled post is reassessed when its content, title or SEO fields (focus keyphrase, SEO title, meta description) change, including after the plugin's own live write, so a post written live is not sent to the model again by the next sweep unless one of those changes. Rows that ended in an error, and forced runs, are processed again regardless; an error row is retried on every sweep, at the cost of one or two LLM calls each time.

## Features

| Feature | Where |
|---|---|
| **Settings**: WordPress AI (Connectors, no key in the plugin), API keys for OpenAI, OpenRouter and Anthropic, model per provider, default provider, what to fix, scope, score window, apply mode | CQC AI SEO > Settings |
| **Preview (dry run)**: pick one post and see exactly what would change; **nothing is written to your site**, but the post text is sent to your LLM provider (see *Data sent to your LLM provider*). Only published posts without a password, of a publicly viewable post type, can be previewed | CQC AI SEO > Bulk Update |
| **Bulk update (live progress)**: find "ok" posts and process them one by one with a progress bar (keep the tab open) | CQC AI SEO > Bulk Update > *Run now* |
| **Optimize everything (background)**: queue **all** "ok" candidates and drain them on the server in batches; close the tab and it keeps going | CQC AI SEO > Bulk Update |
| **Per-run apply mode**: choose Draft or Auto (or "use my Settings default") for a single run, without changing your global setting | CQC AI SEO > Bulk Update |
| **Bulk apply / discard the review queue**: apply (or discard) **all** pending changes at once, in the background | CQC AI SEO > Dashboard |
| **On-save processing**: assesses a post a minute after you save it (after Yoast has written its score) | automatic |
| **Cron catch-up**: a scheduled sweep (hourly / twice-daily / daily) picks up posts that changed or were missed, and resumes a stalled background run | automatic |
| **Tracking table**: one row per post with scores, content hash, issues, changes and status; a post is reassessed when its content, title or SEO fields change | `{prefix}cqc_yo_tracking` |
| **Review & apply**: see before/after for each proposed change and apply or discard pending drafts | CQC AI SEO > Dashboard |


## Screenshots

These were taken on a throwaway demo site: made-up posts about coffee, the free Yoast SEO plugin, and a stubbed LLM reply instead of a real provider. Nothing in them comes from a live site. They show older model names; the model names in this README are examples, so use a current model from your provider.

**Dashboard.** Counts, the review queue with *Apply all* / *Discard all*, a paused background run, and the history table. One row is expanded to show the proposed changes before they are applied.

![Dashboard with review queue, background run panel and an expanded before/after change](docs/screenshots/dashboard.png)

**AI-style phrase guard.** When the model adds a stock phrase ("delve" here) and the retry does not remove it, the change is held for review with a notice. It is never applied automatically.

![A pending change flagged with "AI-style phrases found: delve (meta description)"](docs/screenshots/dashboard-flagged.png)

**Preview a single post.** A dry run: the issues the server-side checks found, and the before/after the model proposes. Nothing is written to the post.

![Preview of one post: detected issues and proposed SEO title, meta description, alt text and body](docs/screenshots/preview.png)

**Bulk update.** Queue every "ok" post to run in the background, or run them in the tab with a live log.

![Bulk Update page with the background run panel and the live progress log](docs/screenshots/bulk-update.png)

**Settings.** Providers and models, what to fix, post types, the score window and the apply mode. Below that, the guard's extra and allowed phrases.

![Settings: provider keys and models, what to fix, post types, score window and apply mode](docs/screenshots/settings.png)

![AI-style phrase guard settings with extra and allowed phrase lists](docs/screenshots/settings-guard.png)

## Install

1. Download `cqc-ai-seo-optimizer.zip` from the [latest GitHub Release](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases/latest) and upload it in **Plugins > Add New > Upload Plugin** (or unzip it into `wp-content/plugins/`). It installs in the folder `cqc-ai-seo-optimizer`. Releases 1.5.0 to 1.8.0 carry `cqc-yoast-optimizer.zip`, which installs in the old `cqc-yoast-optimizer` folder; 1.7.0 and 1.8.0 also carry a hand-uploaded `cqc-ai-seo-optimizer-1.7.0.zip` / `cqc-ai-seo-optimizer-1.8.0.zip`, which installs in `cqc-ai-seo-optimizer`. A git checkout is for development, not for installing.
2. In **Plugins**, activate **CQC AI SEO Optimizer**. Activation creates the tracking table and schedules the cron sweep. (A CI deploy copies files only; see [docs/RELEASING.md](docs/RELEASING.md). Activate the plugin by hand once.)
3. **Before you paste a key, or save the settings with WordPress AI selected, read this.** Once a key is saved, or, with **WordPress AI (Connectors)**, once the settings are saved while a connector that supports text generation is set up under **Settings > Connectors**, two things start on their own: on-save processing (default on) and the cron sweep (default daily, 15 posts per run; see `CQC_YO_Settings::defaults()` and `cqc_yo_activate()`). The sweep cannot be switched off in Settings, only by deactivating the plugin. Every Settings save also reschedules the sweep to run about 5 minutes later (`resync_cron`, `time() + 300`), and the sweep batch size is at least 1. Saving the key, or the first save with WordPress AI, therefore queues a sweep that sends at least one post (if a candidate exists). Run **Preview** right after you save, or expect one sweep call. Before that first save the Settings page says so in a notice next to **Default provider**; WordPress AI sends nothing until the settings have been saved once.
4. Go to **CQC AI SEO > Settings**. On WordPress 7.0 or later you can choose **WordPress AI (Connectors)** (the default on a new install when the site supports it): set up an AI provider under **Settings > Connectors**, save the plugin's settings, and click **Test**. Otherwise paste an API key for OpenAI (the default without WordPress AI), OpenRouter or Anthropic, set the model, and click **Test**. Models named in this README and in the screenshots are examples; the built-in defaults are older, so choose a current model from your provider.
5. Choose what to fix and your **apply mode** (Draft is recommended).
6. **Recommended first run:** on **CQC AI SEO > Bulk Update**, use **Preview a single post** to dry-run one post and confirm the output looks right. Then run **Bulk Update** for a first pass. Once you trust it, you can switch **Apply mode** to **Auto**. On-save and the cron sweep then keep processing posts as they change, in whichever apply mode is set.

Requires PHP 7.4+ and WordPress 5.8+. Yoast SEO must be active.

## Apply modes

- **Draft / revision (default and recommended).** The live post is never touched. Body improvements are written as a WordPress **revision** (restore them from the post's *Revisions* screen). Meta, title, keyphrase and alt changes are stored as **pending** and shown on the Dashboard with **Apply to live post** / **Discard** buttons.
- **Auto.** Changes are written to the live post and Yoast fields immediately. When WordPress revisions are enabled (not switched off with `WP_POST_REVISIONS`), a revision of the previous state is saved first so you can undo. With revisions off there is no undo point.

Whenever changes are written live (Auto mode, or the Dashboard **Apply to live post** button), the post's **published date** (`post_date`) and **"last modified" date** (`post_modified`) are left **unchanged**. Optimization is a behind-the-scenes SEO edit and does not re-date your posts.

## Optimize everything (background queue)

The **Bulk Update** screen offers two ways to run:

- **Run now (live progress).** Processes candidates one at a time in the browser tab with a live log. Good for a quick batch or for testing. The tab must stay open.
- **Queue full optimization (background).** Snapshots **every** "ok" candidate and drains them on the server in small, time-bounded batches. **You can close the tab** and it keeps going. A status panel (on both Bulk Update and the Dashboard) shows progress and lets you **Pause / Resume / Cancel**.

**Per-run apply mode.** Each run uses an apply mode you pick on the page (*Use my Settings default*, *Draft / review*, or *Auto / write live*), so you can do an Auto sweep without permanently changing your global setting.

**Mass apply / discard.** When changes pile up in **Draft** mode, the Dashboard shows a **Review queue** bar with **Apply all** / **Discard all**, which run as a background job too.

**Engine.** If **Action Scheduler** is available (for example bundled by WooCommerce or other plugins), the queue uses it to drain batches. Otherwise it falls back to **WP-Cron plus a self-triggering loopback** request so batches keep advancing even on a low-traffic site. Either way, the cron sweep also nudges a stalled run back to life. Only one background run is active at a time, and a lock prevents overlapping batches.

Tuning hooks (optional): `cqc_yo_run_batch_size` (default 5 posts per batch), `cqc_yo_run_time_budget` (default 20 s per batch), `cqc_yo_run_max_candidates` (default 10000), `cqc_yo_loopback_sslverify`.

**Cost warning.** "Optimize everything" queues every candidate, up to `cqc_yo_run_max_candidates` (default 10000), and the plugin has no spending cap. Set a monthly budget limit at your provider before you start it. See *What it costs to run*.

## AI-style phrase guard

Generated copy can read as machine-written: em dashes, "delve", "in today's fast-paced world", "in conclusion" endings. The guard (on by default) reduces that:

- **Prompt rules.** Short writing rules are added to the system prompt: no em dashes, avoid a list of stock phrases, no hype openers, no new rhetorical questions, no summary ending, vary sentence length, plain words.
- **Checks only what the model added.** Each proposed field (meta description, SEO title, body text, image alt text, including alt text inside the body) is compared with its current value. The focus keyphrase is not checked: it is exempt, see below. A phrase is flagged only when it appears more often than before, so the author's own wording is never flagged. A new "?" in the meta description or body is flagged as a rhetorical question.
- **Keyphrase and title are exempt.** A phrase that occurs in the post title or in the current or proposed focus keyphrase is never flagged, because the SEO rules require those words in the title and meta description.
- **Also checked:** alt attributes inside the model's new body HTML; invisible characters (zero-width, soft hyphen) are ignored when matching; question marks inside headings (h1 to h6) are ignored.
- **One retry.** If something is flagged, the model is asked once more for the same JSON without those phrases. The retry is used only if it has fewer flags than the first answer; otherwise the first answer is kept. When a retry runs, the post's tracking message says "Retried once for AI-style phrases."
- **Flagged changes never auto-apply.** If flags remain, the change is saved as a draft even when the run is in Auto mode, and the Dashboard and preview show an "AI-style phrases found" notice. The single **Apply to live post** button still works once you have checked the wording. Bulk **Apply all** skips flagged rows and reports how many it skipped. Flags are stored with each pending change. If you switch the guard off, **Apply all** applies flagged changes too.

**Settings** (CQC AI SEO > Settings): switch the guard on or off, add your own phrases to flag (one per line), and list phrases to allow (one per line). Allowed phrases are removed from the built-in and extra lists, ignoring case, so they are neither flagged nor named in the prompt.

**Filter.** Developers can change the list with the `cqc_yo_slop_phrases` filter, which receives and returns an array of strings (matching is case-insensitive and on word boundaries). It runs after the allow list. Phrases that are not valid UTF-8 are skipped. Put filter code in an mu-plugin (for example `wp-content/mu-plugins/cqc-yo-phrases.php`) so a theme change does not remove it:

```php
add_filter( 'cqc_yo_slop_phrases', function ( $phrases ) {
	$phrases[] = 'best-in-class';
	return array_diff( $phrases, array( 'moreover' ) );
} );
```

This makes copy read less machine-written to people. It is not designed to defeat AI-detection tools, and a clean result does not mean the text is good, so keep reviewing drafts.

## Upgrading from 1.5.x to 1.6.0

1.6.0 adds the AI-style phrase guard, and it is **on by default for existing installs**. After you upgrade:

- Auto runs hold a flagged post as a draft instead of writing it live.
- A flagged post costs up to 2 LLM calls (the first answer plus one retry). This also applies to **Preview**.
- Changes that were already pending before the upgrade were never scanned. They carry no flags, and **Apply all** applies them as before.
- To switch it off, untick **AI-style phrase guard** under CQC AI SEO > Settings. The prompt rules, the retry and the draft hold stop. Bulk **Apply all** then also applies changes that were flagged earlier.

1.6.0 also fixes a content-loss bug in earlier versions. A post longer than 18,000 bytes was cut before sending, and the model's shorter body could be accepted. From 1.6.0, long posts get no body rewrite, and **Apply to live post** or **Apply all** drops a stored body change for a long post unless it only adds alt text. Make the list below **before you upgrade**: the Dashboard keeps one row per post, and the first sweep after the upgrade re-processes posts an earlier version wrote live (see *One more pass* below) and overwrites their rows.

- **Posts that may have lost their end.** A post that was over 18,000 bytes and was optimized in **Auto** mode, or whose pending change was applied with **Apply to live post** or **Apply all**, may now be about 18,000 bytes or shorter, so do not search by current size. In 1.5.0 the Dashboard history does not say that the body changed. An Auto run recorded status "optimized" with the detail "Changes applied live to the post and Yoast fields.". **Apply to live post** and **Apply all** recorded status "applied" with the detail "Pending changes applied live by admin.". The body change shows in the row's **View** or **Review** block as "Body content". Before upgrading, open that block for rows with either status and list the posts whose block shows "Body content". After upgrading, compare each listed post with the last revision from before that write. When WordPress revisions were enabled, a revision was saved before each live write, so restore the full text from the post's **Revisions** screen. Restore after the upgrade, not on 1.5.x, where another Auto run could cut the post again.
- **Draft revisions.** Do not restore a revision made by a **Draft** run for a post over 18,000 bytes without checking that it is complete.

1.6.0 also limits which posts are sent to the LLM (see *Which posts can be sent*):

- **Preview** by post ID no longer works for drafts, pending, scheduled, private or password-protected posts.
- A scheduled post is picked up once it publishes: by the next cron sweep, or on save when **Assess a post shortly after it is saved** is on in Settings.
- Pending changes for a post that is no longer published and public, or that now has a password, are not applied, by **Apply to live post** or by **Apply all**. Discard them on the Dashboard, or publish the post again first.

**One more pass for posts written by earlier versions.** From 1.6.0, after the plugin writes a post live (Auto mode, **Apply to live post** or **Apply all**), it records the post as written, so the next sweep skips it until its content changes. Rows written by earlier versions still hold the older record. So after upgrading, each post that an earlier version wrote live, and that is still in the ok window or has no focus keyphrase, is processed once more. That is one or two LLM calls for each such post (two when the guard retries), plus one more live write in Auto mode, then it settles. To review that pass instead, set **Apply mode** to **Draft** before upgrading.

Separately, 1.6.0 fixes a settings bug: saving Settings while Polylang or the translation plugin was inactive switched **Language (Polylang)** or **Re-translate on apply** off. Settings already switched off that way stay off, so open Settings with those plugins active and check them.

## Data sent to your LLM provider

Every run, and every **Preview**, sends data to the provider you chose (OpenAI, OpenRouter or Anthropic directly, or, with WordPress AI, whichever provider the site owner set up under Settings > Connectors): the post title, the Yoast SEO fields (focus keyphrase, SEO title, meta description), the list of detected issues, the image list (each image's URL and current alt text, when alt-text fixes are on), and the post body. A body longer than 18,000 bytes is cut at 18,000 bytes before sending. For such a long post, the model's body rewrite is not used (the other fields still are).

Each Preview and each run sends the post once, or twice when the guard retries. A Preview followed by a run can therefore send a post up to four times, and every further Preview or re-run (a forced run, or a run after the post is saved) sends it again. The extra phrases you add in Settings are included in the prompt as part of the writing rules (allowed phrases are removed from it). From 1.6.0 the plugin sends no attribution headers to OpenRouter, so OpenRouter does not list your site as an app. The post body and the image list still contain your site's URLs (image addresses and links). Up to 1.5.x, every OpenRouter request sent your site's home URL in `HTTP-Referer` and the plugin name in `X-Title`. OpenRouter can list attributed apps publicly; if you used OpenRouter with an earlier version, check its app listings for your site.

**Which posts can be sent.** From 1.6.0, only published posts without a password, of a post type that is publicly viewable, are ever sent: bulk runs, the background queue, the cron sweep, on-save processing and **Preview** all skip drafts, pending, scheduled and private posts and password-protected posts. Earlier versions sent password-protected published posts in bulk runs and on save, and **Preview** by post ID sent any post that was not in the trash. The check is post status, password and post type only: content a membership or paywall plugin hides on a published, password-free post is still sent, so leave those post types out of scope.

Any personal data in a post (names, emails, quotes from people) goes to the provider with it. You are responsible for that content, so check your provider's retention and data-processing terms (DPA) before you use the plugin on such content.

## What it costs to run

The plugin does not know or show prices, and prices change, so none are given here. This is an estimate of token use per post, derived from what the code sends. Use your provider's current pricing: [OpenAI](https://developers.openai.com/api/docs/pricing), [OpenRouter](https://openrouter.ai/models), [Anthropic](https://platform.claude.com/docs/en/about-claude/pricing).

**Input per call.** The prompt holds the post title, the SEO fields, the issue list, the image list and the body (up to 18,000 bytes), plus a fixed system prompt (and the guard's writing rules when the guard is on). For English text at about 4 characters per token, 18,000 / 4 = about 4,500 tokens for a body at the limit. The other parts are usually small next to a long body, and shorter posts send less.

**Output per call.** The reply is JSON with the changed fields. If the model rewrites the body, the reply is about as large as the body, so up to about 4,500 tokens for a long post, plus a few short fields.

**Calls per post.** One, or two when the guard flags a phrase and asks for a retry. A **Preview** counts as a call too.

**Worst case for one long post:** about 2 x 4,500 = 9,000 input tokens and 9,000 output tokens, plus fixed overhead. Multiply by the number of posts, then by your provider's per-token input and output prices: posts x (input tokens x input price + output tokens x output price). Treat this as an estimate. Real counts depend on language, HTML markup and the model's tokenizer. Newer models may produce more tokens for the same text, so the 4-characters-per-token rule can undercount. With Anthropic each reply is capped at 2,000 output tokens (`max_tokens`), so a long body rewrite can be cut off and still cost the input tokens.

**There is no spending cap in the plugin.** On-save processing and the cron sweep start sending posts as soon as a key is saved (with WordPress AI, as soon as the settings are saved while a text-generation connector is set up). **Optimize everything** can queue up to `cqc_yo_run_max_candidates` posts (default 10000). Before you use it, set a monthly budget limit at your provider.

## How it reads Yoast

Yoast computes the per-check recommendations you see in the editor metabox ("meta description too short", "keyphrase not in introduction") **in JavaScript, in the editor**. Those individual results are **not stored in the database**. Only the final numeric scores are (`_yoast_wpseo_linkdex` for SEO, `_yoast_wpseo_content_score` for readability).

So a server-side plugin cannot read Yoast's literal recommendation text. This plugin instead:

1. Uses the stored Yoast score to decide a post is rated "ok", then
2. Runs **approximations of** some Yoast checks on the server (meta description length and keyphrase, keyphrase in title, introduction and subheadings, keyphrase density, content length, image alt text) to build the issue list the LLM acts on.

The approximations are simple. They are coded in `includes/class-cqc-yo-yoast-reader.php`, and these are the ones most likely to differ from Yoast:

- Title width is estimated at 9 px per character. The title counts as "short" under 240 px and "long" over 600 px.
- A keyphrase in any one H2, H3 or H4 heading counts as "keyphrase in a subheading".
- Keyphrase density is the number of keyphrase matches times the keyphrase's word count, divided by the total word count. It is checked only for posts of 100 words or more, and flagged below 0.5% or above 3%.
- The introduction is the first paragraph, or the first 100 words if there is no paragraph.

When a post is processed on its own (on-save, or a forced run), it also counts as a candidate when the stored readability score is "ok" and body fixes are on (see `is_ok_candidate`). Bulk runs, the background queue and the cron sweep pick posts with `find_candidates`, which selects by SEO score and by a missing focus keyphrase only, so readability does not select a post there. No readability checks are re-implemented, and the model is not given readability findings.

After changes are applied and you next open the post in the editor, Yoast recalculates its own score normally.

## Updating the Yoast dashboard / Posts Overview

Yoast moved scoring to JavaScript in the editor; see [Yoast/wordpress-seo#6168](https://github.com/Yoast/wordpress-seo/issues/6168). A programmatic edit (what this plugin does) therefore does not move the stored score, and the dashboard "Posts Overview" counts, which read Yoast's indexable table (`primary_focus_keyword_score`), keep showing the old "ok" rating until each post is re-opened in the editor.

To bridge that, when the plugin writes changes **live** (Auto mode, or the Dashboard **Apply to live post** button) and **Settings > Yoast dashboard score** is enabled (default on), it:

1. Re-assesses the updated post with the same approximate checks.
2. Computes an **estimated** SEO score from the checks the model was asked to fix (the ones switched on under *What to fix*). The estimate depends on the issues that remain (`estimate_score`). With no high or medium issue left it is 71 or higher ("good"). With a medium issue left it is 41 to 70. With a high issue left (for example the keyphrase missing from the SEO title) it is 1 to 40, which shows red on the dashboard and takes the post out of the candidate window. With no focus keyphrase it is 0. The plugin writes it to `_yoast_wpseo_linkdex`.
3. Syncs Yoast's **indexable** (focus keyphrase and scores) so the dashboard and Posts Overview reflect the change straight away.

Yoast checks the plugin does not run include internal and outbound links, keyphrase length, slug, and previously used keyphrase.

What this means for you: with this setting on, the dashboard can show a post as green, or red, before Yoast has checked it. The green count can drop when posts are reopened in the editor and Yoast scores them for real. A post written as 71 or higher, or as 40 or lower, also leaves the 41 to 70 candidate window, so the plugin will not pick it up again.

- This applies only to posts that are written live. A post the plugin marks **no change** (its checks find nothing actionable, but Yoast may still rate it "ok" for checks the plugin does not run) keeps its existing score.
- In **Draft** mode nothing is written live, so scores are left untouched until you Apply.
- Turn it off under **Settings > Scope & behaviour > Yoast dashboard score** if you want Yoast's editor to be the only thing that sets a score.

## Trade-offs

- **Why not run Yoast's own analysis on the server?** It needs a JavaScript runtime and reliance on Yoast's internal code, which changes between releases. A small PHP re-implementation is easier to ship and test, but it is only an approximation.
- **Why an LLM for the meta description and title, not plain code?** Plain code can only trim or pad text. Writing a description that reads well and puts the keyphrase in a natural place needs a model. The cost is money, a data transfer to a provider, and output you must review (hence Draft mode and the phrase guard).
- **Why write an estimated score into Yoast's own field?** It makes the dashboard match the work done without opening every post. The risk is that the number is ours, not Yoast's, and can be wrong until Yoast recalculates it. That is why it is optional, and it is on by default (`update_yoast_score` is 1 in the defaults). Turn it off if you want Yoast to be the only source of scores.

## API keys & security

Keys are stored in `wp_options`, as most WordPress plugins do, and are obfuscated at rest. This is obfuscation, not a secrets vault, so protect your database.

- The cipher is AES-256-CBC, used only when PHP's OpenSSL functions are available. Otherwise the key is stored as plain base64.
- The cipher key comes from your `AUTH_KEY` and `SECURE_AUTH_SALT` constants. If either is undefined, a fixed built-in seed is used in its place, which anyone with this source code could reproduce.
- If you change `AUTH_KEY` or `SECURE_AUTH_SALT`, saved keys can no longer be decrypted. Re-enter your keys after rotating.
- Leaving a key field blank on save keeps the existing key.

## Tracking table schema

`{prefix}cqc_yo_tracking`: one row per post:

`post_id`, `status` (pending / skipped / optimized / no_change / applied / error), `seo_score_before`, `readability_score_before`, `content_hash`, `focus_keyphrase`, `issues_json`, `changes_json`, `revision_id`, `provider`, `model`, `message`, `assessed_at`, `updated_at`.

The `content_hash` + `status` pair is how duplicate work is avoided: if a post's content is unchanged since it was last handled, it is skipped.

## Uninstall

Deleting the plugin from the Plugins screen runs `uninstall.php`.

**It removes:**

- the options `cqc_yo_settings` (including your API keys), `cqc_yo_db_version`, `cqc_yo_last_cron` and `cqc_yo_run` (the background run),
- the transient `cqc_yo_batch_lock`,
- the `_cqc_yo_pending` post meta (pending changes),
- the tracking table `{prefix}cqc_yo_tracking`,
- the scheduled `cqc_yo_cron_scan`, `cqc_yo_process_single` and `cqc_yo_run_batch` events,
- pending Action Scheduler actions in the `cqc-yo` group, when Action Scheduler is loaded.

**It leaves in place:**

- everything already written to your posts: applied changes, Yoast fields (including any estimated score), and the revisions the plugin created.

Cancel any background run (CQC AI SEO > Bulk Update > **Cancel**) before you deactivate, deploy or roll back. A run left *Running* resumes on the next cron sweep after you reactivate the plugin.

## Notes & limitations

- LLM output is validated (HTML run through `wp_kses_post`, body rejected if it shrinks more than 40%). Only the meta description length is clamped after the model returns (a reply over 160 characters is cut to 156). The SEO title is not clamped. **Review the changes**, especially body edits, before applying. Draft mode exists for exactly this reason.
- Long posts (over 18,000 bytes) get no body rewrite. The body is cut before sending and the model's body reply is not used for them; the other fields still are.
- The dashboard-score sync uses Yoast's internal `Indexable_Repository`, reached through `YoastSEO()->classes`. A Yoast update can break that part. Errors there are swallowed and the postmeta is still written, so the dashboard would just stop updating. The rest of the plugin reads and writes ordinary post meta.
- The plugin cannot make Yoast recompute a score headlessly. The estimated score (see *Updating the Yoast dashboard*) is what the dashboard shows until a post is opened in the editor, when Yoast replaces it with its own value.
- **Run now** sends one post per browser request, with a 400 ms pause between posts. The **background queue** works in server batches (default 5 posts or 20 seconds, set by the `cqc_yo_run_batch_size` and `cqc_yo_run_time_budget` filters).
- There is no handling for HTTP 429 or other rate-limit responses. The client makes one request per call with a 60 second timeout. Any non-2xx reply is returned as an error for that post, with no retry or backoff.
- With the Anthropic provider, the request sets `max_tokens` to 2000. A reply longer than that (for example a full rewrite of a long body) may be cut off, and then the JSON cannot be parsed. The OpenAI and OpenRouter requests set no cap.
- The loopback request that keeps the background queue moving (when Action Scheduler is not available) sets `sslverify` to false by default, so it works with self-signed certificates on the site's own address. Change it with the `cqc_yo_loopback_sslverify` filter.
- A live write (**Apply to live post**, **Apply all** or Auto mode) to a post in the default language triggers re-translation calls and their cost, when the translation plugin is active and **Re-translate on apply** is on.

## File layout

The repository root (the GitHub repository name). The installed plugin folder is `cqc-ai-seo-optimizer`, and it holds only the files `.distignore` does not exclude.

```
cqc-ai-seo-optimizer/              repository root
├── cqc-yoast-optimizer.php        Bootstrap, constants, activation and cron setup
├── uninstall.php                  Cleanup on delete
├── includes/
│   ├── class-cqc-yo-db.php            Tracking table data layer
│   ├── class-cqc-yo-settings.php      Settings defaults, sanitising, key encryption
│   ├── class-cqc-yo-slop-guard.php    AI-style phrase list, prompt rules, scan
│   ├── class-cqc-yo-yoast-reader.php  Reads Yoast meta, approximate on-page checks
│   ├── class-cqc-yo-yoast-writer.php  Estimated score, Yoast postmeta and indexable sync
│   ├── class-cqc-yo-llm-client.php    WordPress AI / OpenAI / OpenRouter / Anthropic client
│   ├── class-cqc-yo-optimizer.php     Core: assess, prompt, validate, apply
│   ├── class-cqc-yo-queue.php         Background run: batches, pause/resume/cancel, Action Scheduler or WP-Cron
│   ├── class-cqc-yo-cron.php          save_post hook and cron sweep
│   ├── class-cqc-yo-admin.php         Settings, Bulk Update, Dashboard, AJAX
│   └── class-cqc-yo-plugin.php        Orchestrator
├── assets/                        admin.js and admin.css
├── tests/                         PHPUnit unit tests, bootstrap and WordPress stubs (dev only)
├── docs/                          Screenshots and docs/RELEASING.md (not shipped in the zip)
└── phpunit.xml.dist               PHPUnit configuration (dev only)
```

## Releases & deploys

Releases are cut by release-please from Conventional Commit messages. Merging the release PR tags the commit, publishes a GitHub Release with `cqc-ai-seo-optimizer.zip`, and deploys the same files to the site's `cqc-ai-seo-optimizer` plugin folder. Merging an ordinary PR deploys nothing. Rollback means running the workflow for an older tag. The full runbook (modes, secrets, the one-time move to the `cqc-ai-seo-optimizer` folder, rollback to 1.7.0, 1.6.0 or 1.5.0, post-deploy checks, failed deploys) is in [docs/RELEASING.md](docs/RELEASING.md).

## Want this set up on your site?

Christopher Queen Consulting sets up, tunes and reviews AI automation like this for small businesses. Book a 30-min call: https://christopherqueenconsulting.com/schedule/

The plugin itself is provided as-is under GPL-2.0-or-later (see [LICENSE](LICENSE)).

## Development

Prerequisites: PHP 7.4+ and [Composer](https://getcomposer.org/) 2.

```bash
composer install          # install dev tooling (PHPCS/WPCS, PHPUnit, Brain Monkey)
composer test             # run the PHPUnit suite
composer test:coverage    # same, with coverage; needs pcov or Xdebug; writes build/coverage.xml
composer phpcs            # WordPress Coding Standards check
composer lint             # php -l on every PHP file
```

CI runs the same checks on every pull request and uploads the coverage report to Codecov from the PHP 8.3 job (pull requests from forks skip the upload).

**Test scope.** These are unit tests that use Brain Monkey stubs. No test runs against a real WordPress or a real Yoast SEO install. Coverage is reported on [Codecov](https://codecov.io/gh/christopherqueenconsulting/cqc-ai-seo-optimizer).
