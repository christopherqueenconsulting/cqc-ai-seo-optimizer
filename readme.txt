=== CQC AI SEO Optimizer ===
Contributors: frostbyte07
Tags: seo, yoast, ai, meta description, alt text
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Release-please: x-release-please-start-version
Stable tag: 1.8.2
Release-please: x-release-please-end
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Drafts SEO fixes for posts Yoast SEO rates "ok", using WordPress AI or your OpenAI, OpenRouter or Anthropic key. By default, changes wait for review.

== Description ==

CQC AI SEO Optimizer finds published posts that Yoast SEO rates "ok" (orange) and uses a large language model to draft fixes that should move them toward "good" (green): the meta description, SEO title, focus keyphrase, image alt text and body content.

You choose how the model is reached:

* **WordPress AI (Connectors)**, on WordPress 7.0 or later. The plugin uses the WordPress AI Client, which sends the request to the AI provider set up for the whole site under **Settings > Connectors** (through an AI provider plugin, for example for OpenAI, Anthropic or Google). No API key is entered in this plugin. On a new install this is the default when the site supports it.
* **OpenAI, OpenRouter or Anthropic directly**, with your own API key saved in this plugin. Use this on WordPress versions before 7.0, or for OpenRouter, which has no WordPress connector.

The plugin does not include a model or an account, and it does not set a spending limit. Set a budget limit at your provider before you run it on many posts.

**Not affiliated with Yoast.** This plugin is an independent project. It is not affiliated with, sponsored by or endorsed by Yoast or the Yoast SEO plugin. It works with Yoast SEO, which must be active.

**What it does**

* Scans published items of the post types you choose whose Yoast SEO score is in the "ok" window (41 to 70 by default). Posts with no focus keyphrase can be included too, so a keyphrase can be suggested.
* Runs approximations of some of Yoast's on-page checks on the server to build a list of issues, because Yoast computes its per-check advice in the editor and does not store it.
* Sends the post and the issue list to your chosen provider and asks for targeted fixes.
* Saves the result as a draft or revision by default. The live post is not changed until you approve. You can switch to auto-apply in Settings.
* Bulk update with live progress, a background "optimize everything" queue you can pause, resume or cancel, and bulk apply or discard of the review queue.
* Preview: a dry run on one post. Nothing is written to your site, but the post text is sent to your provider.
* On-save processing and a scheduled sweep (hourly, twice daily or daily) that pick up posts that changed or were missed.
* A tracking table records what has been processed so unchanged posts are not sent again.
* An AI-style phrase guard (on by default) that asks the model to avoid stock phrases, checks the text it adds, retries once, and never applies flagged changes automatically.
* Optional Polylang support (default language only) and an optional re-translate hook for a companion translation plugin.

**What it does not promise**

* It works on Yoast's on-page checks only. It makes no promise about search rankings or traffic.
* The checks are approximations of Yoast's, so a post the plugin considers fixed can still be rated "ok" by Yoast.
* Review the changes, especially body edits, before you apply them.

**Cost.** The plugin does not know or show provider prices. A post is sent once, or twice when the phrase guard asks for a retry. A body longer than 18,000 bytes is cut before sending, and for such a post the model's body rewrite is not used.

== External services ==

This plugin sends data to a third-party large language model (LLM) service to generate its suggestions. It uses **one** provider at a time: the default provider you pick in Settings. Which provider is used, and the model, is your choice, and your use of the service is covered by that provider's terms.

* **WordPress AI (Connectors).** The plugin hands the request to the WordPress AI Client in WordPress core, which sends it to whichever AI provider the site owner set up under Settings > Connectors, with the key stored there. The plugin does not pick or contact that provider itself. If you name a preferred model, WordPress uses it when a connector offers it and otherwise picks another model that supports the request. Nothing is sent this way until the plugin's settings have been saved at least once.
* **OpenAI, OpenRouter or Anthropic directly.** The plugin calls that provider's API with the API key you save in Settings. It cannot connect to a direct provider until you save a key for it.

**What is sent.** For each post that is processed:

* the post title;
* the Yoast SEO fields: focus keyphrase, SEO title and meta description (when no SEO title is set, the title the post would show is sent instead);
* the list of issues the plugin detected;
* the list of images in the post, with each image's URL and current alt text (only when the image alt text fix is on);
* the post body, cut at 18,000 bytes, and its word count;
* fixed instructions, and any extra phrases you add under the AI-style phrase guard in Settings.

Only posts that are published, publicly viewable and not password protected are sent. Drafts, pending, scheduled and private posts, and password-protected posts, are never sent. The check is made on post status, password and post type only. Content that a membership or paywall plugin hides on a published post without a password is still sent, so leave those post types out of the plugin's scope. Any personal data inside a post goes to the provider with it.

**When it is sent.**

