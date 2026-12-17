# H&S Code Release and Deployment Guide

This document outlines the release and deployment workflow for the HSDP application.

## Overview
- Releases follow [SEMVER](https://semver.org/) conventions: major, minor, patch.
- Day-to-day development work merges into the current `<major>.x` branch.
- Staging should track the `<major>.x-build` artifact branch generated from the current `<major>.x` branch.
- Production releases are created by merging a release pull request into `main`.
- PRs must pass all required GitHub Actions checks.
- PR labels (`major`, `minor`, `patch`) are required to trigger automation.
- When a release pull request is merged into `main`, automation creates a deployment artifact/tag and a new GitHub release.
- The deployment artifact is a tag named `YYYY-MM-DD_VERSION` (e.g., `2026-05-21_12.1.1`).
- Manual database backups are required before production deployment.

See also: [Branching Strategy](BranchingStrategy.md)

## Release Types
Release steps depend on the release type. Deployment steps are the same for both.

| Type | Use when | Branches from | Release steps |
|---|---|---|---|
| Regular release | Shipping work already merged into `<major>.x` | `<major>.x` | [Create a New Release](#create-a-new-release) |
| Hotfix release | A fix, such as a critical security update, must reach production without the unreleased work in `<major>.x` | The latest release tag | [Create a Hotfix Release](#create-a-hotfix-release) |

After either release, follow [Deploy the Release Code Artifact to Production](#deploy-the-release-code-artifact-to-production).

## Requirements
*See [H&S Development Requirements](DevelopmentRequirements.md)*

## Create Database Backups

Running backups before the release ensures they are completed by the time the artifact is ready to deploy. This step may be skipped if deployment will occur significantly later (e.g., after hours).

- Open the application in the Acquia Cloud UI.
- Log in and select the HumSci Gryphon application.
- To backup all databases on Production:
  1. Click the icon next to the “Databases” tab for Prod.
  2. Check “Select All”.
  3. Click “Continue” and then “Back Up”.
- The modal may take some time to disappear as it processes after clicking the “Back Up” button. Do not click the button more than once.

## Create a New Release
### Prep the Code Locally
```bash
git checkout main && git fetch && git pull
git checkout CURRENT_MAJOR_BRANCH && git fetch && git pull
git checkout -b RELEASE_BRANCH
composer install

# Example:
git checkout main && git fetch && git pull
git checkout 12.x && git fetch && git pull
git checkout -b 12.1.1-release
composer install
```

### Create a Deployment Ticket
- Create a new JIRA ticket for the release deployment.
- Clone a previous deployment ticket (e.g., `DEPLOY | <VERSION> <DATE>`).
- Assign to yourself and set the due date.
- Add the "Deployment" label and any other relevant labels.
- Use the format: `DEPLOY | VERSION DATE` for the ticket title.
- This ticket will track all steps of the release and deployment process.

### Prepare for Release
- Ensure all code for the release is merged into the current major development branch before creating the release branch.
- Create a short-lived release branch from the current major development branch.
- Review code changes and determine the next version using [SEMVER](https://semver.org/):
	- **Major**: Incompatible API changes (e.g., `12.0.0`). This typically entails a Drupal core major version upgrade or breaking changes.
	- **Minor**: New functionality, backward compatible (e.g., `12.1.0`)
	- **Patch**: Bug fixes, backward compatible (e.g., `12.1.1`)
- Use `git log` to compare changes between the current release and main:
	```bash
	git log ^main CURRENT_MAJOR_BRANCH --oneline
	```
- Check the [GitHub releases page](https://github.com/SU-HSDO/suhumsci/releases) to review the last release version and changelog.

### Update Version Numbers
- Update the version number in:
	- `docroot/profiles/humsci/su_humsci_profile/su_humsci_profile.info.yml`
- Commit and push changes:
	```bash
	git add . && git commit -m "Updates for release."
	git push
	```

### Create the Release PR
- Push the new release branch to GitHub.
- Open a pull request from `RELEASE_BRANCH` into `main`.
- Use a PR title that matches the target version number (e.g., `12.1.1`).
- Confirm the PR contains only the code intended for the release.

### Update the Release PR
- Set the PR title to the version (e.g., `12.1.1`).
- Apply the correct `major`, `minor`, or `patch` label. This label triggers the automation that creates the GitHub release and deployment artifact.
- Double-check the base branch is `main`.
- Update the PR description with release notes if applicable.
- Review changes and confirm SEMVER alignment.

> **Warning:** Double-check the PR label. The label must be correct (`major`, `minor`, or `patch`); GitHub Actions will not trigger without it.

### Merge the Release PR
- Wait for all GitHub Actions tests to pass.
- Confirm the correct PR label is applied before merging.
- Merge the PR using a **merge commit** (not squash merge).
- The merge commit subject should be the version number (e.g., `12.1.1`).

> **Note:** Syncing `main` back into the current `<major>.x` branch is not part of the release process. Every release branch is created from `<major>.x`, so `main` contains nothing that `<major>.x` does not already have. Hotfix releases are the exception; see [Create a Hotfix Release](#create-a-hotfix-release). If a change is ever merged directly into `main` outside a release, follow the policy in [Branching Strategy](BranchingStrategy.md).

### Confirm Automation (Release PR Merge)
When the release PR is merged into `main`, GitHub Actions automatically:
- Creates a new GitHub release with the version number.
- Creates a deployment artifact tag (format: `YYYY-MM-DD_VERSION`, e.g., `2026-06-03_12.0.0`).
- Pushes the deployment artifact to Acquia Cloud.

Verify the automation completed successfully:
- Check the [GitHub releases page](https://github.com/SU-HSDO/suhumsci/releases) for the new release.
- Verify the deployment artifact in Acquia Cloud UI.

### Generate Composer Lock Diff for Release Notes
After confirming the automation, generate a summary of updated dependencies:

- Use the `composer-lock-diff` package (included in this repo):
	```bash
	git fetch
	composer-lock-diff --md --from=PREVIOUS_VERSION --to=NEW_VERSION

	# Example:
	composer-lock-diff --md --from=11.28.2 --to=12.0.0
	```
- Add the markdown output to the GitHub release notes.
- Keep the "Full Changelog" link and paste the dependency diff at the bottom.

### Notify Teams of Release
Announce the new release in relevant Slack channels:

- **Client channel:**
	> A new 12.1.1 release has been created. The deployment to production will [begin momentarily / take place later tonight].

- **Internal developer channel:**
	> A new 12.1.1 release was created for suhumsci. The deployment to production will [take place momentarily / take place later tonight after hours]. Use the `<major>.x` branch as normal.

> **Note:** The release has been created and the deployment artifact is ready, but production deployment has not yet occurred. The next step is to deploy to production, which is the true “point of no return”.

## Create a Hotfix Release

Use a hotfix release when a fix must reach production before the work already merged into `<major>.x` is ready to ship, such as a critical security advisory. The hotfix branch starts from the latest release tag, so the release contains only the hotfix.

> **Important:** A regular release only contains code that was already reviewed and merged through other pull requests. A hotfix release contains new code that wasn't. Label it as a hotfix in the branch name, PR title and merge commit, so reviewers and anyone reading the history know to review the full diff.

### Create the Hotfix Branch
```bash
git fetch --tags origin
git checkout -b <TICKET>--<VERSION>-hotfix <LATEST_RELEASE_TAG>
composer install

# Example:
git fetch --tags origin
git checkout -b HSD8-1234--12.12.1-hotfix 12.12.0
composer install
```

Use the hotfix ticket as the deployment ticket.

### Install a Baseline Site
Install the default site on the release tag's code before changing anything. The second `ci` must report no changes:
```bash
drush @default.local si su_humsci_profile -y
drush @default.local ci -y && drush @default.local ci -y
```

### Update Packages for Security Advisories
Skip this section if the hotfix isn't a security update.

1. List the advisories that affect the locked packages:
	```bash
	composer audit
	```
1. Update each affected package by name. If a package needs newer dependencies, add them by name. Don't use `--with-dependencies`; it also updates unrelated packages.
	```bash
	composer update <PACKAGE> <PACKAGE>

	# Example:
	composer update "drupal/core*" "symfony/*" drupal/samlauth
	```
1. If a fix needs a constraint change in `composer.json`, decide from the advisory's risk and whether the affected code is enabled. Change the constraint in the hotfix when the vulnerability is critical. Otherwise, defer it to its own ticket.
1. Run `composer audit` again. List each remaining advisory, and why it remains, in the release PR.

### Make Code Changes
Skip this section if the hotfix only updates packages.

- Make only the changes the hotfix needs.
- Cherry-pick a commit from `<major>.x` only if the hotfix can't work without it.

### Verify the Hotfix
1. Run database updates, export config, and import it twice. Commit any exported config. The second `ci` must report no changes:
	```bash
	drush @default.local updatedb -y
	drush @default.local config-export -y
	drush @default.local ci -y && drush @default.local ci -y
	```
1. Run `vendor/bin/phpcs` and `vendor/bin/phpstan` on changed PHP files, and run the tests. See [Testing](Testing.md).

### Release the Hotfix
Follow the steps from [Update Version Numbers](#update-version-numbers) through [Notify Teams of Release](#notify-teams-of-release), with these differences:
- Open the release PR from the hotfix branch into `main`.
- Use the next patch version and the `patch` label.
- Title the PR with the version, the hotfix type, the ticket and a summary:
	```text
	<VERSION> | <Hotfix or Security Hotfix> | <TICKET>: <SUMMARY>

	# Example:
	12.12.1 | Security Hotfix | HSD8-1234: Drupal core security update (SA-CORE-2026-001)
	```
- Start the PR description by stating that the release is a hotfix built from the release tag, and that its changes were not merged through any other pull request.
- Merge the PR using a **squash merge** (not a merge commit). Use the full PR title as the commit subject, not only the version number. The hotfix branch takes the place of a feature branch, and feature branches are squash-merged.

Then take database backups and deploy as for any release.

### Merge Main Back into the Development Branch
Merge `main` into `<major>.x` through a pull request after the hotfix release PR is merged. Do this before the next release, or the next release PR will conflict with `main`.
```bash
git fetch origin
git checkout -b <TICKET>--<VERSION>-merge-main origin/<major>.x
git merge origin/main

# Example:
git fetch origin
git checkout -b HSD8-1234--12.12.1-merge-main origin/12.x
git merge origin/main
```
1. If `composer.lock` conflicts, keep the `<major>.x` version and rerun the hotfix's `composer update` command. Don't edit `composer.lock` by hand:
	```bash
	git checkout --ours composer.lock
	composer update <PACKAGE> <PACKAGE>
	git add composer.lock
	```
1. Confirm the version in `su_humsci_profile.info.yml` is still `<major>.x-dev`.
1. Commit the merge, push, and open the pull request into `<major>.x`. Title it after the hotfix:
	```text
	Merge <VERSION> <Hotfix or Security Hotfix> | <TICKET> into <major>.x

	# Example:
	Merge 12.12.1 Security Hotfix | HSD8-1234 into 12.x
	```
1. Merge the PR using a **merge commit** (not squash merge), with the PR title as the commit subject, so `main` becomes part of the `<major>.x` history.

## Deploy the Release Code Artifact to Production

> **Note:** Before deploying to production, verify all steps and details above. If anything feels off, pause and ask for a second opinion.

### Prerequisites for Deployment
- Open the application in the Acquia Cloud UI.
- Log in and select the HumSci Gryphon application.
- Verify that the deployment artifact exists (e.g., `tags/2026-06-03_12.1.1`).

### Deploy the Artifact to Production
In Acquia Cloud UI:
1. Click the icon next to the "Code" tab for Prod.
2. Select the deployment artifact tag (e.g., `2026-06-03_12.1.1`).
3. Click "Continue" and then "Switch" to start deployment.

### Staging Deployment Note
- Staging should continue to track the current `<major>.x-build` branch.
- The artifact deploy command appends `-build` to a branch name when no explicit artifact branch name is provided.
- The production release workflow does not change the staging branch.

### Monitor Deployment
- Monitor progress in Acquia Cloud UI and Slack alerts.
- Once complete, confirm all sites deployed successfully.
- Announce success in Slack channels.
- If any sites failed, follow troubleshooting steps below.
  - If there is a new site provisioned in the release, the updates will run and "fail" on this site. This is not a failure, since there is no site installed yet.

Announce the successful deployment in relevant Slack channels.

## Troubleshooting a Deployment

> **Note:** If a site failed to update, investigate using the deployment task log in Acquia Cloud UI. This log indicates which sites failed to update at the bottom.

For major failures or critical troubleshooting, reach out to another developer or senior engineer. No one is expected to solve production issues alone.

> **Note:** If a new site is provisioned in the release, it may show as "failed" during updates because the site is not yet installed. This is not a failure and can be ignored.

### Manual Site Updates

If a site failed to update:

1. Check the deployment log in Acquia Cloud UI for error details.
2. Database locks sometimes prevent updates during parallel deployment. Run updates manually:
	```bash
	drush @DRUSHALIAS.prod updatedb -y
	drush @DRUSHALIAS.prod ci
	drush @DRUSHALIAS.prod deploy:hook -y
	drush @DRUSHALIAS.prod cr
	```

	If you only need to re-run the full deploy sequence rather than step through commands individually, use:
	```bash
	drush @DRUSHALIAS.prod deploy
	```

	> **Important:** Always include `deploy:hook` after `config:import`. Deploy hooks run after config import by design and will be skipped if omitted. See [ADR 0004](architecture/decisions/0004-use-deploy-hooks-for-post-config-operations.md).
3. For major failures, coordinate with other developers and consider a hotfix or rollback.

## Rolling Back a Deployment

> **Tip:** Consult with another developer or senior engineer before proceeding with a rollback. Rollbacks are rare and should be a shared decision. A hotfix or fixing issues in place is usually preferred.

To rollback a deployment:
1. Deploy the previous code artifact to production (following the deployment steps above).
2. Cancel the deploy hook for the failed deployment.
3. Restore site backups over the previous code using Acquia Cloud UI.

## Additional Notes

- **Always double-check PR labels** before merging; the label is what triggers automation.
- **Use merge commits** for release PRs, not squash merges; this preserves the commit history.
- **Keep base branches correct**: ensure release PRs target `main` and back-to-dev PRs target the current `<major>.x` branch.
- **Communicate clearly**: update your team and the deployment ticket at each stage.
- **Read the branching strategy**: see [Branching Strategy](BranchingStrategy.md) for the full context on how branches work.
