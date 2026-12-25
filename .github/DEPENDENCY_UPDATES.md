# Composer security updates

Enable the dependency graph, Dependabot alerts and Dependabot security updates in
the repository settings. Dependabot opens security pull requests for available
fixes. Regular Composer version updates are disabled. The daily Composer audit
also checks the locked development dependencies.

## When a pull request can merge automatically

Set the Actions repository variable `COMPOSER_SECURITY_AUTOMERGE` to `true` to
opt in. Set it to `false` or remove it to pause automatic merges. Set
`COMPOSER_SECURITY_REVIEWER` to a GitHub username without the @ sign for a
mention on a failed Dependabot check.

The merge job requires all of the following.

- The pull request comes from Dependabot in this repository. Its only commit
  is signed, based on the current main branch and changes only `composer.lock`.
- Every changed package is affected by an advisory on main. Only the patch
  component of stable versions increases. The result matches a fresh Composer
  resolution from main and passes a second audit.
- The pull request passes the full application checks and the security audit.
  The tested revision must still match the pull request at merge time.

Minor and major upgrades, mixed groups and other changes require manual review.
If main moved, ask Dependabot to rebase the pull request and wait for fresh
checks. The merge job never approves reviews or deploys the application.

## When the daily audit fails

Check the **Dependency security** run and the open Dependabot pull requests.
A Composer advisory can appear before GitHub offers a fix. If a compatible
update resolves all advisories, the failed run on main includes a
`composer-security-patch` artifact for seven days. The patch passes Composer
validation and audit. It still needs application tests in a pull request.
If no compatible fix exists, review the advisory and constraints manually.