* When you run a bulk update from the Bulk Update screen ("Run now").
* When the background queue ("Queue full optimization") processes posts.
* When the scheduled sweep (WP-Cron) processes posts that changed or were missed. This starts as soon as an API key is saved, or, with WordPress AI, as soon as the settings are saved while a connector that supports text generation is set up. It runs daily by default, and the batch size is at least one post.
* When a post is saved and "Assess a post shortly after it is saved" is on (it is on by default). The post is assessed about a minute after the save.
* When you click Preview on a single post. Preview sends the post you pick, whatever the post-type and language scope settings.
* When you click Test next to a provider in Settings. This sends a short test request that contains no post content.

Each run sends a post once, or twice when the phrase guard asks for a retry.

**Providers.** The plugin sends data only to the provider you configure:

* WordPress AI (Settings > Connectors): the provider the site owner connected there, under that provider's own terms and privacy policy. The connector plugins for OpenAI and Anthropic reach the same services listed below.
* OpenAI (api.openai.com)
    * Services agreement (API terms): https://openai.com/policies/services-agreement/
    * Privacy policy: https://openai.com/policies/privacy-policy/
* OpenRouter (openrouter.ai), which routes the request to the model you name
    * Terms of service: https://openrouter.ai/terms
    * Privacy policy: https://openrouter.ai/privacy
* Anthropic (api.anthropic.com)
    * Commercial terms: https://www.anthropic.com/legal/commercial-terms
    * Privacy policy: https://www.anthropic.com/legal/privacy

With the companion translation plugin active and "Re-translate on apply" on, live changes are handed to that plugin, whose own disclosures apply.

The plugin sends no attribution headers to OpenRouter, so OpenRouter does not list your site as an app.

Besides the provider you choose, the plugin sends one kind of request on its own: a loopback request to your own site that keeps the background queue moving when Action Scheduler is not available. It does not leave your site.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the Plugins screen in WordPress.
2. Activate **CQC AI SEO Optimizer** under Plugins. Activation creates the tracking table and schedules the cron sweep.
3. Read the **External services** section above. Once a key is saved (or, with WordPress AI, once the settings are saved), on-save processing (on by default) and the cron sweep (daily by default) start sending posts on their own. The sweep cannot be switched off in Settings, only by deactivating the plugin.
4. Go to **CQC AI SEO > Settings**. To use WordPress AI (WordPress 7.0 or later), set up an AI provider under **Settings > Connectors**, choose **WordPress AI (Connectors)**, and save. Otherwise choose a direct provider, paste its API key and set the model. Then click **Test**. Models named in the plugin are examples, so choose a current model from your provider.
5. Choose what to fix and the apply mode. Draft is recommended.
6. On **CQC AI SEO > Bulk Update**, use **Preview a single post** to dry-run one post before you run a bulk update.

Requires WordPress 5.8 or later and PHP 7.4 or later. Yoast SEO must be active.

== Frequently Asked Questions ==

= Do I need Yoast SEO? =

Yes. The plugin reads Yoast's stored scores and fields and writes to them. It shows a notice on its own screens when Yoast SEO is not active.

= Is this plugin from Yoast? =

No. It is an independent plugin and is not affiliated with or endorsed by Yoast.

= Does it change my live posts without asking? =

Not by default. In Draft mode the live post is never touched. Body changes are saved as a WordPress revision, and other changes wait on the Dashboard with Apply and Discard buttons. If the post is edited after the changes were generated, Apply refuses them so your edits are not overwritten; discard them and optimize the post again. In Auto mode changes are written to the live post, and a revision of the previous state is saved first when WordPress revisions are enabled. The published date and last modified date are left unchanged.

= Can it use the AI provider set up in WordPress? =

Yes, on WordPress 7.0 or later. Choose **WordPress AI (Connectors)** in Settings. The plugin then uses the WordPress AI Client, which sends the request to the provider set up under Settings > Connectors, so no API key is entered in this plugin. If no connector there supports text generation, the plugin says so and sends nothing. On older WordPress versions the option is shown as not available, and you use OpenAI, OpenRouter or Anthropic with your own key instead.

= Which posts are sent to the AI provider? =

Only published, publicly viewable posts without a password. See the External services section for exactly what is sent and when.

= How much will it cost? =

The plugin has no spending cap and does not know your provider's prices. Check your provider's current pricing, and set a monthly budget limit at your provider before you queue many posts.

= Where is my API key stored? =

