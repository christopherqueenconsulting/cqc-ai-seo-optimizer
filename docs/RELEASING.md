# Releasing and deploying

This is the maintainer runbook for CQC AI SEO Optimizer. The workflow is [`.github/workflows/release.yml`](../.github/workflows/release.yml) (*Release & Deploy*). Published releases are on the [Releases page](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases).

Releases are cut by [release-please](https://github.com/googleapis/release-please) from [Conventional Commit](https://www.conventionalcommits.org/) messages. The commit type decides, not the scope: `feat:` (including `feat(ci):`) gives a minor version and `fix:` a patch. `ci:`, `test:`, `docs:` and `chore:` do not release.

1. Every merge to `main` updates one open **release PR**. It bumps the version in the plugin header, `CQC_YO_VERSION`, `version.txt` and the `Stable tag` line of `readme.txt`, and writes `CHANGELOG.md`. It can stay open while changes collect. Merge it when you want to ship, after the steps in *Before you merge a release PR* below.
2. Merging the release PR tags the commit (`vX.Y.Z`) and publishes a GitHub Release. The same workflow run then lints the shipped PHP, attaches `cqc-ai-seo-optimizer.zip` (built from `.distignore`; its top folder is `cqc-ai-seo-optimizer/`, the WordPress.org slug), and deploys those files to the site's `cqc-ai-seo-optimizer` plugin folder. If that site deploy succeeds, the same files are then published to the WordPress.org plugin directory (see *WordPress.org* below). Releases up to 1.8.0 carry `cqc-yoast-optimizer.zip`, whose top folder is the old `cqc-yoast-optimizer/` (1.7.0 and 1.8.0 also carry a hand-uploaded `cqc-ai-seo-optimizer-X.Y.Z.zip`; see *Release zips before 1.8.1*).

Merging a normal PR to `main` does not deploy anything.

## Before you merge a release PR

Merging the release PR deploys to the site and publishes to WordPress.org in the same run, so do these first:

0. Check which folder the site's active copy runs from. Every release deploys into `cqc-ai-seo-optimizer`. A site still running from `cqc-yoast-optimizer` must finish *Moving the site to the cqc-ai-seo-optimizer folder (one time)* below first: merging the release PR is its step 4, and its steps 5 to 8 come before *After a deploy, check*. The owner's site completed that move on 2026-12-05: the v1.8.0 dispatches (dry-run run 47475627729, deploy run 47475688409) did step 4, and the site-admin steps 5 to 8 are recorded on [issue #33](https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/issues/33#issuecomment-7431624201) (activation as reported by the owner; the old folder's removal checked over HTTP).

1. Cancel any background run (CQC AI SEO > Bulk Update > **Cancel**). A run left *Running* is saved in the database and resumes on the next cron sweep. A run started with **Use my Settings default** then uses the Apply mode set in Settings at that time; a run started with **Draft** or **Auto** keeps that mode.
2. Decide the **Apply mode** (CQC AI SEO > Settings) the upgrade runs under. For 1.6.0: after the upgrade, every post an earlier version wrote live, and that is still in the ok window or has no focus keyphrase, is processed once more (1 or 2 LLM calls each, plus a live write in **Auto** mode). Set **Draft** first if you want to review that pass. See [Upgrading from 1.5.x to 1.6.0](UPGRADING.md#upgrading-from-15x-to-160) in `docs/UPGRADING.md`. Note the **Default provider** on the same screen too: item 4 of *After a deploy, check* compares against it.
3. Before the first live deploy with a new deploy key or a new host, confirm the deploy user can write the plugin folder and the files in it. Run the check as the deploy user through the host's own login, for example `sudo -u '<deploy user>'` or the hosting panel terminal. Do not keep a local copy of the deploy private key to run it. Write each path as a quoted example, such as `'/path/to/wp-content/plugins/cqc-ai-seo-optimizer'`. A bare `<plugin folder>` is read by the shell as a redirect.

   ```
   test -w '/path/to/wp-content/plugins/cqc-ai-seo-optimizer' && echo 'folder writable' || echo 'folder NOT writable'
   find '/path/to/wp-content/plugins/cqc-ai-seo-optimizer' ! -writable | head
   ```

   This uses GNU `find`. Expect `folder writable` and no other output. Dry runs do not test write access.
4. For 1.6.0, list the posts an earlier version may have cut, while the 1.5.x Dashboard rows still exist. On the Dashboard, open the **View** or **Review** block of rows with status "optimized" or "applied", and list the posts whose block shows "Body content" and that were over 18,000 bytes before the change. Do this before you merge: the first sweep after the upgrade (and the **Run now** pass in *After a deploy, check*) re-processes these posts and overwrites their Dashboard row. You restore them after the deploy (item 8 below), not on 1.5.x, where another Auto run could cut them again.
5. Write the `readme.txt` entries for the new version: a `= X.Y.Z =` block under `== Changelog ==` (the user-facing lines from the release PR's `CHANGELOG.md`) and one under `== Upgrade Notice ==` (one or two sentences on what a site owner must know before updating). Land them in a `docs:` PR to `main` before you merge the release PR (a `docs:` commit does not release). Then check that the release PR's diff changes `Stable tag` in `readme.txt` to the new version.
6. Whoever merges watches the *Release & Deploy* run that the merge starts. When the site deploy job is green, the *Publish to WordPress.org (SVN)* job waits for approval (the required reviewer on `wordpress-org`, see *WordPress.org > One-time setup*). Do items 2 to 5 of *After a deploy, check* on the owner's site first. Approve the WordPress.org job only if they pass; otherwise reject it, roll the site back (*Manual deploy or rollback*) and ship a fix release. Then do the rest of the checks. GitHub notifies only the person who triggered a run, and only if they have Actions notifications on; required reviewers are notified of the pending approval.

## WordPress.org

WordPress.org approved the plugin on 2026-12-15. The listing is <https://wordpress.org/plugins/cqc-ai-seo-optimizer/>, owned by the account `frostbyte07` (Christopher Queen, named under `Contributors` in `readme.txt`). Its SVN repository is <https://plugins.svn.wordpress.org/cqc-ai-seo-optimizer>. That repository is a release channel, not a code repository: the *Publish to WordPress.org (SVN)* job writes it, and nobody commits to it by hand.

### One-time setup (repository owner)

1. In *Settings > Environments*, create the environment `wordpress-org`, or open it if it already exists. GitHub creates a missing environment, with no rules, the first time a run uses it, so it may already be there. Under *Deployment branches and tags*, choose *Selected branches and tags* and add `main`. Confirm this rule is in place before you add the secret in step 4.
2. In that environment, turn on **Required reviewers** and add the repository owner. This is required, not optional: it is the gate that holds a release's WordPress.org publish until a person has checked the owner's site (see *How a release reaches WordPress.org*). Leave **Prevent self-review** off while the owner is the only reviewer, or nobody can approve their own release merge.
3. In that environment, add the **variable** `SVN_USERNAME` with the value `frostbyte07`. It is case sensitive. It is not a secret.
4. On wordpress.org, open the `frostbyte07` profile, then *Account & Security*, and generate an SVN password. Add it to the same environment as the **secret** `SVN_PASSWORD`, in the GitHub web form. Use the SVN password, not the account password.
5. On wordpress.org, signed in as `frostbyte07`, open the plugin's *Advanced* view and check whether **Release Confirmation** is on. If it is, every SVN commit that adds a tag also has to be confirmed in the plugin's release management screen before sites are offered it; add that confirmation after the commit in *First publish* and in each release.

Until both values exist, the job stops at its first step with an error that names the missing one, and nothing is sent. With the required reviewer set, every WordPress.org run waits for an approval, dry runs included: the environment applies to the job in every mode. If a `wporg-dry-run` dispatch starts its steps without waiting, the reviewer is not set; finish step 2 before any publish.

### How a release reaches WordPress.org

On a release merge, the *Publish to WordPress.org (SVN)* job runs after the site deploy, and only if the site deploy succeeded: a release whose site deploy fails never reaches the directory. A green deploy proves only that the files were copied, not that the site works. So the job then waits for the required reviewer, who approves it only after checking the owner's site (*Before you merge a release PR*, step 6). That approval is what makes the owner's site a test before the directory; without it, a release that breaks the site would still be published seconds after the deploy. The job:

- refuses a tag that is not the latest GitHub release, and refuses a version whose `tags/X.Y.Z` already exists in SVN;
- builds the plugin tree from `.distignore` at the tagged commit (the same files as the release zip) and checks that the `readme.txt` `Stable tag` is that version;
- mirrors the tree into `trunk/` (files dropped from the release are deleted there), copies `trunk/` to `tags/X.Y.Z`, and mirrors `.wordpress-org/` into `assets/` with image MIME types set;
- makes one SVN commit for all of it. The password goes to `svn` on stdin, never on a command line, and no third-party action sees it.

The run summary names the tag and the SVN revision. The plugin page, search results and download can take up to 6 hours to show a new version.

### Dry run

Run *Release & Deploy* from `main` with the tag and mode `wporg-dry-run`. The job checks out SVN, stages the release and prints `svn status` (`A` added, `D` deleted, `M` changed). It commits nothing. The credentials must already be set, because the first step checks them. That step reads `SVN_PASSWORD` only to check it is not empty; it runs no third-party code and GitHub masks the value. This is a deliberate trade-off, so that a dry run proves the setup before the first real publish. A dry run also waits for the required reviewer. If `tags/X.Y.Z` already exists, the dry run warns instead of failing.

### First publish: 1.8.1

1.8.1 was released before this job existed, so publish it by dispatch once:

1. Finish the one-time setup above, including the required reviewer.
2. Paste the `readme.txt` of `v1.8.1` into the [readme validator](https://wordpress.org/plugins/developers/readme-validator/). Expect no errors. The two `Release-please:` lines around `Stable tag` are markers for release-please; if the validator flags them, do not publish: move the markers out of the header in a `fix:` commit, which cuts a new patch release, and publish that release instead.
3. Run *Release & Deploy* from `main` with tag `v1.8.1` and mode `wporg-dry-run`, and approve it. Expect 49 added paths: 21 under `trunk/` (18 files, 3 folders), 22 for `tags/1.8.1` (the same plus the folder itself), and `assets/screenshot-1.png` to `assets/screenshot-6.png`. Stop if anything else appears, such as `tests/`, `docs/`, `vendor/`, dotfiles or zips.
4. Run it again with mode `wporg-publish`, and approve it. The site already runs 1.8.1, so there is no new site check to do first.
5. If the *Commit to WordPress.org* step fails with an authentication error, nothing was published (an SVN commit is all or nothing). Check `SVN_USERNAME` (`frostbyte07`, case sensitive) and `SVN_PASSWORD` (the SVN password from *Account & Security*, not the account password), then repeat step 4. This first publish is the first real use of the credentials.
6. If Release Confirmation is on (one-time setup, step 5), confirm the 1.8.1 release.
7. Within 6 hours, <https://wordpress.org/plugins/cqc-ai-seo-optimizer/> is a live plugin page at version 1.8.1 that lists **Contributors** `frostbyte07`. Record the run and the SVN revision on the tracking issue.

For the first later release that drops a file, check the `svn status` list in that run's log: the dropped path shows `D` under `trunk/` and does not appear under `tags/X.Y.Z`.

Later releases publish on the release merge, once the reviewer approves. Use `wporg-publish` again only when a release did not reach WordPress.org (its site deploy or its SVN commit failed, its publish was rejected or cancelled) and it is still the latest release.

### Fixing a bad release

WordPress.org offers sites only a higher version, and a published `tags/X.Y.Z` cannot be replaced. So:

- Fix the problem on `main` and ship a new patch release. That is the only way to reach sites that already updated.
- Do not edit or delete SVN tags by hand, and do not set `Stable tag` back to an older version: sites already on the bad version are not offered an older one.
- A `deploy` dispatch of an older tag (*Manual deploy or rollback* below) rolls back the owner's site only.

### readme.txt needs a release

The directory reads the listing (description, changelog, screenshot captions, `Tested up to`) from `readme.txt` in `tags/<Stable tag>/`. The job publishes only new versions, so a readme-only fix goes live with the next release. If it cannot wait, land it as a `fix:` commit, which cuts a patch release.

### Listing images without a release

Every release also mirrors `.wordpress-org/` into SVN `assets/`. To publish changed listing images (screenshots, `banner-772x250.png`, `banner-1544x500.png`, `icon-128x128.png`, `icon-256x256.png`) without a release:

1. Merge the image change to `main`. Use a `docs:` or `chore:` commit, so it cuts no release.
2. Run *Release & Deploy* from `main` with the latest release tag and mode `wporg-assets-dry-run`, and approve it. The log lists only `assets/` paths (`A` added, `M` changed, `D` deleted). Stop if a path you did not change shows `D`.
3. Run it again with mode `wporg-assets`, and approve it.

These modes take `.wordpress-org/` from the `main` commit the run started on, and never touch `trunk/` or `tags/`, so no plugin code reaches sites through them. They still run the package job for the tag, as every dispatch does. The job refuses to run if `.wordpress-org/` has no PNG or JPG files, because the mirror would delete every listing image, and if it holds anything other than `.png`, `.jpg`, `.jpeg`, `.gif` or `.svg` files. If nothing changed, the run commits nothing. The plugin page can take a few hours to show new images; browsers may also cache the old ones.

Three cautions:

- **Not while a release waits.** Do not start `wporg-assets` while a release run's *Publish to WordPress.org (SVN)* job waits for approval. Both use the same publish queue, so the newer run replaces the waiting publish, which then shows as *cancelled*. Approve or reject the release first.
- **Re-publishing an older tag brings back its images.** `wporg-publish` mirrors `.wordpress-org/` from the tagged commit. If the images changed on `main` after that tag, a `wporg-publish` of it (the recovery in *If a deploy fails*) deletes or reverts the newer images. Its `wporg-dry-run` shows this as `D` or `M` lines under `assets/`. After such a publish, run `wporg-assets` again from `main`. The next release carries the new images anyway.
- **Start a new run; do not re-run an old one.** *Re-run jobs* reuses the old run's commit, so it would publish the images as they were then. The dry run and the publish each take `main` as it is when they start, so do not merge image changes between the two.

### Plugin Check

Before a release PR is merged, run Plugin Check on its build: in a throwaway WordPress with the [Plugin Check](https://wordpress.org/plugins/plugin-check/) plugin active, install the zip (`wp plugin install /path/to/cqc-ai-seo-optimizer.zip`), then run `wp plugin check cqc-ai-seo-optimizer --format=table`. Expect no errors and no warnings. The three direct provider endpoints (OpenAI, OpenRouter, Anthropic) are each preceded by an annotated `phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration` line in `includes/class-cqc-yo-llm-client.php`, so that check does not report them. If it reports them again, the annotations were lost; fix that before the release.

### Release zips before 1.8.1

Releases cut before the folder change (1.5.0 to 1.8.0) carry `cqc-yoast-optimizer.zip`, whose top folder is the old `cqc-yoast-optimizer/`. Releases 1.5.0 and 1.6.0 have only that asset. Releases 1.7.0 and 1.8.0 also carry a hand-uploaded `cqc-ai-seo-optimizer-1.7.0.zip` / `cqc-ai-seo-optimizer-1.8.0.zip`, built from the tag with the top folder `cqc-ai-seo-optimizer/`. To get a `cqc-ai-seo-optimizer.zip` for an older tag, run *Release & Deploy* from `main` with that tag and mode `package-only`, or build it from a clean checkout of the tag:

```
git clone --depth 1 --branch vX.Y.Z https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer.git cqc-ai-seo-src
cd cqc-ai-seo-src
mkdir -p dist/cqc-ai-seo-optimizer && rsync -a --exclude-from=.distignore ./ dist/cqc-ai-seo-optimizer/ && (cd dist && zip -qr cqc-ai-seo-optimizer.zip cqc-ai-seo-optimizer)
```

### A site this repository deploys

The release deploy and the directory copy use the same folder, `cqc-ai-seo-optimizer`, so WordPress sees one plugin, not two. The owner's site stays on CI deploys, because the reviewer checks it before approving each release's WordPress.org publish. After each release it already runs the version the directory serves. Keep **Enable auto-updates** off there; see *Directory updates on a CI-deployed site* below.

To hand such a site to WordPress.org updates instead:

1. The repository owner removes the `SFTP_REMOTE_PATH` secret from the `production` environment, or points it at another site, so release merges stop writing over that folder. If no site is left on CI deploys, every later release run ends with a red deploy job ("SFTP_REMOTE_PATH is missing or is not the plugin folder ...") and skips WordPress.org. Then publish each release with a `wporg-dry-run` and a `wporg-publish` dispatch, after testing the zip on a site by hand.
2. Accept a WordPress.org update only from a live plugin page at <https://wordpress.org/plugins/cqc-ai-seo-optimizer/> (not a search page) that lists **Contributors** `frostbyte07`. Before the first publish there is no such page: treat any update WordPress offers for this plugin as hostile and do not install it. The main file has no `Update URI` header, so WordPress asks WordPress.org for updates by folder name.
3. Update from the Plugins screen. The update replaces the files in the same folder; there is no second copy to remove, and settings, tracking table and history stay.

A site still in the old `cqc-yoast-optimizer` folder moves to `cqc-ai-seo-optimizer` first, as described in *Moving the site to the cqc-ai-seo-optimizer folder (one time)* below. See also [Moving from the GitHub copy to the WordPress.org copy](UPGRADING.md#moving-from-the-github-copy-to-the-wordpressorg-copy) in `docs/UPGRADING.md`.

## Prerequisites

- Deploy secrets, set on the `production` environment (*Settings > Environments > production*), which allows deployments from `main` only:
  - `SFTP_SSH_KEY`: private key for the deploy user.
  - `SFTP_HOST`: the server.
  - `SFTP_PORT`: the SSH port.
  - `SFTP_USER`: the deploy user.
  - `SFTP_KNOWN_HOSTS`: the server's SSH host key, in `known_hosts` format (one or more lines). The deploy pins it with `StrictHostKeyChecking=yes` and stops with an error if the secret is empty, so it must exist before the first deploy that includes this check. To get it, run `ssh-keyscan -t ed25519 -p '<port>' '<host>' > 'known_hosts.txt'` on a trusted machine, using exactly the host and port stored in `SFTP_HOST` and `SFTP_PORT` (with a port other than 22 the lines start with `[host]:port`, and a host name that differs from `SFTP_HOST`, such as its IP address, will not match). Compare the fingerprint of each line (`ssh-keygen -l -f 'known_hosts.txt'`) with the host key fingerprint your hosting provider shows. If the provider publishes none, read it on the server through the provider's own panel terminal: `ssh-keygen -l -f '/etc/ssh/ssh_host_ed25519_key.pub'`. Paste only the plain lines for the deploy host whose fingerprint you checked. Redo this when the host's key changes on purpose, for example after a server move.
  - `SFTP_REMOTE_PATH`: the plugin's folder on the server. It must end in `/wp-content/plugins/cqc-ai-seo-optimizer` (a trailing slash is allowed) and contain no `..` and no whitespace, or the deploy stops at the check of the deploy target. Releases before this change deployed to `/wp-content/plugins/cqc-yoast-optimizer`; a site still in that folder moves once, as described in the next section.
- In *Settings > Actions > General*, "Allow GitHub Actions to create and approve pull requests" must be on, so release-please can open its PR. The release PR is opened by the workflow token, so its CI runs wait for **Approve workflows to run** on the PR. Approve them and merge once they are green. Alternatively, add a `RELEASE_DISPATCH_TOKEN` **repository** secret (a fine-grained token limited to this repository with Contents and Pull requests write access, since release-please pushes its branch, opens the PR and creates the tag and release). Then CI runs on the release PR without the approval step, and the setting above is no longer needed.
- The deploy copies files only. On a site where the plugin was never installed, activate it once by hand in **Plugins**. Activation creates the tracking table and schedules the cron sweep.
- WordPress.org publishing needs the `wordpress-org` environment (main only) with the variable `SVN_USERNAME` and the secret `SVN_PASSWORD`; see *WordPress.org > One-time setup*.

## Deploy key scope

The deploy key only needs to run rsync into the plugin folder. Limit it on the host with a forced command in the deploy user's `authorized_keys`, for example:

```
command="rrsync -wo -absolute '/path/to/wp-content/plugins/cqc-ai-seo-optimizer'",restrict ssh-ed25519 AAAA... deploy-key
```

With this line, the key can no longer open a shell, read files or reach other folders. `-absolute` is required: the workflow sends the full path in `SFTP_REMOTE_PATH`, and without `-absolute` rrsync reads that path as a folder *inside* the plugin folder, so the release lands in a nested folder and the live plugin keeps its old code. `-absolute` first shipped in rsync 3.5.0. Before you add the line, run `rrsync -help` on the host and check that it lists `-absolute`; if it does not, the host's rsync is too old for this setup, so leave the key unrestricted until it is upgraded. `-absolute` matches the real path of the folder, so if `SFTP_REMOTE_PATH` goes through a symlink, use the real path (`realpath` on the host) in both the forced command and `SFTP_REMOTE_PATH`. A target that does not match usually fails the deploy with `mkdir ... failed: No such file or directory`. `-wo` still allows the workflow's `--delete`, `--delete-delay` and `--delay-updates` (only `-ro`, `-no-del` and `-no-overwrite` would block them). `rrsync` ships with rsync, and its path differs by host. This is a host-side step for the site owner; the workflow cannot do it. Test with a `deploy` of the tag that is already live, not a dry run (a dry run can report `created directory` instead of failing). Every deploy lists every file, because the CI checkout gives all files new modification times, so the length of the list tells you nothing. The test passes when the deploy job finishes green with no `created directory` line and no `mkdir ... failed` error. Either of those means the target is nested or does not match, so remove the forced command and check the path. If more people get write access to this repository, also add a required reviewer on the `production` environment (*Settings > Environments > production*), so each deploy waits for an approval.

## If a credential leaks

Triggers: a secret-scanning alert (for example GitGuardian), a security advisory for the pinned deploy action, a lost laptop, or any sign that a key or token was seen by someone who should not have it. Rotate first, then look into the cause. The repository owner does all of this.

**`SFTP_SSH_KEY`** (the deploy key):

1. Generate a new key pair on a trusted machine: `ssh-keygen -t ed25519 -f ./deploy_key -N ''`.
2. Add the new public key to the deploy user's `authorized_keys` on the host, with the same restriction the old key had (the forced command from *Deploy key scope*, if the host supports it).
3. Replace the `SFTP_SSH_KEY` secret on the `production` environment with the new private key, without the clipboard: `gh secret set SFTP_SSH_KEY --env production -R christopherqueenconsulting/cqc-ai-seo-optimizer < ./deploy_key`. Then delete the private key file from the trusted machine.
4. Run a `deploy` of the tag that is already live (not a dry run, see *Deploy key scope*). It passes when the deploy job finishes green with no `created directory` line and no `mkdir ... failed` error. If it fails, fix the new `authorized_keys` line and repeat this step; do not do step 5 until it passes.
5. Remove the old public key from `authorized_keys`.

If the leak came from the deploy action or the runner, also check the host's SSH logs for logins you do not recognise.

**`RELEASE_DISPATCH_TOKEN`** (the fine-grained token):

1. Revoke the token in the owner's GitHub token settings.
2. Create a new fine-grained token with the same scope (this repository only, Contents and Pull requests write).
3. Replace the `RELEASE_DISPATCH_TOKEN` repository secret.
4. Check the repository's recent pushes, tags and releases for changes you did not make.

Fine-grained tokens expire. Note the expiry date of the current token in the repository owner's calendar when it is created, and recreate it before then. Without it, release-please falls back to the workflow token, and CI on the release PR waits for approval again.

**`SVN_PASSWORD`** (the WordPress.org SVN password):

1. On wordpress.org, in the `frostbyte07` profile under *Account & Security*, generate a new SVN password. This ends the old one.
2. Replace the `SVN_PASSWORD` secret on the `wordpress-org` environment.
3. Check the plugin's [SVN log](https://plugins.trac.wordpress.org/log/cqc-ai-seo-optimizer/) for commits that no *Release & Deploy* run made. If you find one, ship a new patch release from `main` at once, so sites update past the bad version, and ask the plugin review team (plugins@wordpress.org) for help.

## Moving the site to the cqc-ai-seo-optimizer folder (one time)

The plugin now deploys to the folder `cqc-ai-seo-optimizer`, the WordPress.org slug, instead of `cqc-yoast-optimizer`. Plugin Check reads the expected text domain from the install folder: the same 1.8.0 code reports 250 `WordPress.WP.I18n.TextDomainMismatch` errors and 2 warnings (`textdomain_mismatch`, `trademarked_term`) in the old folder, and no errors or warnings in the new one. WordPress.org updates also reach only a site whose folder matches the slug.

WordPress treats the two folders as two plugins. The main file name, the options, the tracking table and the cron hook names do not change, so the new copy uses the data the old copy left. Do these steps once, in this order. Each step names who does it: the **repository owner** (Christopher Queen, who holds the WordPress.org account and the repository secrets), the **site admin** (the network super admin on multisite, an administrator on a single site), and the **deployer** (whoever runs the *Release & Deploy* dispatches).

0. **Slug (done).** WordPress.org approved the plugin under the slug `cqc-ai-seo-optimizer` for the account `frostbyte07` on 2026-12-15, so this runbook and the workflow can use that folder. The main file has no `Update URI` header, so a site whose copy is in that folder asks WordPress.org for updates under that slug. Until the first release is published there, the plugin page redirects to a search page: keep auto-updates off and install no offered update (step 6 and *Directory updates on a CI-deployed site* below).
1. **Note the settings and stop any run (site admin).** In CQC AI SEO > Settings, note the **Default provider** and the **Apply mode**. Cancel any background run (CQC AI SEO > Bulk Update > **Cancel**).
2. **Change the deploy target (repository owner).** In *Settings > Environments > production*, set `SFTP_REMOTE_PATH` to the same path with `cqc-yoast-optimizer` replaced by `cqc-ai-seo-optimizer`. The order of this step and the merge of the workflow change does not matter, because either half alone fails closed at the deploy-target check, before rsync runs:
   - Secret changed, workflow change not merged: the workflow on `main` still accepts only `.../cqc-yoast-optimizer`, so a deploy ends with a red deploy job ("SFTP_REMOTE_PATH is missing or is not the plugin folder") and writes nothing. Merge the workflow change, then deploy (step 4).
   - Workflow change merged, secret not changed: the new check accepts only `.../cqc-ai-seo-optimizer`, so the deploy job is red the same way ("... (must end in /wp-content/plugins/cqc-ai-seo-optimizer)") and writes nothing. Change the secret, then deploy (step 4).

   Merging the workflow change does not deploy by itself: none of its commits is `feat:` or `fix:`, so it creates no release.
3. **Check the plugins folder (site admin, over SSH or SFTP as the deploy user).**
   - No `cqc-ai-seo-optimizer` folder may exist yet. Check that `wp-content/plugins` has no such folder and that **Plugins** (on multisite, **Network Admin > Plugins**) has no entry in it. The deploy would overwrite such a folder in place. If one exists, for example from a hand-uploaded zip, make sure it is not active on any site, then remove it with the host's file manager or SFTP, never with **Delete** (see step 7).
   - The deploy user must be able to create the folder. rsync creates the last folder of `SFTP_REMOTE_PATH` when it is missing, so the deploy user needs write access to `wp-content/plugins`. Check over SSH as that user: `test -w <plugins folder> && echo 'plugins writable' || echo 'plugins NOT writable'`. If it is not writable, create the empty folder `cqc-ai-seo-optimizer` in the host's file manager and give the deploy user write access to it.
4. **Deploy into the new folder (deployer).** Either merge the next release PR (its deploy writes the new folder), or deploy the current release now: in Actions, run *Release & Deploy* from `main` with the current tag (for example `v1.8.0`) and mode `dry-run`, read the rsync output (it should list the whole plugin as new files), then run it again with mode `deploy`. A dispatch always runs the workflow file on `main`, not the one in the tag: the tag decides only which files are packaged and deployed. So once the workflow change is merged, dispatching an older tag uses the new folder, the new deploy-target check and the new zip name. The first dispatch of a tag whose release has no `cqc-ai-seo-optimizer.zip` also attaches one to that release, in `dry-run` mode too; the old `cqc-yoast-optimizer.zip` asset stays.

   The new folder is now on the site as a second, inactive copy. WordPress does not load an inactive plugin, so the site keeps running the old copy until step 5.
5. **Switch copies on the site (site admin).** On a single site use **Plugins**. On multisite use **Network Admin > Plugins** if the plugin is network-active, or the Plugins page of each site where it is active. To find those sites: `wp site list --field=url`, then `wp plugin list --status=active --url=<site URL>` for each. A site missed here loses the plugin when the old folder is removed in step 7.
   1. **Deactivate the old copy first** (the entry whose folder is `cqc-yoast-optimizer`; hover the entry or check the activation link's `plugin=` value). Both copies declare the same functions and classes, so activating the new copy while the old one is active fails with "Plugin could not be activated because it triggered a fatal error." Deactivation removes the recurring sweep (`cqc_yo_cron_scan`) and keeps the tracking table (`cqc_yo_deactivate()`).
   2. **Activate the new copy** (folder `cqc-ai-seo-optimizer`), network-wide if the old one was network-active. Activation runs `cqc_yo_activate()`: `CQC_YO_DB::install()` uses `dbDelta`, which keeps the existing tracking table and its rows, and the sweep is scheduled again about 5 minutes later with the saved recurrence. Settings, pending changes and history carry over, because the option, meta and table names are the same. Single-post events and background-run batches that were already queued keep their hook names and run under the new copy; that is why step 1 cancels any run.
   3. **If activating the new copy fails** (for example "Plugin could not be activated because it triggered a fatal error"): activate the old `cqc-yoast-optimizer` copy again, the same way it was active before, check that the site front page and `wp-admin` load, and stop. Do not remove anything. Find the cause in the PHP error log, and see *Undo the move* below.
6. **Check the result, before removing anything (site admin).** The old folder is your fast way back, so it stays until every check passes.
   - **Plugins** lists the `cqc-ai-seo-optimizer` entry active at the deployed version, and the `cqc-yoast-optimizer` entry inactive.
   - CQC AI SEO > Settings shows the **Default provider** and **Apply mode** you noted in step 1.
   - The Dashboard still lists earlier rows.
   - If Plugin Check is installed on the site, `wp plugin check cqc-ai-seo-optimizer` (or Tools > Plugin Check) reports no text domain errors.
   - **Enable auto-updates** is off for the `cqc-ai-seo-optimizer` entry (on multisite, in **Network Admin > Plugins**). Leave it off while this repository deploys the site; see *Directory updates on a CI-deployed site* below.
   - Then do the checks in *After a deploy, check* below.

   If a check fails, deactivate the new copy, activate the old one (as in step 5) and stop. See *Undo the move*.
7. **Remove the old folder with the host's file manager or over SFTP (site admin).** Delete the `cqc-yoast-optimizer` folder from `wp-content/plugins`. **Do not** use **Delete** on the Plugins screen. Delete runs that folder's `uninstall.php`, which deletes `cqc_yo_settings` (API keys and settings), `cqc_yo_db_version`, `cqc_yo_last_cron` and `cqc_yo_run`, removes all `_cqc_yo_pending` post meta, drops `{prefix}cqc_yo_tracking` and clears the plugin's cron events and Action Scheduler actions. Those are the same names the active new copy uses. `uninstall.php` does not loop over sites: it runs once, in the context of the screen it is deleted from. On a single site that is the site itself. On multisite, Delete is offered only in Network Admin, where the context is the main site, so it erases the main site's settings and table, and those of no other site.
8. **Confirm the removal (site admin).** **Plugins** (on multisite, **Network Admin > Plugins**) has no `cqc-yoast-optimizer` entry left.

**Undo the move.** The repository owner sets `SFTP_REMOTE_PATH` back to the `cqc-yoast-optimizer` path, and the workflow change in `.github/workflows/release.yml` is reverted on `main` (both halves, or the deploy job stays red). On the site:

- If the old folder still exists (site admin): deactivate the new copy, then activate the old one, the same way as step 5.
- If the old folder has been removed:
  1. Site admin: repeat the write check in step 3 for `wp-content/plugins` as the deploy user and, if it is not writable, create an empty `cqc-yoast-optimizer` folder there that the deploy user can write.
  2. Deployer: after the revert, run *Release & Deploy* from `main` with the current tag in `dry-run` mode and read the rsync output (it should list the whole plugin as new files in `cqc-yoast-optimizer`).
  3. Deployer: run it again in `deploy` mode, which writes `cqc-yoast-optimizer` again.
  4. Site admin: deactivate the new copy, then activate the old one, the same way as step 5.

Then remove the unused `cqc-ai-seo-optimizer` folder with the file manager or SFTP, never with **Delete** (see step 7).

## Manual deploy or rollback

Run the *Release & Deploy* workflow from the Actions tab on `main`. Give it an existing release tag and a mode:

- `dry-run` (default): rsync reports what would change on the site and writes nothing there.
- `deploy`: deploys that tag to the site. Deploying an older tag is the site's rollback.
- `package-only`: rebuilds the zip and replaces the release asset, with no deploy.
- `wporg-dry-run`: shows what a WordPress.org publish would change and commits nothing (see *WordPress.org > Dry run*).
- `wporg-publish`: publishes the tag to WordPress.org. Only the latest release is accepted, and only once.
- `wporg-assets-dry-run` and `wporg-assets`: show or publish only the listing images from `main` (*Listing images without a release* above). Give the latest release tag.

The site modes never touch WordPress.org, and the `wporg-` modes never deploy the site. The rollbacks below reach the owner's site only: WordPress.org keeps serving the latest version, so a bad version there is fixed by a new patch release (see *WordPress.org > Fixing a bad release*).

In every mode except `package-only` the zip (`cqc-ai-seo-optimizer.zip`) is uploaded only if the release has none yet. A dispatch runs the workflow file on `main` against the tag's files, so an older tag deploys into today's `cqc-ai-seo-optimizer` folder. Only a tag whose commit is on `main` is accepted. The site deploy runs in the `production` environment and the WordPress.org publish in the `wordpress-org` environment; both accept runs from `main` only (repository admins can bypass that rule). A tag with no GitHub Release cannot be deployed this way.

**Directory updates on a CI-deployed site.** The main file has no `Update URI` header, so WordPress asks WordPress.org for updates to the folder `cqc-ai-seo-optimizer`. Once the slug `cqc-ai-seo-optimizer` is listed on WordPress.org, a site this repository deploys to is offered the directory's updates for that same folder. While CI deploys the site, keep **Enable auto-updates** off for this plugin (on multisite, in **Network Admin > Plugins**) and do not click **update now**. A directory update writes the same folder, so it can undo a rollback dispatch. After a release run, the site and the directory have the same version, so nothing is lost by declining the offer. Before the listing is live and lists `frostbyte07`, treat any offered update as hostile (see *WordPress.org > A site this repository deploys*). To hand a site to directory updates, follow that section.

## Repository name

The repository was renamed from `cqc-yoast-optimizer` to `cqc-ai-seo-optimizer` on 2026-12-05 to match the WordPress.org slug. GitHub redirects the old URLs: the `Plugin URI` in release 1.8.0 (earlier releases point at the company site), the links in `CHANGELOG.md` and old clones depend on that redirect. Never create, transfer or rename a repository named `cqc-yoast-optimizer` in this organization, and do not rename or delete the organization: either ends the redirect, and a repository at the old name would receive those links and any push from a stale clone. Point clones at the new URL (`git remote set-url origin https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer.git`). After a rename, check that Codecov follows it: the CI log of the PHPUnit (PHP 8.3) job must end with "Upload queued for processing complete", not "Repository not found".

## Release tags

A repository ruleset stops `v*` tags from being moved or deleted. Repository admins can bypass it. A version published to WordPress.org cannot be replaced there either. Because of this, if packaging or deploy fails after a tag exists, do not try to re-tag. Fix the problem on `main` and ship a fix release (a new patch version). For a failed deploy of an existing tag, see below.

## After a deploy, check

1. The run summary shows `Mode deploy`, the tag you expect and its commit, and, for a release merge, the WordPress.org tag and SVN revision.
2. The site front page and `wp-admin` load without a critical error.
3. **Plugins** lists CQC AI SEO Optimizer at the new version, and CQC AI SEO > Settings shows the **AI-style phrase guard** checkbox.
4. The default provider is unchanged. CQC AI SEO > Settings > **Default provider** and the Bulk Update page's first line ("... then uses **<provider>** to generate improvements") name the same provider as before the deploy. From the release that adds WordPress AI (Connectors) on, a site whose settings were saved keeps its saved provider. On a site whose settings were never saved, running WordPress 7.0 or later with AI enabled, the default becomes `wordpress`, and the Bulk Update page shows "Save the CQC AI SEO settings once to confirm WordPress AI as the provider. Nothing is sent before then." Nothing is sent through WordPress AI until someone saves the settings.
5. For an immediate check, run **Preview** on one post that shows detected issues (CQC AI SEO > Bulk Update); a post with none makes no LLM call. The result appears on that screen, with an "AI-style phrases found:" notice if the guard flagged anything. Preview writes nothing to the Dashboard, and it can cost 2 LLM calls.
6. After the next cron sweep (up to 24 hours with the default daily schedule), or a **Run now** pass (Bulk Update > **Find candidates & start**, then **Stop** after the first post), the Dashboard shows tracking messages at a plausible rate. Look for "Retried once for AI-style phrases." on some posts and for changes held for review ("AI-style phrases found ... held for review"). None at all, or the same message on every post, is worth a look.
7. Provider usage (the provider's usage page) is at most about twice the usual. A flagged post can need 2 calls. For 1.6.0, the first sweeps also re-process posts an earlier version wrote live (see *Before you merge a release PR*), so usage can run higher until that pass is done.
8. For 1.6.0 only (upgrades from 1.5.x): do the upgrade actions in [Upgrading from 1.5.x to 1.6.0](UPGRADING.md#upgrading-from-15x-to-160) in `docs/UPGRADING.md`:
   - for each post on the list you made before merging (*Before you merge a release PR*, step 4), compare it with the last revision from before the 1.5.x write and restore the full text from **Revisions**. Do not search by current size: a cut post may now be about 18,000 bytes or shorter;
   - with Polylang and the translation plugin active, check **Language (Polylang)** and **Re-translate on apply** in Settings (an earlier bug could switch them off);
   - discard pending changes for posts that are no longer published and public, or that now have a password.
9. For 1.7.0: `README.md` is no longer shipped, but a copy deployed by an earlier release stays in the plugin folder on the host, because the deploy does not delete excluded files. Remove it over SFTP or SSH if you want.
10. Within 6 hours of a release, <https://wordpress.org/plugins/cqc-ai-seo-optimizer/> shows the new version and lists **Contributors** `frostbyte07`.
11. If something fails, PHP fatal errors land in the host's PHP error log, or in `wp-content/debug.log` when `WP_DEBUG_LOG` is on.

**Roll back** if there is a fatal error, or if the guard holds every post.

## Rolling back to 1.7.0

Use this to undo the release that adds the **WordPress AI (Connectors)** provider.

1. Cancel any background run first (CQC AI SEO > Bulk Update > **Cancel**).
2. Note the **Default provider** in CQC AI SEO > Settings. If it is **WordPress AI (Connectors)**, read *Sites saved with WordPress AI* below before you go on.
3. In Actions, run *Release & Deploy* on `main` with tag `v1.7.0` and mode `dry-run`. Read the rsync output.
4. Run it again with mode `deploy`.

Release 1.7.0 is here: <https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases/tag/v1.7.0>. No database step is needed (`CQC_YO_DB::DB_VERSION` is unchanged). Sites whose default provider is OpenAI, OpenRouter or Anthropic keep working as before.

**Sites saved with WordPress AI.** 1.7.0 has no WordPress AI provider. On a site whose saved default provider is `wordpress`:

- 1.7.0 finds no API key or model for that provider, so it sends nothing. Each post with detected issues gets an ERROR row on the Dashboard ("No LLM provider configured. Add an API key in settings."), the Bulk Update page says "The default provider has no API key set", and its **Preview**, **Queue full optimization** and **Find candidates & start** buttons are disabled. Those posts are tried again once a provider is ready.
- 1.7.0's Settings page has no WordPress AI option, so the **Default provider** select shows OpenAI, its first option. Saving Settings under 1.7.0, for any reason, stores `openai`. If an OpenAI key is stored, on-save processing and the cron sweep then send posts straight to api.openai.com.
- The stored `wordpress_model` key is ignored by 1.7.0 and is harmless. A Settings save under 1.7.0 drops it.

Choose one before or right after the deploy:

- **Keep processing with a direct provider.** In Settings, pick OpenAI, OpenRouter or Anthropic, enter or confirm that provider's API key and model, set **Apply mode** to **Draft** until a **Preview** looks right, and save.
- **Pause processing until you roll forward.** Do not save Settings under 1.7.0. Nothing is sent while the provider stays `wordpress`.

**If wp-admin does not load**, do steps 1 and the provider switch with WP-CLI on the server, from the WordPress root, before step 3:

```
wp option patch update cqc_yo_run state canceled --url=<site URL> --skip-plugins=cqc-ai-seo-optimizer
wp option patch update cqc_yo_settings default_provider openai --url=<site URL> --skip-plugins=cqc-ai-seo-optimizer
wp option patch update cqc_yo_settings apply_mode draft --url=<site URL> --skip-plugins=cqc-ai-seo-optimizer
```

Use `openrouter` or `anthropic` in place of `openai` for the provider whose key is stored. `--skip-plugins` takes the plugin's folder name: use `cqc-yoast-optimizer` on a site that has not moved to the new folder yet. With no key stored for that provider nothing is sent until one is added in Settings, so enter or confirm the key there once wp-admin loads. If the first command fails because the `cqc_yo_run` option does not exist on the site named in `--url`, no background run was ever queued there; go on with the next one. If a `cqc_yo_settings` command fails, check `--url` first. Then run `wp option get cqc_yo_settings --url=<site URL> --skip-plugins=cqc-ai-seo-optimizer`: the option exists only once Settings has been saved on that site. If it reports that the option does not exist, that site runs on the defaults (Apply mode Draft; default provider `openai`, or `wordpress` where WordPress AI is available, and nothing is sent through WordPress AI before a first save); go on. If the option exists and the patch still fails, stop. Skip the provider command to pause processing instead. `--url` names the site: on multisite, WP-CLI without it reads the main site, not the site where the plugin is active, so run the commands once for each site where the plugin is active (list the sites with `wp site list --field=url`, then `wp plugin list --status=active --url=<site URL>`); on a single site use the site's address.

After you roll forward again, the saved provider is whatever was stored under 1.7.0. Select **WordPress AI (Connectors)** again in Settings if you want it back.

After a rollback, do the checks in *After a deploy, check*, but expect **CQC AI SEO Optimizer 1.7.0** on the Plugins screen and no WordPress AI option in Settings.

## Rolling back to 1.6.0

Use this to undo a 1.7.0 deploy.

1. Cancel any background run first (CQC AI SEO > Bulk Update > **Cancel**).
2. In Actions, run *Release & Deploy* on `main` with tag `v1.6.0` and mode `dry-run`. Read the rsync output.
3. Run it again with mode `deploy`.

If wp-admin does not load, cancel the run with WP-CLI in place of step 1, before step 2: use the first command shown in *Rolling back to 1.5.0* below (1.6.0 has no long-post bug, so the Apply mode can stay as it is). If neither wp-admin nor WP-CLI is available, the rollback can still go ahead: a run left going resumes under 1.6.0, which has no long-post bug.

Release 1.6.0 is here: <https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases/tag/v1.6.0>. No database step is needed (`CQC_YO_DB::DB_VERSION` is unchanged). What changes back for the site:

- The plugin is named CQC Yoast SEO Optimizer again, and the admin menu reads **Yoast Optimizer**, so the menu paths in this runbook no longer match the screen.
- The progress log on the Bulk Update page inserts post titles as HTML again. This is a security regression: markup or script in a post title runs in the browser of the admin who watches the log. WordPress filters titles from users without the `unfiltered_html` capability, so the exposure is titles set by trusted accounts, importers or code. While on 1.6.0, do not start a Bulk Update **Run now** pass unless you trust every source of post titles, and roll forward to a fixed release as soon as you can.
- The Preview result on the Bulk Update page inserts the server's message as HTML again, both when the preview returns an error and when the request fails. An LLM or provider error carries up to 500 characters of the provider's reply or the model's output, so a post body written to steer the model, or a hostile provider or proxy reply, can run script in the browser of the admin who clicks **Preview**. While on 1.6.0, do not preview posts from authors you do not trust, and roll forward as soon as you can.
- Posts of a post type that is not publicly viewable are picked for processing again (they are still never sent).
- **Apply to live post** stays disabled after a refused apply until the page is reloaded.
- Uninstall again leaves the background-run state, its lock, two scheduled events and queued Action Scheduler actions behind.
- The admin screens are no longer translatable, and `README.md` ships again with the plugin files.

After you roll forward again, check for signs that either regression was used while the site ran 1.6.0: post titles, user accounts and plugins changed in that window that you do not recognise.

After a rollback, do the checks in *After a deploy, check*, but expect **CQC Yoast SEO Optimizer 1.6.0** on the Plugins screen and the menu paths **Yoast Optimizer > Bulk Update** and **Yoast Optimizer > Settings**.

## Rolling back to 1.5.0

1. Cancel any background run first (CQC AI SEO > Bulk Update > **Cancel**). A run left *Running* resumes on the next cron sweep; one started with **Use my Settings default** uses the Apply mode set in Settings then, and one started with **Draft** or **Auto** keeps that mode.
2. Set **Apply mode** to **Draft** (CQC AI SEO > Settings), because 1.5.0 has the long-post bug described below.
3. In Actions, run *Release & Deploy* on `main` with tag `v1.5.0` and mode `dry-run`. Read the rsync output.
4. Run it again with mode `deploy`.

**If wp-admin does not load** (for example after a fatal error), do steps 1 and 2 with WP-CLI on the server, from the WordPress root, before step 3. Run `wp` as the site's own user (for example `sudo -u '<site user>' wp ...`), never as root and never with `--allow-root`:

```
wp option patch update cqc_yo_run state canceled --url=<site URL> --skip-plugins=cqc-ai-seo-optimizer
wp option patch update cqc_yo_settings apply_mode draft --url=<site URL> --skip-plugins=cqc-ai-seo-optimizer
```

`--skip-plugins` keeps WP-CLI working when the plugin itself causes the fatal error. Its value is the plugin's folder name: use `cqc-yoast-optimizer` on a site that has not moved to the new folder yet. If the first command fails because the `cqc_yo_run` option does not exist on the site named in `--url`, no background run was ever queued there; go on with the second. If the `cqc_yo_settings` command fails, check `--url` first, then run `wp option get cqc_yo_settings --url=<site URL> --skip-plugins=cqc-ai-seo-optimizer`. If the option does not exist, the site has never saved Settings and 1.5.0's default Apply mode is already Draft; go on. If it exists and the patch still fails, stop: do not deploy 1.5.0 until Draft is set on every site where the plugin is active. `--url` names the site: on multisite, WP-CLI without it reads the main site, not the site where the plugin is active, so run the commands once for each site where the plugin is active (list the sites with `wp site list --field=url`, then `wp plugin list --status=active --url=<site URL>`); on a single site use the site's address.

A batch stops as soon as the run's state is not `running`. If neither wp-admin nor WP-CLI is available, do not roll back to 1.5.0; ship a fix release instead (see *Release tags* above).

Release 1.5.0 is here: <https://github.com/christopherqueenconsulting/cqc-ai-seo-optimizer/releases/tag/v1.5.0>. What changes for the site:

- 1.5.0 has the long-post content-loss bug. An Auto run, **Apply to live post** or **Apply all** can cut a post over 18,000 bytes. Before you roll back, set **Apply mode** to **Draft** (CQC AI SEO > Settings), and after the rollback do not apply body changes on long posts.
- The progress log on the Bulk Update page inserts post titles as HTML, and the Preview result inserts error messages as HTML: the same two security regressions described under *Rolling back to 1.6.0*.
- 1.5.0 has no AI-style phrase guard. Pending changes that the guard held for review lose their hold, and **Apply all** would apply them. Review or discard them first.
- The `slop_*` settings stay in the database and do nothing.
- There is no tracking-table change between 1.5.0 and the guard release (`CQC_YO_DB::DB_VERSION` is unchanged), so a rollback needs no database step.

## If a deploy fails

A push to `main` does not retry it. Deploys use `rsync --delete --delete-delay --delay-updates`. Updated files are staged in a `.~tmp~` folder inside each target folder and renamed into place in rapid succession at the end, and files dropped from the release are deleted after that. An interrupted run usually leaves the previous version. A run that dies during the final renames can leave a mix. This is not atomic, so after a failure check the site and treat it as possibly part-updated until a deploy succeeds. Interrupted runs can leave `.~tmp~` folders in the plugin folder. A later successful deploy normally removes them, but a leftover for a file the next release does not change stays, so delete any `.~tmp~` folder by hand once the site is healthy. List them first, and review the list before you remove anything: `find '/path/to/wp-content/plugins/cqc-ai-seo-optimizer' -maxdepth 2 -name '.~tmp~' -type d`. That needs SSH or SFTP access to the plugin folder on the host, which the site owner has; the workflow cannot do it.

Dispatch the workflow with the new tag in `deploy` mode. Use **Re-run failed jobs** only if no newer release has deployed since, because re-running an older run deploys its older tag. A deploy that shows as *cancelled* was cancelled by hand or replaced by a newer queued run, so check that a later deploy succeeded. Logs are in that run.

When the deploy job succeeds, the run summary names the mode, tag and commit. The successful deploy in `deploy` mode, or from a release merge, that finished last (newest finish time, not newest start) is the version on the site. Dry runs write nothing. The *production* environment page lists these runs too, including dry runs, under the workflow's own commit.

If packaging or deploy fails after the tag exists, the tag cannot be moved (see Release tags). Recover with a fix release, not a re-tag.

**`Another instance of rrsync is already accessing this directory`.** Two deploys overlapped (a dry run and a live deploy use separate queues). Nothing was written by the refused run. Dispatch it again once the other run has finished.

**`Host key verification failed` or `REMOTE HOST IDENTIFICATION HAS CHANGED`.** The server's SSH host key no longer matches `SFTP_KNOWN_HOSTS`. Do not re-run `ssh-keyscan` and paste the result: that removes the protection. The repository owner compares the server's current fingerprint with the one the hosting provider publishes, or reads it through the provider's panel terminal (`ssh-keygen -l -f '/etc/ssh/ssh_host_ed25519_key.pub'`). Update `SFTP_KNOWN_HOSTS` only if they match and the change was expected (a server move or rebuild). If they do not match, treat it as an incident: do not deploy, and follow *If a credential leaks*.

**WordPress.org publish failed, was skipped, was rejected or was cancelled.** An SVN commit is all or nothing, so a failed commit published nothing. The job is skipped when the site deploy failed; fix and redeploy the site first. It shows as *cancelled* when a newer run in the same queue replaced it while it waited, for example a `wporg-publish` dispatch queued while a release run waited for approval, or one dry run replacing another (`dry-run`, `wporg-dry-run` and `wporg-assets-dry-run` share the workflow's dry queue). A rejected publish was stopped on purpose; ship the fix as a new release. Otherwise, if the release is still the latest, run *Release & Deploy* from `main` with that tag in `wporg-dry-run` mode, then in `wporg-publish` mode. If the error says `tags/X.Y.Z` already exists, that version is already on WordPress.org; check the plugin page. If listing images changed on `main` after that tag, read the cautions in *Listing images without a release* first. An authentication error means `SVN_USERNAME` or `SVN_PASSWORD` is wrong (the username is case sensitive).

**Release PR merged, but no tag or release.** A queued run can be replaced by a newer push before it starts (see the concurrency note in the workflow). release-please creates the release for a merged release PR on its next run, so re-run the *Release & Deploy* run of the merge commit (**Re-run all jobs**), or merge the next change. Then check that the tag, the release with its zip, a successful deploy job and a successful WordPress.org job exist.

## Before you deactivate

Cancel any background run (CQC AI SEO > Bulk Update > **Cancel**) before you deactivate the plugin, as before a deploy or rollback. A run left *Running* is saved in the database and resumes on the next cron sweep after the plugin is active again.

## Database changes

A rollback replaces the plugin files only. If a future version changes the tracking-table schema (`CQC_YO_DB::DB_VERSION`), rolling back does not undo it.
