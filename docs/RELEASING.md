# Releasing and deploying

This is the maintainer runbook for CQC Yoast SEO Optimizer. The workflow is [`.github/workflows/release.yml`](../.github/workflows/release.yml) (*Release & Deploy*). Published releases are on the [Releases page](https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/releases).

Releases are cut by [release-please](https://github.com/googleapis/release-please) from [Conventional Commit](https://www.conventionalcommits.org/) messages. The commit type decides, not the scope: `feat:` (including `feat(ci):`) gives a minor version and `fix:` a patch. `ci:`, `test:`, `docs:` and `chore:` do not release.

1. Every merge to `main` updates one open **release PR**. It bumps the version in the plugin header, `CQC_YO_VERSION` and `version.txt`, and writes `CHANGELOG.md`. It can stay open while changes collect. Merge it when you want to ship, after the steps in *Before you merge a release PR* below.
2. Merging the release PR tags the commit (`vX.Y.Z`) and publishes a GitHub Release. The same workflow run then lints the shipped PHP, attaches `cqc-yoast-optimizer.zip` (built from `.distignore`), and deploys those files to the site.

Merging a normal PR to `main` does not deploy anything.

## Before you merge a release PR

Merging the release PR deploys to the site in the same run, so do these first:

1. Cancel any background run (Yoast Optimizer > Bulk Update > **Cancel**). A run left *Running* is saved in the database and resumes on the next cron sweep. A run started with **Use my Settings default** then uses the Apply mode set in Settings at that time; a run started with **Draft** or **Auto** keeps that mode.
2. Decide the **Apply mode** (Yoast Optimizer > Settings) the upgrade runs under. For 1.6.0: after the upgrade, every post an earlier version wrote live, and that is still in the ok window or has no focus keyphrase, is processed once more (1 or 2 LLM calls each, plus a live write in **Auto** mode). Set **Draft** first if you want to review that pass. See the README section [Upgrading from 1.5.x to 1.6.0](../README.md#upgrading-from-15x-to-160).
3. Before the first live deploy with a new deploy key or a new host, confirm the deploy user can write the plugin folder and the files in it. Run the check as the deploy user through the host's own login, for example `sudo -u '<deploy user>'` or the hosting panel terminal. Do not keep a local copy of the deploy private key to run it. Write each path as a quoted example, such as `'/path/to/wp-content/plugins/cqc-yoast-optimizer'`. A bare `<plugin folder>` is read by the shell as a redirect.

   ```
   test -w '/path/to/wp-content/plugins/cqc-yoast-optimizer' && echo 'folder writable' || echo 'folder NOT writable'
   find '/path/to/wp-content/plugins/cqc-yoast-optimizer' ! -writable | head
   ```

   This uses GNU `find`. Expect `folder writable` and no other output. Dry runs do not test write access.
4. For 1.6.0, list the posts an earlier version may have cut, while the 1.5.x Dashboard rows still exist. On the Dashboard, open the **View** or **Review** block of rows with status "optimized" or "applied", and list the posts whose block shows "Body content" and that were over 18,000 bytes before the change. Do this before you merge: the first sweep after the upgrade (and the **Run now** pass in *After a deploy, check*) re-processes these posts and overwrites their Dashboard row. You restore them after the deploy (item 7 below), not on 1.5.x, where another Auto run could cut them again.
5. Whoever merges watches the *Release & Deploy* run that the merge starts, to the end of the deploy job, and does the checks in *After a deploy, check* below. GitHub notifies only the person who triggered a run, and only if they have Actions notifications on.

## Prerequisites

- Deploy secrets, set on the `production` environment (*Settings > Environments > production*), which allows deployments from `main` only:
  - `SFTP_SSH_KEY`: private key for the deploy user.
  - `SFTP_HOST`: the server.
  - `SFTP_PORT`: the SSH port.
  - `SFTP_USER`: the deploy user.
  - `SFTP_KNOWN_HOSTS`: the server's SSH host key, in `known_hosts` format (one or more lines). The deploy pins it with `StrictHostKeyChecking=yes` and stops with an error if the secret is empty, so it must exist before the first deploy that includes this check. To get it, run `ssh-keyscan -t ed25519 -p '<port>' '<host>' > 'known_hosts.txt'` on a trusted machine, using exactly the host and port stored in `SFTP_HOST` and `SFTP_PORT` (with a port other than 22 the lines start with `[host]:port`, and a host name that differs from `SFTP_HOST`, such as its IP address, will not match). Compare the fingerprint of each line (`ssh-keygen -l -f 'known_hosts.txt'`) with the host key fingerprint your hosting provider shows. If the provider publishes none, read it on the server through the provider's own panel terminal: `ssh-keygen -l -f '/etc/ssh/ssh_host_ed25519_key.pub'`. Paste only the plain lines for the deploy host whose fingerprint you checked. Redo this when the host's key changes on purpose, for example after a server move.
  - `SFTP_REMOTE_PATH`: the plugin's folder on the server. It must end in `/wp-content/plugins/cqc-yoast-optimizer` (a trailing slash is allowed), or the deploy stops at the check of the deploy target.
- In *Settings > Actions > General*, "Allow GitHub Actions to create and approve pull requests" must be on, so release-please can open its PR. The release PR is opened by the workflow token, so its CI runs wait for **Approve workflows to run** on the PR. Approve them and merge once they are green. Alternatively, add a `RELEASE_DISPATCH_TOKEN` **repository** secret (a fine-grained token limited to this repository with Contents and Pull requests write access, since release-please pushes its branch, opens the PR and creates the tag and release). Then CI runs on the release PR without the approval step, and the setting above is no longer needed.
- The deploy copies files only. On a site where the plugin was never installed, activate it once by hand in **Plugins**. Activation creates the tracking table and schedules the cron sweep.

## Deploy key scope

The deploy key only needs to run rsync into the plugin folder. Limit it on the host with a forced command in the deploy user's `authorized_keys`, for example:

```
command="rrsync -wo -absolute '/path/to/wp-content/plugins/cqc-yoast-optimizer'",restrict ssh-ed25519 AAAA... deploy-key
```

With this line, the key can no longer open a shell, read files or reach other folders. `-absolute` is required: the workflow sends the full path in `SFTP_REMOTE_PATH`, and without `-absolute` rrsync reads that path as a folder *inside* the plugin folder, so the release lands in a nested folder and the live plugin keeps its old code. `-absolute` first shipped in rsync 3.5.0. Before you add the line, run `rrsync -help` on the host and check that it lists `-absolute`; if it does not, the host's rsync is too old for this setup, so leave the key unrestricted until it is upgraded. `-absolute` matches the real path of the folder, so if `SFTP_REMOTE_PATH` goes through a symlink, use the real path (`realpath` on the host) in both the forced command and `SFTP_REMOTE_PATH`. A target that does not match usually fails the deploy with `mkdir ... failed: No such file or directory`. `-wo` still allows the workflow's `--delete`, `--delete-delay` and `--delay-updates` (only `-ro`, `-no-del` and `-no-overwrite` would block them). `rrsync` ships with rsync, and its path differs by host. This is a host-side step for the site owner; the workflow cannot do it. Test with a `deploy` of the tag that is already live, not a dry run (a dry run can report `created directory` instead of failing). Every deploy lists every file, because the CI checkout gives all files new modification times, so the length of the list tells you nothing. The test passes when the deploy job finishes green with no `created directory` line and no `mkdir ... failed` error. Either of those means the target is nested or does not match, so remove the forced command and check the path. If more people get write access to this repository, also add a required reviewer on the `production` environment (*Settings > Environments > production*), so each deploy waits for an approval.

## If a credential leaks

Triggers: a secret-scanning alert (for example GitGuardian), a security advisory for the pinned deploy action, a lost laptop, or any sign that a key or token was seen by someone who should not have it. Rotate first, then look into the cause. The repository owner does all of this.

**`SFTP_SSH_KEY`** (the deploy key):

1. Generate a new key pair on a trusted machine: `ssh-keygen -t ed25519 -f ./deploy_key -N ''`.
2. Add the new public key to the deploy user's `authorized_keys` on the host, with the same restriction the old key had (the forced command from *Deploy key scope*, if the host supports it).
3. Replace the `SFTP_SSH_KEY` secret on the `production` environment with the new private key, without the clipboard: `gh secret set SFTP_SSH_KEY --env production -R christopherqueenconsulting/cqc-yoast-optimizer < ./deploy_key`. Then delete the private key file from the trusted machine.
4. Run a `deploy` of the tag that is already live (not a dry run, see *Deploy key scope*). It passes when the deploy job finishes green with no `created directory` line and no `mkdir ... failed` error. If it fails, fix the new `authorized_keys` line and repeat this step; do not do step 5 until it passes.
5. Remove the old public key from `authorized_keys`.

If the leak came from the deploy action or the runner, also check the host's SSH logs for logins you do not recognise.

**`RELEASE_DISPATCH_TOKEN`** (the fine-grained token):

1. Revoke the token in the owner's GitHub token settings.
2. Create a new fine-grained token with the same scope (this repository only, Contents and Pull requests write).
3. Replace the `RELEASE_DISPATCH_TOKEN` repository secret.
4. Check the repository's recent pushes, tags and releases for changes you did not make.

Fine-grained tokens expire. Note the expiry date of the current token in the repository owner's calendar when it is created, and recreate it before then. Without it, release-please falls back to the workflow token, and CI on the release PR waits for approval again.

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
3. **Plugins** lists CQC Yoast SEO Optimizer at the new version, and Yoast Optimizer > Settings shows the **AI-style phrase guard** checkbox.
4. For an immediate check, run **Preview** on one post that shows detected issues (Yoast Optimizer > Bulk Update); a post with none makes no LLM call. The result appears on that screen, with an "AI-style phrases found:" notice if the guard flagged anything. Preview writes nothing to the Dashboard, and it can cost 2 LLM calls.
5. After the next cron sweep (up to 24 hours with the default daily schedule), or a **Run now** pass (Bulk Update > **Find candidates & start**, then **Stop** after the first post), the Dashboard shows tracking messages at a plausible rate. Look for "Retried once for AI-style phrases." on some posts and for changes held for review ("AI-style phrases found ... held for review"). None at all, or the same message on every post, is worth a look.
6. Provider usage (the provider's usage page) is at most about twice the usual. A flagged post can need 2 calls. For 1.6.0, the first sweeps also re-process posts an earlier version wrote live (see *Before you merge a release PR*), so usage can run higher until that pass is done.
7. Do the upgrade actions in the README section [Upgrading from 1.5.x to 1.6.0](../README.md#upgrading-from-15x-to-160):
   - for each post on the list you made before merging (*Before you merge a release PR*, step 4), compare it with the last revision from before the 1.5.x write and restore the full text from **Revisions**. Do not search by current size: a cut post may now be about 18,000 bytes or shorter;
   - with Polylang and the translation plugin active, check **Language (Polylang)** and **Re-translate on apply** in Settings (an earlier bug could switch them off);
   - discard pending changes for posts that are no longer published and public, or that now have a password.
8. If something fails, PHP fatal errors land in the host's PHP error log, or in `wp-content/debug.log` when `WP_DEBUG_LOG` is on.

**Roll back** if there is a fatal error, or if the guard holds every post.

## Rolling back to 1.5.0

1. Cancel any background run first (Yoast Optimizer > Bulk Update > **Cancel**). A run left *Running* resumes on the next cron sweep; one started with **Use my Settings default** uses the Apply mode set in Settings then, and one started with **Draft** or **Auto** keeps that mode.
2. Set **Apply mode** to **Draft** (Yoast Optimizer > Settings), because 1.5.0 has the long-post bug described below.
3. In Actions, run *Release & Deploy* on `main` with tag `v1.5.0` and mode `dry-run`. Read the rsync output.
4. Run it again with mode `deploy`.

**If wp-admin does not load** (for example after a fatal error), do steps 1 and 2 with WP-CLI on the server, from the WordPress root, before step 3. Run `wp` as the site's own user (for example `sudo -u '<site user>' wp ...`), never as root and never with `--allow-root`:

```
wp option patch update cqc_yo_run state canceled --skip-plugins=cqc-yoast-optimizer
wp option patch update cqc_yo_settings apply_mode draft --skip-plugins=cqc-yoast-optimizer
```

On a multisite, the plugin's options are stored per site. Add `--url='<site URL>'` to both commands. To get the URL for a site ID: `wp site list --site__in='<id>' --field=url`.

`--skip-plugins` keeps WP-CLI working when the plugin itself causes the fatal error. If the first command fails because the `cqc_yo_run` option does not exist, no background run was ever queued; go on with the second.

A batch stops as soon as the run's state is not `running`. If neither wp-admin nor WP-CLI is available, do not roll back to 1.5.0; ship a fix release instead (see *Release tags* above).

Release 1.5.0 is here: <https://github.com/christopherqueenconsulting/cqc-yoast-optimizer/releases/tag/v1.5.0>. What changes for the site:

- 1.5.0 has the long-post content-loss bug. An Auto run, **Apply to live post** or **Apply all** can cut a post over 18,000 bytes. Before you roll back, set **Apply mode** to **Draft** (Yoast Optimizer > Settings), and after the rollback do not apply body changes on long posts.
- 1.5.0 has no AI-style phrase guard. Pending changes that the guard held for review lose their hold, and **Apply all** would apply them. Review or discard them first.
- The `slop_*` settings stay in the database and do nothing.
- There is no tracking-table change between 1.5.0 and the guard release (`CQC_YO_DB::DB_VERSION` is unchanged), so a rollback needs no database step.

## If a deploy fails

A push to `main` does not retry it. Deploys use `rsync --delete --delete-delay --delay-updates`. Updated files are staged in a `.~tmp~` folder inside each target folder and renamed into place in rapid succession at the end, and files dropped from the release are deleted after that. An interrupted run usually leaves the previous version. A run that dies during the final renames can leave a mix. This is not atomic, so after a failure check the site and treat it as possibly part-updated until a deploy succeeds. Interrupted runs can leave `.~tmp~` folders in the plugin folder. A later successful deploy normally removes them, but a leftover for a file the next release does not change stays, so delete any `.~tmp~` folder by hand once the site is healthy. List them first, and review the list before you remove anything: `find '/path/to/wp-content/plugins/cqc-yoast-optimizer' -maxdepth 2 -name '.~tmp~' -type d`. That needs SSH or SFTP access to the plugin folder on the host, which the site owner has; the workflow cannot do it.

Dispatch the workflow with the new tag in `deploy` mode. Use **Re-run failed jobs** only if no newer release has deployed since, because re-running an older run deploys its older tag. A deploy that shows as *cancelled* was cancelled by hand or replaced by a newer queued run, so check that a later deploy succeeded. Logs are in that run.

When the deploy job succeeds, the run summary names the mode, tag and commit. The successful deploy in `deploy` mode, or from a release merge, that finished last (newest finish time, not newest start) is the version on the site. Dry runs write nothing. The *production* environment page lists these runs too, including dry runs, under the workflow's own commit.

If packaging or deploy fails after the tag exists, the tag cannot be moved (see Release tags). Recover with a fix release, not a re-tag.

**`Another instance of rrsync is already accessing this directory`.** Two deploys overlapped (a dry run and a live deploy use separate queues). Nothing was written by the refused run. Dispatch it again once the other run has finished.

**`Host key verification failed` or `REMOTE HOST IDENTIFICATION HAS CHANGED`.** The server's SSH host key no longer matches `SFTP_KNOWN_HOSTS`. Do not re-run `ssh-keyscan` and paste the result: that removes the protection. The repository owner compares the server's current fingerprint with the one the hosting provider publishes, or reads it through the provider's panel terminal (`ssh-keygen -l -f '/etc/ssh/ssh_host_ed25519_key.pub'`). Update `SFTP_KNOWN_HOSTS` only if they match and the change was expected (a server move or rebuild). If they do not match, treat it as an incident: do not deploy, and follow *If a credential leaks*.

**Release PR merged, but no tag or release.** A queued run can be replaced by a newer push before it starts (see the concurrency note in the workflow). release-please creates the release for a merged release PR on its next run, so re-run the *Release & Deploy* run of the merge commit (**Re-run all jobs**), or merge the next change. Then check that the tag, the release with its zip and a successful deploy job exist.

## Before you deactivate

Cancel any background run (Yoast Optimizer > Bulk Update > **Cancel**) before you deactivate the plugin, as before a deploy or rollback. A run left *Running* is saved in the database and resumes on the next cron sweep after the plugin is active again.

## Database changes

A rollback replaces the plugin files only. If a future version changes the tracking-table schema (`CQC_YO_DB::DB_VERSION`), rolling back does not undo it.
