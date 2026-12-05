# Screenshots

These were taken on a throwaway demo site running the free Yoast SEO plugin, with made-up posts about coffee and a stubbed model reply instead of a real provider. Nothing in them comes from a live site. They show older model names. Enter a current model from your provider instead.

The same six images are the WordPress.org listing screenshots in [`.wordpress-org/`](../.wordpress-org/).

## Dashboard

Counts, the review queue with **Apply all** and **Discard all**, a paused background run and the history table. One row is open to show the proposed changes before they are applied.

![Dashboard with review queue, background run panel and an expanded before/after change](screenshots/dashboard.png)

## A change held by the phrase guard

The model added a stock phrase ("delve" here) and the retry did not remove it. The change is held for review with a notice. It is never applied automatically.

![A pending change flagged with "AI-style phrases found: delve (meta description)"](screenshots/dashboard-flagged.png)

## Preview a single post

A dry run: the issues the server-side checks found, and the before and after the model proposes. Nothing is written to the post.

![Preview of one post: detected issues and proposed SEO title, meta description, alt text and body](screenshots/preview.png)

## Bulk Update

Queue every "ok" post to run in the background, or run them in the tab with a live log.

![Bulk Update page with the background run panel and the live progress log](screenshots/bulk-update.png)

## Settings

Providers and models, what to fix, post types, the score window and the apply mode.

![Settings: provider keys and models, what to fix, post types, score window and apply mode](screenshots/settings.png)

## Phrase guard settings

The guard switch, with the lists of extra and allowed phrases.

![AI-style phrase guard settings with extra and allowed phrase lists](screenshots/settings-guard.png)
