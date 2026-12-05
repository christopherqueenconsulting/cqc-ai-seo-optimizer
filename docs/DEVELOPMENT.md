# Development

How to run the checks for CQC AI SEO Optimizer and where the code lives.

## Prerequisites

PHP 7.4 or later and [Composer](https://getcomposer.org/) 2.

## Commands

```bash
composer install          # install dev tooling (PHPCS/WPCS, PHPUnit, Brain Monkey)
composer test             # run the PHPUnit suite
composer test:coverage    # same, with coverage; needs pcov or Xdebug; writes build/coverage.xml
composer phpcs            # WordPress Coding Standards check
composer lint             # php -l on every PHP file
```

CI ([`.github/workflows/ci.yml`](../.github/workflows/ci.yml)) runs the same checks on every pull request:

- `php -l` on PHP 7.4, 8.0, 8.1 and 8.2;
- PHPCS with the WordPress Coding Standards on PHP 8.2;
- PHPUnit on PHP 7.4 and 8.3. The PHP 8.3 job uploads coverage to [Codecov](https://codecov.io/gh/christopherqueenconsulting/cqc-ai-seo-optimizer). Pull requests from forks skip the upload.

Security scans (Semgrep, CodeQL, GitGuardian) are described in [SECURITY.md](../SECURITY.md).

## Test scope

These are unit tests that use Brain Monkey stubs (`tests/stubs/wordpress.php`). No test runs against a real WordPress or a real Yoast SEO install. Before a release, check the plugin by hand on a test site. [RELEASING.md](RELEASING.md) lists the checks after a deploy.

## Commit messages and releases

Releases are cut by release-please from [Conventional Commit](https://www.conventionalcommits.org/) messages. `feat:` gives a minor version and `fix:` a patch. `ci:`, `test:`, `docs:` and `chore:` do not release. The maintainer runbook is [RELEASING.md](RELEASING.md).

## File layout

The installed plugin folder is `cqc-ai-seo-optimizer`. It holds only the files `.distignore` does not exclude.

```
cqc-ai-seo-optimizer/              repository root
├── cqc-yoast-optimizer.php        Bootstrap, constants, activation and cron setup
├── uninstall.php                  Cleanup on delete
├── readme.txt                     WordPress.org directory readme
├── includes/
│   ├── class-cqc-yo-db.php            Tracking table data layer
│   ├── class-cqc-yo-settings.php      Settings defaults, sanitizing, key encryption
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
├── languages/                     Translation files
├── tests/                         PHPUnit unit tests, bootstrap and WordPress stubs (dev only)
├── docs/                          Documentation and screenshots (dev only)
├── .wordpress-org/                WordPress.org listing images (dev only)
└── phpunit.xml.dist               PHPUnit configuration (dev only)
```
