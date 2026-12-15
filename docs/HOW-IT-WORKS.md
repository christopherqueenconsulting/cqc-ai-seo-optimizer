# How it works

This page explains how CQC AI SEO Optimizer reads Yoast SEO, what it sends to the model, how it avoids repeat work, and where it is limited.

## How it reads Yoast

Yoast computes the advice you see in the editor ("meta description too short", "keyphrase not in introduction") in JavaScript, in the editor. That advice is not stored in the database. Only the final scores are: `_yoast_wpseo_linkdex` for SEO and `_yoast_wpseo_content_score` for readability.

So a server-side plugin cannot read Yoast's advice. This plugin instead:

1. Uses the stored SEO score to decide whether a post is rated "ok".
2. Runs simple versions of some Yoast checks on the server to build the issue list the model acts on: meta description length and keyphrase; keyphrase in the title, introduction and subheadings; keyphrase density; content length; image alt text.

The checks are in `includes/class-cqc-yo-yoast-reader.php`. These are the ones most likely to differ from Yoast:

- Title width is estimated at 9 px per character. The title counts as "short" under 240 px and "long" over 600 px.
- A keyphrase in any one H2, H3 or H4 heading counts as "keyphrase in a subheading".
- Keyphrase density is the number of keyphrase matches times the keyphrase's word count, divided by the total word count. It is checked only for posts of 100 words or more, and flagged below 0.5% or above 3%.
- The introduction is the first paragraph, or the first 100 words if there is no paragraph.

Yoast checks the plugin does not run include internal and outbound links, keyphrase length, slug and previously used keyphrase. No readability checks are re-implemented, and the model gets no readability findings.

After a change is applied, Yoast scores the post again the next time it is opened in the editor.

## Which posts are picked

- **Bulk runs, the background queue and the cron sweep** use `find_candidates`. It selects published posts of the chosen, publicly viewable post types whose SEO score is in the "ok" window, plus posts with no focus keyphrase when that setting is on. Readability does not select a post here.
- **On-save and forced runs** process one post. That post also counts as a candidate when its stored readability score is "ok" and body fixes are on (`is_ok_candidate`).
- **Only sendable posts leave the site** (`is_sendable`): published, no password, publicly viewable post type. Drafts, pending, scheduled, private and password-protected posts are never sent. A scheduled post is picked up once it publishes.

The check is on post status, password and post type only. Content that a membership or paywall plugin hides on a published, password-free post is still sent, so leave those post types out of scope.

## What is sent

For each post processed, the prompt holds:

- the post title;
- the focus keyphrase, the SEO title (or the title the post would show, when none is set) and the meta description;
- the word count and the list of detected issues;
- a separate list of each image's URL and current alt text, only when alt-text fixes are on;
- the post body, cut at 18,000 bytes;
- fixed instructions, plus the phrase guard's writing rules and your extra phrases when the guard is on.

The body and image list contain your site's URLs. The plugin sends no attribution headers to OpenRouter.

The full disclosure, with provider endpoints, terms and privacy links, is in the External services section of [readme.txt](../readme.txt).

## Tracking and repeat work

Every assessed post gets one row in `{prefix}cqc_yo_tracking`:

`post_id`, `status` (pending, skipped, optimized, no_change, applied, error), `seo_score_before`, `readability_score_before`, `content_hash`, `focus_keyphrase`, `issues_json`, `changes_json`, `revision_id`, `provider`, `model`, `message`, `attempts`, `assessed_at`, `updated_at`.

`content_hash` is a fingerprint of the post body, title, focus keyphrase, meta description and SEO title. A post is skipped when its row has a finished status (skipped, optimized, no_change or applied) and that fingerprint is unchanged.

