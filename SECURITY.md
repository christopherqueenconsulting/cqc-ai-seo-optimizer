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
| `codeql.yml` | `assets/admin.js` and the GitHub Actions workflows (CodeQL has no PHP support) | nothing by itself; runs only while the repository is public, and findings appear in code scanning |
| `dependabot.yml` | Composer dev dependencies and GitHub Actions versions, weekly | n/a (opens PRs) |
| `denylist-guard.yml` | The tree and the full git history against the hashed terms in `denylist.sha256` (prints per-hash counts, never a term) | any hash with a hit |
| GitHub secret scanning (repository setting) | Known secret formats in pushes, with push protection | a push that contains a detected secret |

Notes for whoever maintains this repository:

- **Secret used:** `GITGUARDIAN_API_KEY`, an Actions secret provided by the
  owning GitHub organization.
- **Skipped runs are not scans.** Dependabot PRs skip all three scanners, and
  fork PRs skip the GitGuardian job (secrets are withheld from forks; the
  GitGuardian GitHub App check covers them instead). A skipped check counts as
  passing, so "green" on those PRs does not mean "scanned". The same holds
  for CodeQL while the repository is private. Every merge is scanned again on
  `main`.
- **While the repository is private:** CodeQL is skipped (its licence covers
  open-source code, and code scanning needs GitHub Code Security). Semgrep
  still runs and keeps its SARIF as a 7-day `semgrep-sarif` artifact. Once the
  repository is public, both upload to code scanning automatically.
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
   be in a published release.
2. Remove it from the working tree in a normal PR.
3. Decide separately whether the git history needs a rewrite. That is a
   destructive change and needs the repository owner's approval.
4. Resolve the GitGuardian incident with a note of what was rotated.

## Checklist when switching the repository to public

- [ ] Code scanning shows results under both the CodeQL and the `semgrep`
      categories after the first push to `main`.
- [x] CodeQL **default setup** stays off. It conflicts with the advanced
      workflow in `codeql.yml`.
- [x] The GitGuardian GitHub App is installed for this repository, so fork PRs
      are scanned.
- [x] Private vulnerability reporting is turned on (Settings → Code security).
- [ ] Decide which checks become required on `main`.
