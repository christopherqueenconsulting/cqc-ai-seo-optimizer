# Configuration

This page covers every setting of CQC AI SEO Optimizer and the tools on its admin screens. For a first setup, start with *Quick setup* in the [README](../README.md#quick-setup).

The plugin adds a **CQC AI SEO** menu with three screens: **Dashboard**, **Bulk Update** and **Settings**.

## Settings reference

All settings are on **CQC AI SEO > Settings**. Defaults are in `CQC_YO_Settings::defaults()` (`includes/class-cqc-yo-settings.php`).

### AI providers

| Setting | Default | Notes |
|---|---|---|
| Default provider | WordPress AI when the site supports it, else OpenAI | The provider every run uses. Sites with saved settings keep their saved provider. |
| WordPress AI (Connectors) | Model left empty | WordPress 7.0 or later with AI features on. The request goes to the provider set up under **Settings > Connectors**. You can name a preferred model; WordPress uses it when a connector offers it and otherwise picks one. Nothing is sent through it until the plugin settings are saved once. |
| OpenAI, OpenRouter, Anthropic | No key | Paste an API key and set a model. Leaving a key field blank on save keeps the existing key. |
| Model | Older built-in names | The built-in model names are older defaults. Enter a current model from your provider. |

**Test** next to a provider sends a short request with no post content.

### What to fix

| Setting | Default | Notes |
|---|---|---|
| Meta description | On | |
| SEO title | On | |
| Focus keyphrase | On | Needed for *Missing keyphrases* below. |
| Image alt text | On | When on, a separate list of image URLs and their current alt text is also sent. The body, which is always sent, already holds them. |
| Body content | On | Posts over 18,000 bytes never get a body rewrite. See [HOW-IT-WORKS.md](HOW-IT-WORKS.md#notes-and-limits). |

### Scope and behavior

| Setting | Default | Notes |
|---|---|---|
| Post types | Posts | The list shows every public post type, including Media. Media items are never processed: they are stored with the status `inherit`, and the plugin only picks posts with the status `publish`. |
| "OK" score window | 41 to 70 | Yoast SEO score range that makes a post a candidate. |
| Missing keyphrases | On | Also targets posts with no focus keyphrase, so a keyphrase can be suggested. Such posts usually score 0 and fall outside the window. |
| Language (Polylang) | On | Only shown while Polylang is active. Targets posts in the site's default language only. |
| Re-translate on apply | On | Only shown while the author's companion translation plugin is active. See *Translation refresh* below. |
| Apply mode | Draft | See *Apply modes*. |
| Yoast dashboard score | On | See *Yoast dashboard score*. |
| AI-style phrase guard | On | Plus lists of extra and allowed phrases. See *AI-style phrase guard*. |
| On save | On | Assesses a post about a minute after it is saved, after Yoast has written its score. |
| Cron sweep | Daily, 15 posts per run | Hourly, twice daily or daily; 1 to 100 posts per run. The sweep cannot be turned off here, only by deactivating the plugin. |
| Logging | On | Records a summary of each cron run. Writes errors raised by other plugins' save and update hooks during a live write to the PHP error log, with the hook name and message. |

When the Polylang or Re-translate row is hidden, its saved value is kept, not reset.

Each settings save reschedules the sweep to run about 5 minutes later.

## Apply modes

**Draft (default).** The live post is not touched.

- A body change is saved as a WordPress revision. Restore it from the post's **Revisions** screen.
- Meta description, SEO title, focus keyphrase and alt text changes are stored as pending. They appear on the Dashboard with **Apply to live post** and **Discard**.

**Auto.** Changes are written to the live post and its Yoast fields at once.

- When WordPress revisions are on, a revision of the previous state is saved first, so you can undo.
- With revisions off (`WP_POST_REVISIONS`), there is no undo point.

Any live write (Auto mode, **Apply to live post** or **Apply all**) leaves the post's published date (`post_date`) and last modified date (`post_modified`) unchanged.

A change flagged by the phrase guard is saved as a draft even in Auto mode.

## Bulk Update screen

**Preview a single post.** A dry run on one post. It shows the issues found and the proposed before and after. Nothing is written to the site or the Dashboard, but the post is sent to your provider. Only published, password-free posts of a viewable post type can be previewed. A post with no detected issues makes no model call.

**Run now (live progress).** Processes candidates one at a time in the browser tab, with a live log and a 400 ms pause between posts. Keep the tab open.

**Queue full optimization (background).** Takes a snapshot of every candidate and works through it on the server in small batches. You can close the tab. A status panel on Bulk Update and on the Dashboard shows progress, with **Pause**, **Resume** and **Cancel**.

**Per-run apply mode.** Each run can use *Use my Settings default*, *Draft / review* or *Auto / write live*, without changing the Settings value.

### Background queue engine

- If Action Scheduler is loaded (WooCommerce and other plugins bundle it), the queue uses it.
- Otherwise it uses WP-Cron plus a loopback request to your own site, so batches keep moving on a low-traffic site.
- The cron sweep also restarts a stalled run.
- Only one background run is active at a time. A lock stops batches from overlapping.

Cancel any background run before you deactivate, deploy or roll back. A run left *Running* resumes on the next cron sweep after the plugin is active again.

### Tuning filters

| Filter | Default | Effect |
|---|---|---|
| `cqc_yo_run_batch_size` | 5 | Posts per background batch. |
| `cqc_yo_run_time_budget` | 20 | Seconds per background batch. |
| `cqc_yo_run_max_candidates` | 10000 | Most posts one background run queues. |
| `cqc_yo_loopback_sslverify` | `false` | SSL check on the loopback request. Off by default so it works with a self-signed certificate on the site's own address. |

**Cost.** A background run queues every candidate, up to `cqc_yo_run_max_candidates`. The plugin has no spending cap. Set a monthly budget limit at your provider before you start one.

## Dashboard

- Counts, the background run panel and the history table, one row per post.
- **Review queue:** when changes pile up in Draft mode, **Apply all** and **Discard all** run as a background job.
- **Apply all** skips changes the phrase guard flagged and reports how many it skipped. Apply those one at a time with **Apply to live post** after you check the wording.
- Pending changes for a post that is no longer published and public, or now has a password, are not applied. Discard them, or publish the post again first.

## AI-style phrase guard

Generated copy can read as machine-written: em dashes, "delve", "in conclusion" endings. The guard is on by default.

- **Prompt rules.** Short writing rules go into the system prompt: no em dashes, avoid a list of stock phrases, no hype openers, no new rhetorical questions, no summary ending, vary sentence length, use plain words.
- **Checks only what the model added.** Each proposed field is compared with its current value: meta description, SEO title, body text and image alt text, including alt text inside the body. A phrase is flagged only when it appears more often than before, so the author's own wording is never flagged. A new "?" in the meta description or body counts as a rhetorical question.
- **Exempt words.** A phrase in the post title or in the current or proposed focus keyphrase is never flagged. The focus keyphrase field itself is not checked.
- **Matching.** Invisible characters (zero-width, soft hyphen) are ignored. Question marks inside headings (h1 to h6) are ignored.
- **One retry.** If something is flagged, the model is asked once more for the same reply without those phrases. The retry is kept only if it has fewer flags. When a retry runs, the tracking message says "Retried once for AI-style phrases."
- **No automatic live write.** If flags remain, the change is saved as a draft, even in Auto mode, with an "AI-style phrases found" notice. If you turn the guard off, **Apply all** applies flagged changes too.

**Phrase lists.** Add phrases to flag, one per line. List phrases to allow, one per line. Allowed phrases are removed from the built-in and extra lists, ignoring case, so they are neither flagged nor named in the prompt. Extra phrases are sent to the provider as part of the prompt.

**Filter.** `cqc_yo_slop_phrases` receives and returns an array of strings. It runs after the allow list. Matching ignores case and uses word boundaries. Phrases that are not valid UTF-8 are skipped. Put filter code in an mu-plugin (for example `wp-content/mu-plugins/cqc-yo-phrases.php`) so a theme change does not remove it:

```php
add_filter( 'cqc_yo_slop_phrases', function ( $phrases ) {
	$phrases[] = 'best-in-class';
	return array_diff( $phrases, array( 'moreover' ) );
} );
```

The guard makes copy read less machine-written to people. It is not built to defeat AI-detection tools. A clean result does not mean the text is good, so keep reviewing drafts.

## Yoast dashboard score

Yoast scores a post in JavaScript, in the editor ([Yoast/wordpress-seo#6168](https://github.com/Yoast/wordpress-seo/issues/6168)). An edit made in code does not change the stored score. So the Yoast dashboard and Posts Overview keep showing "ok" until each post is opened in the editor.

When the plugin writes a change live and **Yoast dashboard score** is on, it:

1. Re-checks the updated post with the same approximate checks.
2. Writes an estimated SEO score to `_yoast_wpseo_linkdex`, based on the issues that remain among the checks switched on under *What to fix*:
   - no high or medium issue left: 71 or higher ("good");
   - a medium issue left: 41 to 70;
   - a high issue left, such as the keyphrase missing from the SEO title: 1 to 40;
   - no focus keyphrase: 0.
3. Syncs Yoast's indexable (focus keyphrase and scores), so the dashboard updates at once.

What this means:

- The dashboard can show a post as green, or red, before Yoast has checked it. Yoast replaces the value the next time the post is opened in the editor, so the green count can drop.
- A post written as 71 or higher, or 40 or lower, leaves the 41 to 70 window, so the plugin will not pick it again.
- Only live writes change the score. In Draft mode scores stay as they are until you apply. A post marked "no change" keeps its score.
- Turn it off if you want Yoast's editor to be the only source of scores.

## Translation refresh

When a change is written live to a published post in the default language, and **Re-translate on apply** is on, the plugin fires `do_action( 'cq_afi_retranslate_post', $post_id )`. A translation plugin that listens on that action can re-translate the other language versions. With no listener the action does nothing.

The setting row appears only while the author's companion translation plugin is active (detected by the class `CQ_Auto_Featured_Image_AI_Translate`). That plugin is not published in this repository. A hidden row keeps its saved value, so the action still fires for any other plugin that listens on it. The listener's calls, costs and data disclosures are its own.

## API key storage

Keys for OpenAI, OpenRouter and Anthropic are stored in `wp_options` (option `cqc_yo_settings`), obfuscated at rest. This is obfuscation, not a secrets vault, so protect your database.

- The cipher is AES-256-CBC, used only when PHP's OpenSSL functions are available. Otherwise the key is stored as plain base64.
- The cipher key comes from your `AUTH_KEY` and `SECURE_AUTH_SALT` constants. If either is undefined, a fixed built-in seed is used, which anyone with this source code could reproduce.
- If you change `AUTH_KEY` or `SECURE_AUTH_SALT`, saved keys can no longer be decrypted. Enter them again.
- With WordPress AI, this plugin stores no key. WordPress keeps connector keys under **Settings > Connectors**.

## Uninstall

Deleting the plugin from the **Plugins** screen runs `uninstall.php`.

It removes:

- the options `cqc_yo_settings` (including your API keys), `cqc_yo_db_version`, `cqc_yo_last_cron` and `cqc_yo_run`;
- the transient `cqc_yo_batch_lock`;
- the `_cqc_yo_pending` post meta (pending changes);
- the tracking table `{prefix}cqc_yo_tracking`;
- the scheduled `cqc_yo_cron_scan`, `cqc_yo_process_single` and `cqc_yo_run_batch` events;
- pending Action Scheduler actions in the `cqc-yo` group, when Action Scheduler is loaded.

It leaves everything already written to your posts: applied changes, Yoast fields (including any estimated score) and the revisions the plugin made.

Deactivating the plugin only clears the scheduled sweep. Settings and the tracking table stay.

## Multisite

There are no network-wide settings. Each site has its own settings, tracking table, history and sweep.

- Activation schedules the sweep for the site it runs in. On a network activation that is the main site. Another site schedules its own sweep when its plugin settings are first saved.
- `uninstall.php` runs once, in the context of the screen it is deleted from. On multisite, **Delete** is offered only in Network Admin, so it removes the main site's data only. Other sites keep their options and tables.
- **Enable auto-updates** for the plugin is set in **Network Admin > Plugins**.