For OpenAI, OpenRouter and Anthropic: in the WordPress options table, obfuscated at rest (AES-256-CBC when PHP's OpenSSL functions are available). This is obfuscation, not a secrets vault, so protect your database. If you change the `AUTH_KEY` or `SECURE_AUTH_SALT` constants, enter your keys again. With WordPress AI, this plugin stores no key: WordPress keeps the connector keys under Settings > Connectors.

= What is the AI-style phrase guard? =

It asks the model to avoid stock phrases and em dashes, and checks only the text the model added. If a phrase is flagged, it retries once. If the change is still flagged, it is saved as a draft for review, even in Auto mode. You can switch it off or edit its phrase lists in Settings.

= Will Yoast show the new score? =

Yoast recomputes its own score in the editor. When changes are written live and "Yoast dashboard score" is on (the default), the plugin writes an estimated score so the dashboard reflects the work. Yoast replaces it with its own value the next time the post is opened in the editor. Turn the setting off if you want Yoast to be the only source of scores.

= What does uninstall remove? =

Deleting the plugin from the Plugins screen removes:

* the options `cqc_yo_settings` (including your API keys), `cqc_yo_db_version`, `cqc_yo_last_cron` and `cqc_yo_run` (the background run);
* the transient `cqc_yo_batch_lock`;
* the `_cqc_yo_pending` post meta (pending changes);
* the tracking table `{prefix}cqc_yo_tracking`;
* the scheduled `cqc_yo_cron_scan`, `cqc_yo_process_single` and `cqc_yo_run_batch` events;
* pending Action Scheduler actions in the `cqc-yo` group, when Action Scheduler is loaded.

Changes already written to your posts, Yoast fields (including any estimated score), and the revisions the plugin created, stay.

== Screenshots ==

1. Dashboard with the review queue, the background run panel and an expanded before/after change.
2. A pending change held for review because the AI-style phrase guard flagged a phrase.
3. Preview of one post: the detected issues and the proposed SEO title, meta description, alt text and body.
4. Bulk Update page with the background run panel and the live progress log.
5. Settings: provider keys and models, what to fix, post types, score window and apply mode.
6. Settings: AI-style phrase guard with extra and allowed phrase lists.

== Changelog ==

= 1.8.2 =

* Fix: Apply refuses a pending change when the post was edited after the change was drafted, so it can no longer overwrite later edits. A change with nothing left to write is recorded as no change and leaves the post alone.
* Fix: a slow batch keeps its background-run lock until it finishes, so a second run cannot start on the same posts.
* Fix: a failing save hook from another plugin no longer stops a run; the post is recorded as an error.
* Fix: posts that keep failing are retried with a growing delay and stop after 5 tries at the same content.
* Fix: a Cancel or Pause during the last post of a batch is no longer lost.
* Change: per-post actions also check that the user can edit that post.
* Change: the tracking table gains an attempts column, added on the first request after the update.

= 1.8.1 =

* Change: the Visit plugin site link points to the renamed GitHub repository, christopherqueenconsulting/cqc-ai-seo-optimizer.

= 1.8.0 =

* Feature: WordPress AI (Connectors) provider, on WordPress 7.0 or later with AI features enabled. It sends prompts through the AI provider set up under Settings > Connectors, so this plugin stores no API key for it. Nothing is sent through it until the plugin settings have been saved at least once.
* Change: on a site whose CQC AI SEO settings were never saved, including a fresh install, the default provider is WordPress AI when it is available. Sites with saved settings keep their provider.
* Change: the Visit plugin site link now points to the public GitHub repository.

= 1.7.0 =

* Change: renamed from CQC Yoast SEO Optimizer to CQC AI SEO Optimizer. The admin menu now reads CQC AI SEO.
* Feature: the admin screens are translatable (text domain cqc-ai-seo-optimizer).
* Fix: posts of a post type that is not publicly viewable are no longer picked for processing (they were already never sent to the provider).
* Fix: **Apply to live post** can be clicked again after an apply fails or is refused.
* Fix: the progress log on the Bulk Update page shows post titles as text, not HTML.
* Change: uninstall also removes the background-run state and its lock, the plugin's other scheduled WP-Cron events and its queued Action Scheduler actions.

= 1.6.0 =

* Feature: guard generated copy against AI-style phrases.
* Fix: keep private posts away from the LLM, and show run state once.
* Fix: no body rewrite for truncated posts, and keep settings for hidden rows.
* Fix: store the post-write hash so live-written posts are not reprocessed.

== Upgrade Notice ==

= 1.8.2 =

Adds an attempts column to the tracking table on the first request after updating. If your database user cannot alter tables, see docs/UPGRADING.md at https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer . Apply now refuses pending changes for posts edited since; optimize them again.

= 1.8.1 =

Only the plugin site link changes, with no settings change.

= 1.8.0 =

Adds WordPress AI (Connectors) as a provider. Sites with saved settings keep their provider. If you never saved the settings and WordPress AI is available on your site, it is now preselected: pick another provider before saving if you do not want posts sent to your Connectors provider.

= 1.7.0 =

The plugin is now named CQC AI SEO Optimizer, and its admin menu reads CQC AI SEO. Updating in place keeps your settings and tracking table.

= 1.6.0 =

The AI-style phrase guard is on by default. Flagged posts are held as drafts, and a flagged post can cost a second LLM call. Posts over 18,000 bytes no longer get a body rewrite.
