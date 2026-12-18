# CQC AI SEO Optimizer

Finds posts Yoast SEO rates "ok" and drafts SEO fixes with an AI model (LLM). By default, changes wait as drafts for your review.

Outcome: a working plugin, published in the WordPress.org plugin directory on 2026-12-15. Christopher Queen is the sole developer and maintainer ([Christopher Queen Consulting](https://christopherqueenconsulting.com/)). Latest release: see the [Releases page](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases/latest) (v1.8.2 as of 2026-12-15). Status: active.

[![CI](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/ci.yml/badge.svg)](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/christopherqueenconsulting/cqc-ai-seo-optimizer)](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)
[![codecov](https://codecov.io/gh/christopherqueenconsulting/cqc-ai-seo-optimizer/graph/badge.svg)](https://codecov.io/gh/christopherqueenconsulting/cqc-ai-seo-optimizer)

<img src=".wordpress-org/screenshot-3.png" width="760" alt="Preview of one post: the detected issues, then the proposed SEO title, meta description, image alt text and body shown before and after">

*Demo site with made-up posts and a stubbed model reply. No real site data. More in [docs/SCREENSHOTS.md](docs/SCREENSHOTS.md).*

**WordPress.org:** published on 2026-12-15 at <https://wordpress.org/plugins/cqc-ai-seo-optimizer/>. GitHub Releases is the alternative install route.

**Code and tests:** [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md).

**Costs and risk:** the plugin has no spending cap, and sending starts on your first save. Set a budget limit at your AI provider first. See [what it costs to run](docs/HOW-IT-WORKS.md#what-it-costs-to-run).

## The problem

Yoast SEO shows advice per check in the post editor, such as "meta description too short". It does not save that advice. Only the final score is stored.

So fixing many "ok" posts means opening each one, reading the advice and editing by hand.

This plugin reruns simple versions of those checks on the server. It asks the model you pick for fixes. You see the before and after, then apply or discard.

## What it does

- Finds published posts whose Yoast SEO score is in the "ok" window (41 to 70 by default). It can also pick posts with no focus keyphrase.
- Drafts fixes for the meta description, SEO title, focus keyphrase, image alt text and body. You choose which.
- Saves changes as drafts by default. The live post does not change until you apply them.
- Previews one post as a dry run. Nothing is written to the site, but the post is sent to your provider.
- Runs in the browser tab with a live log, or in a background queue you can pause, resume or cancel.
- Holds a change for review when the model adds stock phrases such as "delve" and one retry does not remove them (the **AI-style phrase guard**).
- Updates Yoast's stored score after a live write, by default. It saves its own estimated score, so the Yoast dashboard can show a post as green, or red, before Yoast has checked it. A post whose estimate falls outside 41 to 70 is not picked again. Turn off **Yoast dashboard score** in Settings to keep only Yoast's own scores. See [docs/CONFIGURATION.md](docs/CONFIGURATION.md#yoast-dashboard-score).

## What it does not promise

- It works on Yoast's on-page checks only. It makes no promise about search rankings or traffic.
- Its checks approximate Yoast's. A post it treats as fixed can still be rated "ok" when Yoast next checks it in the editor.
- No measured before and after results are published.
- A model can write wrong or weak text. Review every change, body edits most of all.

## How it works

1. **Find.** The plugin reads the SEO score Yoast stored for each post and picks posts in the "ok" window.
2. **Check and ask.** It runs simple versions of some Yoast checks, such as keyphrase in the title and meta description length. It sends the post and the issue list to your provider.
3. **Review.** The reply is saved as a draft. You compare before and after on the Dashboard, then apply or discard.

Which checks it runs, and where they differ from Yoast: [docs/HOW-IT-WORKS.md](docs/HOW-IT-WORKS.md).

## Requirements

- WordPress 5.8 or later. Tested up to 7.1.
- PHP 7.4 or later.
- Yoast SEO, active.
- One AI provider:
  - **WordPress AI (Connectors)** on WordPress 7.0 or later with AI features on. The key lives in WordPress under Settings > Connectors, not in this plugin.
  - Or your own API key for **OpenAI**, **OpenRouter** or **Anthropic**.

## Install

**From WordPress.org:** search for the plugin under **Plugins > Add New**, or open <https://wordpress.org/plugins/cqc-ai-seo-optimizer/>. Install it only from a listing that names `frostbyte07` under Contributors.

**From GitHub Releases (alternative):**

1. Download `cqc-ai-seo-optimizer.zip` from the [latest release](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases/latest).
2. In WordPress, go to **Plugins > Add New > Upload Plugin** (on multisite, in **Network Admin**) and upload the zip. Or unzip it into `wp-content/plugins/`. It installs in the folder `cqc-ai-seo-optimizer`.
3. If a copy in the old `cqc-yoast-optimizer` folder is active, do not activate yet. Follow [Moving a site from the old folder](docs/UPGRADING.md#moving-a-site-from-the-old-cqc-yoast-optimizer-folder) instead.
4. Otherwise, activate **CQC AI SEO Optimizer**. This creates the tracking table and schedules the daily sweep.

**Back up the database before you install or update.** The plugin adds a tracking table, and a release can change its structure (see [the `attempts` column note](docs/UPGRADING.md#upgrading-past-181-the-tracking-table-gets-an-attempts-column)).

To update a GitHub install, follow [Updating a GitHub install](docs/UPGRADING.md#updating-a-github-install). A WordPress.org install updates from the **Plugins** screen. To switch between the two, see [Moving from the GitHub copy to the WordPress.org copy](docs/UPGRADING.md#moving-from-the-github-copy-to-the-wordpressorg-copy).

A git clone is a development build. Use the release zip on a live site.

Older release assets are listed in [docs/UPGRADING.md](docs/UPGRADING.md#install-folder-and-release-zips).

## Quick setup

> [!WARNING]
> **The first save starts sending.** Once you save an API key, or save the settings with WordPress AI selected, two things start on their own. A post is assessed about a minute after it is saved. The sweep runs about 5 minutes after the settings save, then once a day, up to 15 posts each time. You can turn off the on-save step in Settings. The sweep stops only when you deactivate the plugin.

1. Go to **CQC AI SEO > Settings**.
2. Pick a provider.
   - WordPress AI: set up a provider under **Settings > Connectors** first. No key goes into this plugin.
   - OpenAI, OpenRouter or Anthropic: paste your API key.
3. Set the model. For WordPress AI this is optional: leave it empty and WordPress picks one. For the others, the built-in model names are older defaults, so enter a current model from your provider.
4. Choose what to fix. Leave **Apply mode** on **Draft**.
5. Save, then click **Test**. The test request holds no post content.
6. On **CQC AI SEO > Bulk Update**, use **Preview a single post**. Check the result before you run a bulk update.

Every setting, the background queue and its filters: [docs/CONFIGURATION.md](docs/CONFIGURATION.md).

## Troubleshooting and emergency stop

- **Where errors go:** the PHP error log, or `wp-content/debug.log` when `WP_DEBUG_LOG` is on.
- **What healthy looks like:** the Dashboard lists rows for processed posts, and a background run shows its progress on **CQC AI SEO > Bulk Update**. See [Dashboard](docs/CONFIGURATION.md#dashboard) and [Bulk Update screen](docs/CONFIGURATION.md#bulk-update-screen).
- **Emergency stop:** **Cancel** on **CQC AI SEO > Bulk Update** stops a running queue. Deactivate the plugin to stop the daily sweep and on-save checks. Never use **Delete**: it erases settings, API keys and history.
- **Roll back a bad update:** see [The way back](docs/UPGRADING.md#updating-a-github-install).

## Apply modes

| Mode | What happens |
|---|---|
| **Draft** (default) | The live post is not touched. A body change is saved as a WordPress revision. Other changes wait on the Dashboard with **Apply to live post** and **Discard**. |
| **Auto** | Changes are written to the live post. When WordPress revisions are on, a revision of the old version is saved first. With revisions off there is no undo point. |

Live writes keep the post's published date and last modified date. A change the phrase guard flags is never written live on its own, even in Auto mode.

## Data and external services

The plugin sends post data to one AI provider: the one you pick. With WordPress AI, that is the provider set up under Settings > Connectors.

- **What is sent:** the post title, focus keyphrase, SEO title, meta description, word count and issue list. The body is always sent, cut at 18,000 bytes, so image URLs and alt text inside it go too. A separate image list is added only when alt-text fixes are on.
- **Which posts:** only published posts without a password, of a publicly viewable post type. Text a paywall plugin hides on such a post is still sent.
- **When:** about a minute after a post is saved, on the scheduled sweep, on **Run now**, from the background queue and on **Preview**.
- **Personal data** in a post goes to the provider with it. Check your provider's data terms first.

**There is no spending cap in the plugin.** The background queue can hold up to 10,000 posts. A post costs one call, or two when the phrase guard asks for a retry. A post that ends in an error is sent again on each sweep while it is still a candidate. Raising the sweep to hourly, up to 100 posts each time, multiplies the cost: up to 2,400 posts a day. Set a monthly budget limit at your provider before a large run. How to estimate tokens per post: [docs/HOW-IT-WORKS.md](docs/HOW-IT-WORKS.md#what-it-costs-to-run).

The full disclosure, with each provider's terms and privacy links, is in the External services section of [readme.txt](readme.txt).

API keys for OpenAI, OpenRouter and Anthropic are stored in the WordPress options table, obfuscated but not in a secrets vault. Details: [docs/CONFIGURATION.md](docs/CONFIGURATION.md#api-key-storage).

## Uninstall

**Delete** on the Plugins screen erases the plugin's settings, API keys and Dashboard history (on multisite, only the main site's), as listed in [docs/CONFIGURATION.md](docs/CONFIGURATION.md#uninstall).

## Multisite

Settings, the tracking table and the history are per site. Nothing is shared across the network.

Deleting the plugin in Network Admin removes the main site's data only. Other sites keep their settings and tables. See [docs/CONFIGURATION.md](docs/CONFIGURATION.md#multisite).

## Documentation

- [docs/CONFIGURATION.md](docs/CONFIGURATION.md): every setting, apply modes, background queue, phrase guard, Yoast dashboard score, uninstall.
- [docs/HOW-IT-WORKS.md](docs/HOW-IT-WORKS.md): how it reads Yoast, the checks, tracking, cost per post, trade-offs and limits.
- [docs/UPGRADING.md](docs/UPGRADING.md): updating a GitHub install, moving from the old folder, moving to the WordPress.org copy, older release zips, notes for older versions.
- [docs/SCREENSHOTS.md](docs/SCREENSHOTS.md): all six admin screens.
- [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md): tests, coding standards and file layout.
- [docs/RELEASING.md](docs/RELEASING.md): the maintainer runbook for releases and deploys.

## Support

- Bugs and feature requests: [GitHub issues](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues).
- Want help running it on your site? [Book a free 30-minute call](https://christopherqueenconsulting.com/schedule/) with Christopher Queen Consulting.
- A paid engagement can cover install, provider and budget setup, a supervised first batch with your review, and a handoff note. Scope and price are agreed with you in writing before work starts. After handoff the site and its settings are yours. The plugin itself is free, GPL-licensed software with no support commitment beyond GitHub issues.

## Security

Report a vulnerability privately through GitHub's private vulnerability reporting on this repository. Do not open a public issue. See [SECURITY.md](SECURITY.md).

## Contributing

Before you open a pull request, read [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) for setup and checks. Test coverage comes from unit tests that run against WordPress stubs. There are no integration tests against a real WordPress or Yoast SEO install. Use [Conventional Commit](https://www.conventionalcommits.org/) messages, because releases are built from them.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) and the [Releases page](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases).

## Not affiliated with Yoast

This is an independent plugin by Christopher Queen Consulting. It is not affiliated with, sponsored by or endorsed by Yoast. It needs Yoast SEO to work.

## License

GPL-2.0-or-later, by Christopher Queen Consulting. See [LICENSE](LICENSE).

Built and maintained by [Christopher Queen Consulting](https://christopherqueenconsulting.com/?utm_source=github&utm_medium=repo&utm_campaign=cqc-ai-seo-optimizer).
