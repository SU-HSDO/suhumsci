# Documentation Standards

This document defines the standards for creating and updating documentation in this repository. It applies to `README.md` and everything in `docs/`. It is a living document — update it whenever conventions change.

## Project Context

- By default, assume the reader is competent with the tool they're directly using (git, drush, the Drupal admin UI) but has no background in what's happening underneath it. Explain the exact steps and values needed to complete the task; don't explain how the underlying tool or technology works
- If a document states its intended audience near the top (e.g., an `> **Audience:**` callout), write to that stated audience instead of the default assumption above
- The primary operational stakeholders are the **H&S web team** — use this term when documentation refers to site owners, editors, or operational contacts (e.g., "Notify the H&S web team and/or site owner")
- Use **HSDP** when referring to the codebase, application, or multi-site platform itself (e.g., "the HSDP application", "the HSDP codebase"). Do not use "the H&S application" or other variants. "H&S" (Humanities and Sciences) refers to the school and its team, not the software.
- `DocumentationStandards.md` also serves as AI context for Claude Code in this repository — keep it accurate and up to date

## Language and Tone

- Use clear, direct language, matched to the document's audience (see Project Context)
- Address the reader as "you" — avoid "we" in instructional content
- Use active voice
- Use active voice especially in warnings — "Take a database backup before proceeding" not "Database backups are required"
- Avoid filler words ("simply", "just", "easily", "very good", etc.)
- Do not use em dashes (—). Rewrite the sentence to avoid them. `DocumentationStandards.md` itself is exempt from this rule: it is primarily read and written by AI tooling to enforce these standards, and em dashes are fine here for density.
- Avoid meta-notes written to the author (e.g., "update this before publishing") — those belong in PR descriptions or commit messages, not in committed docs

## Document Types

Documentation in this repo falls into three categories. Structure each accordingly:

- **Conceptual / reference docs** (`BranchingStrategy.md`, `CodingStandards.md`, `Config.md`, `DevelopmentRequirements.md`, `GithubCodespaces.md`) — meant to be read once for understanding. Prose is appropriate. Organize by concept.
- **Process guides / operational checklists** (`CodeDeploy.md`, `Launch.md`, `NewSite.md`, `DeleteSite.md`, `DrupalCoreUpgrades.md`, `Patching.md`, `CodespacesWorkflow.md`) — readers return to these during active work. Headers must be scannable. Steps must be discrete. Minimize prose between steps.
- **Registers** (`DependencyRegister.md`) — a maintained list of the current state of something the code, config and git history can't explain on their own (e.g., why a dependency is held back). A recurring process reads and updates each register. See Registers below.

### Registers

A register is the exception, not the default. Before adding one, check whether a code comment, commit message, ADR or an existing doc can hold the information instead.

- Create a register only when all three apply: the information changes over time, it can't be derived from the codebase, and a recurring process needs to read it.
- Each register is owned by one process guide. That guide says when to read the register and how to update it. A register with no owning process should be deleted.
- Current state only. Remove an entry when it no longer applies, and let git history keep the record. No changelog sections, dated entries or "resolved" lists.
- Fixed entry format: a table with the same fields for every entry, one line per field, defined once at the top. No prose sections beyond a short introduction.
- Each entry ends with a condition the owning process can check (an upstream release, a fix landing), so entries don't sit unexamined.
- Registers are exempt from the version and issue-reference rules in What Not to Include, because versions and issues are their content. Link public upstream issues (drupal.org, GitHub) in the entry. A register may also link the internal Jira ticket that tracks an entry, in its own Ticket column. Keep anything the public repository can't hold (such as a privately reported security issue) in the ticket, never in the register. Slack stays out.

## Formatting Rules

- **No emoji** in any documentation file
- **No screenshots or image embeds** — they go stale and are a maintenance burden
- Heading hierarchy must not skip levels: H1 → H2 → H3 → H4; never jump from H2 to H4
- Every document must begin with an H1 (`#`) title
- **No step numbers in headers** — "### Preparation" not "### 1. Preparation". Step numbers in headers must be maintained manually and break when steps are added or removed
- Use fenced code blocks with a language hint (` ```bash `, ` ```php `, ` ```yaml `, ` ```json `, etc.)
- **No `$` prompt prefix in bash code blocks** — it prevents copying commands directly
- Use `1.` for every item in a numbered list — Markdown auto-increments, so manual tracking is unnecessary and error-prone
- No trailing commas in enumerations: `(foo, bar, etc.)` not `(foo, bar, etc.,)`
- Headings use Title Case: capitalize each major word (e.g., "Remove Domains from NetDB", not "Remove domains from netdb")

## Callout Style

Use blockquote callouts for notes, warnings, and tips. Choose the appropriate type:

- `> **Note:**` — background context or supplementary information
- `> **Important:**` — something easy to miss that affects correctness
- `> **Warning:**` — risk of data loss, security issue, or hard-to-reverse action
- `> **Tip:**` — optional guidance that improves efficiency
- `> **Audience:**` — states who a document is written for, when it differs from the default competency assumption in Project Context. Place it immediately after the H1 title

Do not use emoji-prefixed bullets (`:warning:`, `:bulb:`, etc.) as callouts.

## Header Verb Style

- **Structural sections** use noun phrases: "Overview", "Requirements", "Troubleshooting", "Best Practices"
- **Procedural steps** use imperative verbs: "Create a Release Branch", "Merge the Pull Request", "Deploy to Production"

## Placeholder Syntax

Use `<PLACEHOLDER>` (angle brackets, all caps) for all substitution values — in commands, file paths, naming patterns, and format descriptions.

