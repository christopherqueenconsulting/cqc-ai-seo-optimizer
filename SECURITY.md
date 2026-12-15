# Security

## Reporting a vulnerability

Please report security issues privately through GitHub's
[private vulnerability reporting](https://docs.github.com/en/code-security/security-advisories/guidance-on-reporting-and-writing-information-about-vulnerabilities/privately-reporting-a-security-vulnerability)
on this repository ("Security and quality" tab, then "Report a vulnerability"). Do not open a
public issue for a security problem.

## Automated checks

| Workflow | What it checks | Blocks on |
|---|---|---|
| `gitguardian-scan.yml` | Secrets in the commits of each push to `main` and each same-repo PR | any detected secret |
| `semgrep.yml` | PHP code, with the `p/php` and `p/phpcs-security-audit` rule packs | ERROR-severity findings (WARNING and INFO are reported, not blocking) |
| `codeql.yml` | `assets/admin.js` and the GitHub Actions workflows (CodeQL has no PHP support) | nothing by itself; findings appear in code scanning |
| `dependabot.yml` | Composer dev dependencies and GitHub Actions versions, weekly | n/a (opens PRs) |
| `denylist-guard.yml` | The tree and the full git history against the hashed terms in `denylist.sha256` (prints per-hash counts, never a term). On a PR it runs the base branch's copies of the guard and the list. See [Maintaining denylist.sha256](#maintaining-denylistsha256) | any hash with a hit, or a failed history scan |
| GitHub secret scanning (repository setting) | Known secret formats in pushes, with push protection | a push that contains a detected secret |

Notes for whoever maintains this repository:

- **Secret used:** `GITGUARDIAN_API_KEY`, an Actions secret provided by the
  owning GitHub organization.
- **Skipped runs are not scans.** Dependabot PRs skip GitGuardian, Semgrep and
  CodeQL. Fork PRs skip the GitGuardian job (secrets are withheld from forks;
  the GitGuardian GitHub App check covers them instead). A skipped check counts
  as passing, so "green" on those PRs does not mean "scanned". Every merge is
  scanned again on `main`. The denylist guard has no skip condition: it runs
  on Dependabot PRs and on fork PRs, and a fork PR's runs wait until a
  maintainer approves them.
- **Code scanning:** CodeQL and Semgrep upload their results to code scanning
  on pushes to `main`, on same-repository PRs and on the weekly CodeQL
  schedule. Fork PRs are analysed but not uploaded (their token is read-only);
  their results stay in the 7-day `codeql-sarif` and `semgrep-sarif`
  artifacts.
- **Who is alerted:** GitHub notifies only the user who triggered a failed
  run (for the weekly CodeQL schedule, the user who last changed its cron).
  Nobody else is alerted, so whoever merges to `main` watches its checks.
- **Suppressing a false positive:** add an inline
  `// nosemgrep: <rule-id> -- <reason>` comment on the flagged line so the
  exception is visible in review. Do not add `.semgrepignore` entries for
  whole files.

## If a real secret is detected

1. Revoke or rotate the credential at its provider first. Removing it from git
   does not make it safe; assume it is compromised, and assume it may already
   be in a published release. Releases are also published to the WordPress.org
   SVN repository, whose history the owner cannot rewrite.
2. Remove it from the working tree in a normal PR.
3. Decide separately whether the git history needs a rewrite. That is a
   destructive change and needs the repository owner's approval.
4. Resolve the GitGuardian incident with a note of what was rotated.

## Release targets

A release is deployed to the owner's site over SSH and published to the
WordPress.org plugin directory over SVN, both from
`.github/workflows/release.yml`. What protects the WordPress.org publish:

- The SVN password is a secret of the `wordpress-org` environment, which
  accepts runs from `main` only. No other job and no pull request can read it.
- That environment has a required reviewer. On a release merge the publish
  waits until the site deploy succeeded and the reviewer has checked the
  owner's site and approved it.
- Only the latest GitHub release can be published, and only once per version.
- No third-party action runs in that job. The password reaches `svn` on stdin,
  never on a command line.

How to rotate these credentials: *If a credential leaks* in
[docs/RELEASING.md](docs/RELEASING.md#if-a-credential-leaks).

## Maintaining denylist.sha256

`denylist.sha256` holds one SHA-256 hash per line of a term that must never
appear in this repository. `scripts/denylist_guard.py` hashes every candidate
string in the tree and in the full git history and compares the hashes, so
the terms themselves are never committed.

**The hashes are public and unsalted.** Anyone can hash a short list of
guesses and see which ones are in the file. Never add a term that can be
guessed from a short list: names of people, clients, prospects or students,
or private hostnames. Those need a private, keyed (HMAC) check whose key is a
secret, not this file.

Rules for a term:

- One token made only of `a-z`, `0-9` and `_ . : @ / + -`, starting and ending
  with a letter or digit. A term with a space or any other character never
  matches.
- The guard folds the text before hashing: Unicode NFKC, zero-width characters
  removed, common Cyrillic and Greek look-alike letters changed to Latin, then
  lowercased. Hash the term the same way (the command below does).
- Hash the term with no trailing newline.
- Short terms match inside longer words: every substring of 3 or more letters
  and digits is a candidate, so `acme` also matches `acmecorp`. Use terms of 3
  or more characters, and specific enough not to hit ordinary words.
- After adding or removing hashes, update the `distinct terms hashed` line in
  the file header. Do not list a hash twice.

Hash a term from the repository root (Python 3 standard library only; it uses
the guard's own folding, and strips a trailing newline):

```sh
denylist_hash() {
  python3 -B -c 'import sys
sys.path.insert(0, "scripts")
import denylist_guard as g
t = g.normalise(sys.stdin.read().strip())
if not g.TOKEN_RE.fullmatch(t):
    sys.exit("not one token: use a-z 0-9 _ . : @ / + - only, no spaces")
print(g.sha256_hex(t))'
}
read -r term                      # type the term; it stays out of shell history
printf '%s' "$term" | denylist_hash >> denylist.sha256
unset term
```

Self-test, to confirm a hash built this way is detected:

```sh
scratch="$(mktemp -d)"
printf '%s' 'zz-selftest-term' | denylist_hash > "$scratch/denylist.sha256"
printf 'planted zz-selftest-term here\n' > "$scratch/planted.txt"
python3 -B scripts/denylist_guard.py --denylist "$scratch/denylist.sha256" \
  --root "$scratch" --no-history
# expected last line: denylist-guard: HIT  entries=1  tree_hits=1  history_hits=0
rm -r "$scratch"
```

A PR that changes `denylist.sha256` or `scripts/denylist_guard.py` is still
judged by the base branch's copies; the new copies take effect once it merges.
The workflow file itself is not protected this way: a PR that edits
`.github/workflows/denylist-guard.yml` changes what runs, so review every
workflow change before merging it.

## If the denylist guard reports a hit

1. The report shows which hash hit (its first 12 hex characters) and whether
   the hit is in the tree, the history or both. It never shows the text or the
   file, by design. Match the hash prefix to a term in your private list, then
   find it locally:
   - tree: `git grep -n -i -- "$term"`
   - history: `git log --all -i -S"$term" --oneline` (file contents) and
     `git log --all -i --grep="$term" --oneline` (commit messages); also check
     author lines, file names (`git log --all --name-only --format=`) and
     branch and tag names (`git for-each-ref`).

   The guard also matches the term with `_`, `.` or other separators in place
   of `-`, inside longer words, and inside base64 or hex text, so try those
   forms if a plain search finds nothing.
2. **Tree hit:** remove the text in a normal PR. If it is a credential,
   follow [If a real secret is detected](#if-a-real-secret-is-detected) first.
3. **History-only hit:** the guard scans every branch and tag (`git log
   --all`), so one stale branch fails every run. If the text is only on a
   branch that is no longer needed, deleting that branch clears it. If it is
   in `main`'s history, removing it needs a history rewrite, which is
   destructive and needs the repository owner's approval. A rewrite does not
   reach clones, forks or pull-request refs already on GitHub, so treat the
   term as already public.
4. **False positive** (the term hits an unrelated word): replace the hash with
   the hash of a more specific form of the term, or remove it, in a PR that
   says why. That PR is still judged by the base branch's list and shows the
   hit; the owner reviews and merges it, and later runs use the new list.
   Never remove a hash only to turn a real hit green.

## Checklist when switching the repository to public

- [ ] Code scanning shows results under both the CodeQL and the `semgrep`
      categories after the first push to `main`.
- [x] CodeQL **default setup** stays off. It conflicts with the advanced
      workflow in `codeql.yml`.
- [x] The GitGuardian GitHub App is installed for this repository, so fork PRs
      are scanned.
- [x] Private vulnerability reporting is turned on (Settings > Code security).
- [ ] Decide which checks become required on `main`.
