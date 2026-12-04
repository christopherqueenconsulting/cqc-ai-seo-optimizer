# CQC Yoast SEO Optimizer

[![CI](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/actions/workflows/ci.yml/badge.svg)](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/christopherqueenconsulting/cqc-yoast-optimizer/graph/badge.svg)](https://codecov.io/gh/christopherqueenconsulting/cqc-yoast-optimizer)
[![CodeQL](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/actions/workflows/codeql.yml/badge.svg)](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/actions/workflows/codeql.yml)
[![Semgrep](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/actions/workflows/semgrep.yml/badge.svg)](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/actions/workflows/semgrep.yml)
[![Release](https://img.shields.io/github/v/release/christopherqueenconsulting/cqc-yoast-optimizer)](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/releases)
[![License: GPL v2](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

A WordPress plugin that finds posts Yoast SEO rates **"ok"** (orange) and uses an LLM (OpenAI / OpenRouter / Anthropic) to generate the improvements needed to push them toward **"good"** (green) — improving the meta description, SEO title, focus keyphrase, image alt text, and body content.

Built for **christopherqueenconsulting.com**.

## What it does

- Scans published **posts** whose Yoast SEO score is in the "ok" window (41–70 by default).
- Also targets posts that have **no focus keyphrase** set (off-by-default-able), suggesting one so a later pass can optimise the rest.
- **Polylang aware:** when Polylang is active, only posts in the site's **default language** are targeted (toggle in Settings).
- **Translation refresh:** when changes are applied to the **live** English post and the *CQ Auto Featured Image + AI Translate* plugin is active, the other-language versions are automatically re-translated (fires `do_action('cq_afi_retranslate_post', $post_id)`; toggle in Settings).
- Re-runs a faithful subset of Yoast's own checks on the server to produce a concrete list of issues (see *How it reads Yoast* below).
- Sends the post + issue list to your chosen LLM and asks for targeted fixes.
- Saves the result **as a draft / revision by default** — the live post is never changed until you approve. (You can switch to auto-apply in settings.)
- Tracks every post it has assessed in a custom database table so it never repeats work unnecessarily.

## Features

| Feature | Where |
|---|---|
| **Settings** — API keys for OpenAI, OpenRouter and Anthropic, model per provider, default provider, what to fix, scope, score window, apply mode | Yoast Optimizer → Settings |
| **Preview (dry run)** — pick one post and see exactly what would change; **nothing is written to your site**, but the post text is sent to your LLM provider (see *Data sent to your LLM provider*). Only published posts without a password, of a publicly viewable post type, can be previewed | Yoast Optimizer → Bulk Update |
| **Bulk update (live progress)** — find "ok" posts and process them one by one with a progress bar (keep the tab open) | Yoast Optimizer → Bulk Update → *Run now* |
| **Optimize everything (background)** — queue **all** "ok" candidates and drain them on the server in batches; close the tab and it keeps going | Yoast Optimizer → Bulk Update |
| **Per-run apply mode** — choose Draft or Auto (or "use my Settings default") for a single run, without changing your global setting | Yoast Optimizer → Bulk Update |
| **Bulk apply / discard the review queue** — apply (or discard) **all** pending changes at once, in the background | Yoast Optimizer → Dashboard |
| **On-save processing** — assesses a post a minute after you save it (after Yoast has written its score) | automatic |
| **Cron catch-up** — a scheduled sweep (hourly / twice-daily / daily) picks up posts that changed or were missed, and resumes a stalled background run | automatic |
| **Tracking table** — one row per post with scores, content hash, issues, changes and status, to avoid duplicate work | `{prefix}_cqc_yo_tracking` |
| **Review & apply** — see before/after for each proposed change and apply or discard pending drafts | Yoast Optimizer → Dashboard |

## Screenshots

These were taken on a throwaway demo site: made-up posts about coffee, the free Yoast SEO plugin, and a stubbed LLM reply instead of a real provider. Nothing in them comes from a live site.

**Dashboard.** Counts, the review queue with *Apply all* / *Discard all*, a paused background run, and the history table. One row is expanded to show the proposed changes before they are applied.

![Dashboard with review queue, background run panel and an expanded before/after change](docs/screenshots/dashboard.png)

**AI-style phrase guard.** When the model adds a stock phrase ("delve" here) and the retry does not remove it, the change is held for review with a notice. It is never applied automatically.

![A pending change flagged with "AI-style phrases found: delve (meta description)"](docs/screenshots/dashboard-flagged.png)

**Preview a single post.** A dry run: the issues the server-side checks found, and the before/after the model proposes. Nothing is written to the post.

![Preview of one post: detected issues and proposed SEO title, meta description, alt text and body](docs/screenshots/preview.png)

**Bulk update.** Queue every "ok" post to run in the background, or run them in the tab with a live log.

![Bulk Update page with the background run panel and the live progress log](docs/screenshots/bulk-update.png)

**Settings.** Providers and models, what to fix, the score window, the apply mode, and the guard's extra and allowed phrases.

![Settings page](docs/screenshots/settings.png)

![AI-style phrase guard settings with extra and allowed phrase lists](docs/screenshots/settings-guard.png)

## Install

1. Copy the `cqc-yoast-optimizer` folder into `wp-content/plugins/`.
2. In **Plugins**, activate **CQC Yoast SEO Optimizer**. (Activation creates the tracking table and schedules the cron sweep.)
3. Go to **Yoast Optimizer → Settings**, paste at least one API key (OpenAI is the default provider), set the model, and click **Test**.
4. Choose what to fix and your **apply mode** (Draft is recommended).
5. **Recommended first run:** on **Yoast Optimizer → Bulk Update**, use **Preview a single post** to dry-run one post and confirm the output looks right. Then run **Bulk Update** for a first pass. Once you trust it, switch **Apply mode** to **Auto** in Settings. (Or just let on-save + cron handle posts going forward.)

Requires PHP 7.4+ and WordPress 5.8+. Yoast SEO should be active.

## Apply modes

- **Draft / revision (default & recommended).** The live post is never touched. Body improvements are written as a WordPress **revision** (restore them from the post's *Revisions* screen). Meta/title/keyphrase/alt changes are stored as **pending** and shown on the Dashboard with **Apply** / **Discard** buttons.
- **Auto.** Changes are written to the live post and Yoast fields immediately. A revision of the previous state is saved first so you can undo.

Whenever changes are written live (Auto mode, or the Dashboard **Apply** button), the post's **published date** (`post_date`) and **"last modified" date** (`post_modified`) are left **unchanged** — optimization is a behind-the-scenes SEO edit and never re-dates your posts.

## Optimize everything (background queue)

The **Bulk Update** screen offers two ways to run:

- **Run now (live progress).** Processes candidates one at a time in the browser tab with a live log — good for a quick batch or for testing. The tab must stay open.
- **Queue full optimization (background).** Snapshots **every** "ok" candidate and drains them on the server in small, time-bounded batches. **You can close the tab** — it keeps going. A status panel (on both Bulk Update and the Dashboard) shows progress and lets you **Pause / Resume / Cancel**.

**Per-run apply mode.** Each run uses an apply mode you pick on the page — *Use my Settings default*, *Draft / review*, or *Auto / write live* — so you can do an Auto sweep without permanently changing your global setting.

**Mass apply / discard.** When changes pile up in **Draft** mode, the Dashboard shows a **Review queue** bar with **Apply all** / **Discard all**, which run as a background job too.

**Engine.** If **Action Scheduler** is available (e.g. bundled by WooCommerce or other plugins), the queue uses it to drain batches reliably. Otherwise it falls back to **WP-Cron plus a self-triggering loopback** request so batches keep advancing even on a low-traffic site. Either way, the daily cron sweep also nudges a stalled run back to life. Only one background run is active at a time, and a lock prevents overlapping batches.

Tuning hooks (optional): `cqc_yo_run_batch_size` (default 5 posts/batch), `cqc_yo_run_time_budget` (default 20 s/batch), `cqc_yo_run_max_candidates` (default 10000), `cqc_yo_loopback_sslverify`.

## AI-style phrase guard

Generated copy can read as machine-written: em dashes, "delve", "in today's fast-paced world", "in conclusion" endings. The guard (on by default) reduces that:

- **Prompt rules.** Short writing rules are added to the system prompt: no em dashes, avoid a list of stock phrases, no hype openers, no new rhetorical questions, no summary ending, vary sentence length, plain words.
- **Checks only what the model added.** Each proposed field (meta description, SEO title, body text, image alt text, including alt text inside the body) is compared with its current value. The focus keyphrase is not checked: it is exempt, see below. A phrase is flagged only when it appears more often than before, so the author's own wording is never flagged. A new "?" in the meta description or body is flagged as a rhetorical question.
- **Keyphrase and title are exempt.** A phrase that occurs in the post title or in the current or proposed focus keyphrase is never flagged, because the SEO rules require those words in the title and meta description.
- **Also checked:** alt attributes inside the model's new body HTML; invisible characters (zero-width, soft hyphen) are ignored when matching; question marks inside headings (h1 to h6) are ignored.
- **One retry.** If something is flagged, the model is asked once more for the same JSON without those phrases. The retry is used only if it has fewer flags than the first answer; otherwise the first answer is kept. When a retry runs, the post's tracking message says "Retried once for AI-style phrases."
- **Flagged changes never auto-apply.** If flags remain, the change is saved as a draft even when the run is in Auto mode, and the Dashboard and preview show an "AI-style phrases found" notice. The single **Apply** button still works once you have checked the wording. Bulk **Apply all** skips flagged rows and reports how many it skipped. Flags are stored with each pending change. If you switch the guard off, **Apply all** applies flagged changes too.

**Settings** (Yoast Optimizer > Settings): switch the guard on or off, add your own phrases to flag (one per line), and list phrases to allow (one per line). Allowed phrases are removed from the built-in and extra lists, ignoring case, so they are neither flagged nor named in the prompt.

**Filter.** Developers can change the list with the `cqc_yo_slop_phrases` filter, which receives and returns an array of strings (matching is case-insensitive and on word boundaries). It runs after the allow list. Phrases that are not valid UTF-8 are skipped. Put filter code in an mu-plugin (for example `wp-content/mu-plugins/cqc-yo-phrases.php`) so a theme change does not remove it:

```php
add_filter( 'cqc_yo_slop_phrases', function ( $phrases ) {
	$phrases[] = 'best-in-class';
	return array_diff( $phrases, array( 'moreover' ) );
} );
```

This makes copy read less machine-written to people. It is not designed to defeat AI-detection tools, and a clean result does not mean the text is good, so keep reviewing drafts.

## Upgrading to 1.6.0 (the first release with the guard)

Version 1.6.0 adds the AI-style phrase guard, and it is **on by default for existing installs**. After you upgrade:

- Auto runs hold a flagged post as a draft instead of writing it live.
- A flagged post costs up to 2 LLM calls (the first answer plus one retry). This also applies to **Preview**.
- Changes that were already pending before the upgrade were never scanned. They carry no flags, and **Apply all** applies them as before.
- To switch it off, untick **AI-style phrase guard** under Yoast Optimizer > Settings. The prompt rules, the retry and the draft hold stop. Bulk **Apply all** then also applies changes that were flagged earlier.

1.6.0 also limits which posts are sent to the LLM (see *Data sent to your LLM provider*):

- **Preview** by post ID no longer works for drafts, pending, scheduled, private or password-protected posts.
- A scheduled post is picked up once it publishes: by the next cron sweep, or on save when **Assess a post shortly after it is saved** is on in Settings.
- Pending changes for a post that is no longer published and public, or that now has a password, are not applied, by **Apply** or by **Apply all**. Discard them on the Dashboard, or publish the post again first.

## Data sent to your LLM provider

Every run, and every **Preview**, sends data to the provider you chose (OpenAI, OpenRouter or Anthropic): the post title, the Yoast SEO fields (focus keyphrase, SEO title, meta description), the list of detected issues, the image list with alt text, and the post body up to 18,000 characters. Each Preview and each run sends it once, or twice when the guard retries. A Preview followed by a run can therefore send a post up to four times, and every further Preview or re-run (a forced run, or a run after the post is saved) sends it again. The extra phrases you add in Settings are included in the prompt as part of the writing rules (allowed phrases are removed from it). Check your provider's retention and data-processing terms (DPA) before you use the plugin on content that must stay private.

**Which posts can be sent.** From 1.6.0, only published posts without a password, of a post type that is publicly viewable, are ever sent: bulk runs, the background queue, the cron sweep, on-save processing and **Preview** all skip drafts, pending, scheduled, private and password-protected posts. The check is post status, password and post type only: content that a membership or paywall plugin hides on a published, password-free post is still sent, so leave those post types out of scope. The plugin sends no attribution headers to OpenRouter, so OpenRouter does not list your site as an app. The post body and the image list sent for analysis still contain your site's URLs (image addresses and links).

## How it reads Yoast (important)

Yoast computes the per-check recommendations you see in the editor metabox ("meta description too short", "keyphrase not in introduction", etc.) **in JavaScript, in the editor**. Those individual results are **not stored in the database** — only the final numeric scores are (`_yoast_wpseo_linkdex` for SEO, `_yoast_wpseo_content_score` for readability).

So a server-side plugin cannot read Yoast's literal recommendation text. This plugin instead:

1. Uses the stored Yoast score to decide a post is "ok" rated, then
2. **Re-implements the most impactful Yoast checks on the server** (meta description length & keyphrase, keyphrase in title/intro/subheadings, keyphrase density, content length, image alt text) to build the concrete issue list the LLM acts on.

These checks mirror Yoast's documented thresholds. After changes are applied and you next open the post (or the cron re-reads it), Yoast recalculates its own score normally.

## Updating the Yoast dashboard / Posts Overview

Yoast's SEO score is computed **only in JavaScript in the editor** — there is no supported server-side recompute ([Yoast deprecated the PHP path in 10.0 and declined to add one](https://github.com/Yoast/wordpress-seo/issues/6168)). A programmatic edit (what this plugin does) therefore does **not** move the score, and the dashboard "Posts Overview" counts (which read Yoast's **indexable table**, `primary_focus_keyword_score`) keep showing the old "ok" rating until each post is re-opened in the editor.

To bridge that, when the plugin writes changes **live** (Auto mode, or the Dashboard **Apply** button) and **Settings → Yoast dashboard score** is enabled (default on), it:

1. Re-assesses the updated post with the same faithful subset of Yoast's checks,
2. Derives a **conservative estimated** SEO score — only "good" (71+) when no high/medium issues remain — and writes it to `_yoast_wpseo_linkdex`, and
3. Syncs Yoast's **indexable** (focus keyphrase + scores) so the dashboard and Posts Overview reflect the change immediately.

The estimate is reconciled to Yoast's exact value the next time the post is opened in the editor. Notes:

- This only applies to posts that are actually written live. Posts the plugin marks **no change** (our checks find nothing actionable, but Yoast may still rate them "ok" for checks we don't reimplement) keep their existing score.
- In **Draft** mode nothing is written live, so scores are left untouched until you Apply.
- Turn it off under **Settings → Scope & behaviour → Yoast dashboard score** if you prefer Yoast's editor to be the only thing that ever sets a score.

## API keys & security

Keys are stored in `wp_options` (as every plugin storing credentials must) and are lightly obfuscated at rest using AES derived from your WordPress salts. This is obfuscation, not a secrets vault — protect your database and use a strong, unique `wp-config.php` salt set. Leaving a key field blank on save keeps the existing key.

## Tracking table schema

`{prefix}_cqc_yo_tracking` — one row per post:

`post_id`, `status` (pending / skipped / optimized / no_change / applied / error), `seo_score_before`, `readability_score_before`, `content_hash`, `focus_keyphrase`, `issues_json`, `changes_json`, `revision_id`, `provider`, `model`, `message`, `assessed_at`, `updated_at`.

The `content_hash` + `status` pair is how duplicate work is avoided: if a post's content is unchanged since it was last handled, it is skipped.

## Uninstall

Deleting the plugin from the Plugins screen runs `uninstall.php`, which drops the tracking table, removes options and pending-change meta, and clears the cron.

## File layout

```
cqc-yoast-optimizer/
├── cqc-yoast-optimizer.php        Bootstrap, constants, activation/cron setup
├── uninstall.php                  Full cleanup on delete
├── phpunit.xml.dist               PHPUnit configuration (dev only)
├── tests/                         PHPUnit unit tests, bootstrap and WordPress stubs (dev only)
├── includes/
│   ├── class-cqc-yo-plugin.php        Orchestrator
│   ├── class-cqc-yo-db.php            Tracking table data layer
│   ├── class-cqc-yo-settings.php      Settings + key obfuscation
│   ├── class-cqc-yo-yoast-reader.php  Reads Yoast meta + server-side checks
│   ├── class-cqc-yo-llm-client.php    OpenAI / OpenRouter / Anthropic client
│   ├── class-cqc-yo-optimizer.php     Core: assess → prompt → apply
│   ├── class-cqc-yo-slop-guard.php    AI-style phrase list, prompt rules, scan
│   ├── class-cqc-yo-cron.php          save_post hook + cron sweep
│   └── class-cqc-yo-admin.php         Settings, bulk update, dashboard, AJAX
└── assets/
    ├── admin.js
    └── admin.css
```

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

## Releases & deploys

Releases are cut by [release-please](https://github.com/googleapis/release-please) from [Conventional Commit](https://www.conventionalcommits.org/) messages. The commit type decides, not the scope: `feat:` (including `feat(ci):`) gives a minor version and `fix:` a patch. `ci:`, `test:`, `docs:` and `chore:` do not release.

1. Every merge to `main` updates one open **release PR**. It bumps the version in the plugin header, `CQC_YO_VERSION` and `version.txt`, and writes `CHANGELOG.md`. It can stay open while changes collect. Merge it when you want to ship.
2. Merging the release PR tags the commit (`vX.Y.Z`) and publishes a GitHub Release. The same workflow run then lints the shipped PHP, attaches `cqc-yoast-optimizer.zip` (built from `.distignore`), and deploys those files to the site.

Merging a normal PR to `main` does not deploy anything.

**Prerequisites.**

- Deploy secrets, set on the `production` environment (*Settings > Environments > production*), which allows deployments from `main` only:
  - `SFTP_SSH_KEY`: private key for the deploy user.
  - `SFTP_HOST`: the server.
  - `SFTP_PORT`: the SSH port.
  - `SFTP_USER`: the deploy user.
  - `SFTP_REMOTE_PATH`: the plugin's folder on the server. It must end in `/wp-content/plugins/cqc-yoast-optimizer` (a trailing slash is allowed), or the deploy stops at *Check the deploy target*.
- In *Settings > Actions > General*, "Allow GitHub Actions to create and approve pull requests" must be on, so release-please can open its PR. The release PR is opened by the workflow token, so its CI runs wait for **Approve workflows to run** on the PR. Approve them and merge once they are green. Alternatively, add a `RELEASE_DISPATCH_TOKEN` **repository** secret (a fine-grained token limited to this repository with Contents and Pull requests write access, since release-please pushes its branch, opens the PR and creates the tag and release). Then CI runs on the release PR without the approval step, and the setting above is no longer needed.

**Manual deploy or rollback.** Run the *Release & Deploy* workflow from the Actions tab on `main`. Give it an existing release tag and a mode:

- `dry-run` (default): rsync reports what would change on the site and writes nothing there.
- `deploy`: deploys that tag. Deploying an older tag is the rollback.
- `package-only`: rebuilds the zip and replaces the release asset, with no deploy.

In `dry-run` and `deploy` mode the zip is uploaded only if the release has none yet. Only a tag whose commit is on `main` is accepted. The deploy runs in the `production` environment, which accepts runs from `main` (repository admins can bypass that rule). A tag with no GitHub Release cannot be deployed this way. No workflow creates a release for versions before this flow existed. After this workflow first merges, a maintainer creates GitHub Release `v1.5.0` by hand (*Releases > Draft a new release*, new tag `v1.5.0`, target the merge commit on `main`, then **Publish release**; a saved draft does not create the tag) and runs this workflow for `v1.5.0` in `package-only` mode to attach the zip. That release is the first rollback target.

**Release tags.** A repository ruleset stops `v*` tags from being moved or deleted. Repository admins can bypass it.

**If a deploy fails.** A push to `main` does not retry it. If rsync stopped mid-transfer, the plugin folder may hold a mix of old and new files until a deploy succeeds. Dispatch the workflow with the new tag in `deploy` mode. Use **Re-run failed jobs** only if no newer release has deployed since, because re-running an older run deploys its older tag. A deploy that shows as *cancelled* was cancelled by hand or replaced by a newer queued run, so check that a later deploy succeeded. Logs are in that run. When the deploy job succeeds, the run summary names the mode, tag and commit. The successful deploy in `deploy` mode, or from a release merge, that finished last (newest finish time, not newest start) is the version on the site. Dry runs write nothing. The *production* environment page lists these runs too, including dry runs, under the workflow's own commit.

**Database changes.** A rollback replaces the plugin files only. If a future version changes the tracking-table schema (`CQC_YO_DB::DB_VERSION`), rolling back does not undo it.

## Notes & limitations

- LLM output is validated (lengths clamped, HTML run through `wp_kses_post`, body rejected if it shrinks more than 40%), but **review the changes** — especially body edits — before applying. Draft mode exists for exactly this reason.
- The plugin does not call any Yoast internals, so it is resilient to Yoast updates, but it also cannot force Yoast to recompute a score headlessly. Scores refresh when the post is opened in the editor.
- Bulk processing runs one post per request from the browser with a short delay to stay within typical PHP/API rate limits.