Always follow a placeholder example with a realistic example to show what a real value looks like:

```bash
git checkout -b <RELEASE_BRANCH>

# Example:
git checkout -b 12.1.1-release
```

This applies consistently: `<SITENAME>`, `<ISSUE_NUMBER>`, `<YYYYMMDD>`, `<MAJOR>`, etc.

## What Not to Include

- **No Slack channel references** of any kind — not client channels, not vendor channels, not internal team channels
- **No dated inline notes** — notes like `> **Note (2024-04-15):**` go stale. If context is needed, strip the date and keep the content; if it's truly historical, it belongs in a commit message or ADR
- **No ticket, PR, or issue number references** — they rot and become meaningless. Reference the concept or the relevant doc instead. Registers may link upstream issues and internal tickets (see Registers)
- **No internal Confluence, Atlassian, or Jira URLs** — this is a public repository. A register's Ticket column is the one exception (see Registers)
- **No vendor-specific internal identifiers** (internal channel names, internal project keys, etc.)
- **No credentials, tokens, API keys, or secrets** — always use `<PLACEHOLDER>` syntax in examples
- **No hardcoded tool or library versions** - versions change frequently and make documentation stale. Reference the source of truth instead (composer.json, Dockerfile, .nvmrc, .devcontainer/devcontainer.json, etc.) or describe services generically ("the configured PHP version") without specific version numbers. Registers are exempt (see Registers)

## Security and Public Repo

This repository is public. Before committing documentation:
- Confirm any external URLs are public and appropriate
- Any time a doc instructs creating a credential-bearing file, include a note to verify it is listed in `.gitignore`
- Acquia application UUIDs already present in the codebase may remain — do not add new ones unnecessarily
- Internal server paths on Acquia infrastructure are acceptable where operationally necessary

## Cross-References and Links

- Link to other docs using relative paths: `[Title](filename.md)` or `[Title](../path/to/file.md)`
- Always use descriptive link text — never bare URLs in prose
- Do not link to the `develop` branch (retired); use `main` or the current `<major>.x` branch
- When linking to a specific file in the GitHub repo, use the `main` branch unless the content is version-specific
- Review links for accuracy when updating documentation — external links go stale between major upgrades
- Every file added under `docs/` must be linked from `README.md` in the appropriate Documentation section before the PR is merged

## Branch and Version References

- Current development branch: the current `<major>.x` branch (e.g., `12.x`)
- Production branch: `main`
- The `develop` branch is retired — do not reference it as active
- PR base branch for feature and maintenance work is the current `<major>.x` branch
- Use `<major>.x` as a placeholder in examples; pair with a realistic example (e.g., `12.x`) where helpful

## Acquia Environment Naming

Acquia's internal name for the staging environment is "test". In all documentation and communication, use "staging" — only use "test" in actual ACLI commands and drush aliases where it is technically required.

| Context | Use |
|---|---|
| Documentation prose | "staging environment" |
| ACLI commands | `humscigryphon.test` |
| Drush aliases | `@<SITENAME>.test` |
| URLs | `<SITENAME>-stage.stanford.edu` |

## Command References

- SWSDC (SWS Drush Commands) is the current toolchain — do not add new BLT references
- Use `drush drupal:sync` for site syncing (alias for `drush sws:site:sync`; standardize to `drush drupal:sync`)
- PHPStan binary: `vendor/bin/phpstan` (no `.phar` extension)
- PHPCS binary: `vendor/bin/phpcs`
- PHPCBF binary: `vendor/bin/phpcbf`

## ACLI Command Placeholders

- Use `<APP_ID>` for the Acquia application identifier and `<ENV_ID>` (or `<PROD_ENV_ID>`, `<STAGE_ENV_ID>`, `<DEV_ENV_ID>`) for environment identifiers.
- Application and environment aliases (e.g., `humscigryphon`, `humscigryphon.prod`) rarely change. Pair the ID-placeholder version of an ACLI command with a second example using the real alias, and note that the alias rarely changes:
  ```bash
  # Using an environment ID:
  acli api:environments:domain-delete <PROD_ENV_ID> <SITE>-prod.stanford.edu

  # Using the humscigryphon.prod alias (the alias rarely changes and is easier to remember):
  acli api:environments:domain-delete humscigryphon.prod <SITE>-prod.stanford.edu
  ```
- Do not add real-value examples for placeholders that identify a specific site or other data (e.g., `<SITE>`), especially in destructive commands (delete, drop, etc.). A developer could copy and run the example unmodified with damaging results.

## Architecture Decision Records (ADRs)

ADRs in `docs/architecture/decisions/` are **immutable historical records**:
- Do not edit the body of an existing ADR
- ADRs should be written by humans, not generated by AI tools
- If an ADR has been superseded, add a `> **Note:**` callout immediately after the Status section referencing the superseding ADR and linking to it — do not alter the original content
- Number new ADRs sequentially following the existing pattern (`NNNN-short-title.md`)
- Include the standard sections: Status, Context, Decision, Consequences

## Checklist When Updating Documentation

1. Verify commands against the current codebase — check actual drush commands, file paths, and branch names before documenting them
1. Keep process guides consistent with `docs/BranchingStrategy.md` for any branch references
1. If a new development tool is required by the project, add it to `docs/DevelopmentRequirements.md`
1. If a step is unclear or potentially missing, note it explicitly with a `> **Note:**` rather than guessing
1. Review links for accuracy — external links go stale
1. If a new file was added directly under `docs/` (not in a subdirectory), confirm it is linked from `README.md` in the appropriate Documentation section
1. Update this file whenever new documentation conventions are established