- A change to the body, title or any of those three SEO fields makes the post eligible again.
- After the plugin's own live write, the row stores the fingerprint of the post as written. So the next sweep does not send it again unless something changes.
- Forced runs process every post regardless.
- A row that ended in an error is retried with a backoff. `attempts` counts failures at the same content. After the first failure the post waits 1 hour, then 2, 4 and 8 hours. After 5 failures it is not retried until its content changes or a forced run picks it up. Each retry costs one or two model calls.
- A post whose pending changes failed to apply keeps them: the sweep does not ask the model again until you apply or discard them.
- If another plugin's save hook throws while the plugin writes a post, the row is set to error. If the body was already saved, the row stores the fingerprint of the post as written.

## What it costs to run

The plugin does not know or show prices. Prices change, so none are given here. Below is an estimate of token use per post, derived from what the code sends. Use your provider's current pricing: [OpenAI](https://developers.openai.com/api/docs/pricing), [OpenRouter](https://openrouter.ai/models), [Anthropic](https://platform.claude.com/docs/en/about-claude/pricing).

**Input per call.** The body is cut at 18,000 bytes. For English text at about 4 characters per token, that is about 4,500 tokens. The title, SEO fields, issue list, image list and fixed instructions are usually small next to a long body. Shorter posts send less.

**Output per call.** The reply is JSON with the changed fields. A body rewrite is about as large as the body, so up to about 4,500 tokens for a long post.

**Calls per post.** One, or two when the phrase guard asks for a retry. A **Preview** costs the same as a run. A Preview followed by a run can send a post up to four times.

**Worst case for one long post:** about 9,000 input tokens and 9,000 output tokens (two calls), plus fixed overhead.

Estimated cost = posts x (input tokens x input price + output tokens x output price).

Treat this as an estimate. Real counts depend on language, HTML markup and the model's tokenizer. Some models produce more tokens for the same text, so the 4-characters-per-token rule can undercount.

**No spending cap.** On-save processing and the sweep start sending as soon as a key is saved (with WordPress AI, as soon as the settings are saved). A background run can queue up to 10,000 posts by default. Set a monthly budget limit at your provider first.

## Trade-offs

- **Why not run Yoast's own analysis on the server?** It needs a JavaScript runtime and Yoast's internal code, which changes between releases. A small PHP version is easier to ship and test, but it is only an approximation.
- **Why a model for the meta description and title, not plain code?** Plain code can only trim or pad text. Writing a description that reads well and places the keyphrase naturally needs a model. The cost is money, a data transfer to a provider, and output you must review. That is why Draft is the default and the phrase guard exists.
- **Why write an estimated score into Yoast's own field?** It makes the Yoast dashboard match the work done without opening every post. The risk is that the number is the plugin's estimate, not Yoast's, and can be wrong until Yoast scores the post again. That is why it can be turned off. See [CONFIGURATION.md](CONFIGURATION.md#yoast-dashboard-score).

## Notes and limits

- Model output is checked before it is saved. HTML goes through `wp_kses_post`, and a body that shrinks by more than 40% is rejected. A meta description over 160 characters is cut to 156. The SEO title is not cut.
- Posts over 18,000 bytes get no body rewrite. The body is cut before sending and the model's body reply is not used. The other fields still are.
- The dashboard-score sync uses Yoast's internal `Indexable_Repository`, reached through `YoastSEO()->classes`. A Yoast update can break that part. Errors there are caught and the post meta is still written, so only the dashboard score would stop updating.
- There is no handling for HTTP 429 or other rate-limit replies. Each call is one request with a 60 second timeout. Any non-2xx reply is an error for that post, with no retry or backoff.
- With Anthropic, `max_tokens` is 2000. A longer reply, such as a full rewrite of a long body, can be cut off, and then its JSON cannot be read. The input tokens are still billed. The OpenAI and OpenRouter requests set no cap.
- The loopback request that keeps the background queue moving (when Action Scheduler is not loaded) sets `sslverify` to `false` by default. Change it with the `cqc_yo_loopback_sslverify` filter.
- A live write to a post in the default language can trigger re-translation calls and their cost, when a translation plugin listens on the re-translate action. See [CONFIGURATION.md](CONFIGURATION.md#translation-refresh).
