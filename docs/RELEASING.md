# Releasing and deploying

This is the maintainer runbook for CQC Yoast SEO Optimizer. The workflow is [`.github/workflows/release.yml`](../.github/workflows/release.yml) (*Release & Deploy*). Published releases are on the [Releases page](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/releases).

Releases are cut by [release-please](https://github.com/googleapis/release-please) from [Conventional Commit](https://www.conventionalcommits.org/) messages. The commit type decides, not the scope: `feat:` (including `feat(ci):`) gives a minor version and `fix:` a patch. `ci:`, `test:`, `docs:` and `chore:` do not release.

1. Every merge to `main` updates one open **release PR**. It bumps the version in the plugin header, `CQC_YO_VERSION` and `version.txt`, and writes `CHANGELOG.md`. It can stay open while changes collect. Merge it when you want to ship.
2. Merging the release PR tags the commit (`vX.Y.Z`) and publishes a GitHub Release. The same workflow run then lints the shipped PHP, attaches `cqc-yoast-optimizer.zip` (built from `.distignore`), and deploys those files to the site.

Merging a normal PR to `main` does not deploy anything.

## Prerequisites

- Deploy secrets, set on the `production` environment (*Settings > Environments > production*), which allows deployments from `main` only:
  - `SFTP_SSH_KEY`: private key for the deploy user.
  - `SFTP_HOST`: the server.
  - `SFTP_PORT`: the SSH port.
  - `SFTP_USER`: the deploy user.
  - `SFTP_REMOTE_PATH`: the plugin's folder on the server. It must end in `/wp-content/plugins/cqc-yoast-optimizer` (a trailing slash is allowed), or the deploy stops at the check of the deploy target.
- In *Settings > Actions > General*, "Allow GitHub Actions to create and approve pull requests" must be on, so release-please can open its PR. The release PR is opened by the workflow token, so its CI runs wait for **Approve workflows to run** on the PR. Approve them and merge once they are green. Alternatively, add a `RELEASE_DISPATCH_TOKEN` **repository** secret (a fine-grained token limited to this repository with Contents and Pull requests write access, since release-please pushes its branch, opens the PR and creates the tag and release). Then CI runs on the release PR without the approval step, and the setting above is no longer needed.
- The deploy copies files only. On a site where the plugin was never installed, activate it once by hand in **Plugins**. Activation creates the tracking table and schedules the cron sweep.

## Manual deploy or rollback

Run the *Release & Deploy* workflow from the Actions tab on `main`. Give it an existing release tag and a mode:

- `dry-run` (default): rsync reports what would change on the site and writes nothing there.
- `deploy`: deploys that tag. Deploying an older tag is the rollback.
- `package-only`: rebuilds the zip and replaces the release asset, with no deploy.

In `dry-run` and `deploy` mode the zip is uploaded only if the release has none yet. Only a tag whose commit is on `main` is accepted. The deploy runs in the `production` environment, which accepts runs from `main` (repository admins can bypass that rule). A tag with no GitHub Release cannot be deployed this way.

## Release tags

A repository ruleset stops `v*` tags from being moved or deleted. Repository admins can bypass it. Because of this, if packaging or deploy fails after a tag exists, do not try to re-tag. Fix the problem on `main` and ship a fix release (a new patch version). For a failed deploy of an existing tag, see below.

## After a deploy, check

1. The run summary shows `Mode deploy`, the tag you expect and its commit.
2. The site front page and `wp-admin` load without a critical error.
3. Yoast Optimizer > Settings shows the **AI-style phrase guard** checkbox (it confirms the new files are live).
4. After the next cron sweep (up to 24 hours with the default daily schedule; run **Preview** on one post for an immediate check), the Dashboard shows tracking messages at a plausible rate. Look for "Retried once for AI-style phrases." on some posts and for changes held for review ("AI-style phrases found ... held for review"). None at all, or the same message on every post, is worth a look.
5. Provider usage (the provider's usage page) is at most about twice the usual. A flagged post can need 2 calls, so a rise is expected, but not much more than double.
6. If something fails, PHP fatal errors land in the host's PHP error log, or in `wp-content/debug.log` when `WP_DEBUG_LOG` is on.

**Roll back** if there is a fatal error, or if the guard holds every post.

## Rolling back to 1.5.0

1. Cancel any background run first (Yoast Optimizer > Bulk Update > **Cancel**). A run left *Running* resumes on the next cron sweep, and it keeps the apply mode it was started with.
2. Set **Apply mode** to **Draft** (Yoast Optimizer > Settings), because 1.5.0 has the long-post bug described below.
3. In Actions, run *Release & Deploy* on `main` with tag `v1.5.0` and mode `dry-run`. Read the rsync output.
4. Run it again with mode `deploy`.

**If wp-admin does not load** (for example after a fatal error), do steps 1 and 2 with WP-CLI on the server, from the WordPress root, before step 3:

```
wp option patch update cqc_yo_run state canceled
wp option patch update cqc_yo_settings apply_mode draft
```

A batch stops as soon as the run's state is not `running`. If neither wp-admin nor WP-CLI is available, do not roll back to 1.5.0; ship a fix release instead (see *Release tags* above).

Release 1.5.0 is here: <https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/releases/tag/v1.5.0>. What changes for the site:

- 1.5.0 has the long-post content-loss bug. An Auto run, **Apply to live post** or **Apply all** can cut a post over 18,000 bytes. Before you roll back, set **Apply mode** to **Draft** (Yoast Optimizer > Settings), and after the rollback do not apply body changes on long posts.
- 1.5.0 has no AI-style phrase guard. Pending changes that the guard held for review lose their hold, and **Apply all** would apply them. Review or discard them first.
- The `slop_*` settings stay in the database and do nothing.
- There is no tracking-table change between 1.5.0 and the guard release (`CQC_YO_DB::DB_VERSION` is unchanged), so a rollback needs no database step.

## If a deploy fails

A push to `main` does not retry it. Deploys use `rsync --delete --delete-delay --delay-updates`. Updated files are staged in a `.~tmp~` folder inside each target folder and renamed into place in rapid succession at the end, and files dropped from the release are deleted after that. An interrupted run usually leaves the previous version. A run that dies during the final renames can leave a mix. This is not atomic, so after a failure check the site and treat it as possibly part-updated until a deploy succeeds. Interrupted runs can leave `.~tmp~` folders in the plugin folder. A later successful deploy normally removes them, but a leftover for a file the next release does not change stays, so delete any `.~tmp~` folder by hand once the site is healthy. That needs SSH or SFTP access to the plugin folder on the host, which the site owner has; the workflow cannot do it.

Dispatch the workflow with the new tag in `deploy` mode. Use **Re-run failed jobs** only if no newer release has deployed since, because re-running an older run deploys its older tag. A deploy that shows as *cancelled* was cancelled by hand or replaced by a newer queued run, so check that a later deploy succeeded. Logs are in that run.

When the deploy job succeeds, the run summary names the mode, tag and commit. The successful deploy in `deploy` mode, or from a release merge, that finished last (newest finish time, not newest start) is the version on the site. Dry runs write nothing. The *production* environment page lists these runs too, including dry runs, under the workflow's own commit.

If packaging or deploy fails after the tag exists, the tag cannot be moved (see Release tags). Recover with a fix release, not a re-tag.

## Before you deploy or deactivate

Cancel any background run (Yoast Optimizer > Bulk Update > **Cancel**) before you deploy, roll back or deactivate the plugin. A run left *Running* is saved in the database and resumes on the next cron sweep after the plugin is active again.

## Database changes

A rollback replaces the plugin files only. If a future version changes the tracking-table schema (`CQC_YO_DB::DB_VERSION`), rolling back does not undo it.
