# CLAUDE.md

Guidance for Claude Code when working in this repository.

## What this is

Puck Press is a WordPress plugin for hockey team websites. It imports schedules, rosters and stats from league sources (ACHA, USPHL, CSV), stores them in custom database tables, and shows them through shortcodes, templates and a REST API. It also makes game recap posts and imports Instagram posts. Most of Connor's client sites run it.

There is no build step. PHP, CSS and JS changes take effect when the plugin folder is deployed.

## Where the parts live

| Part | Where it lives | Owned by |
|------|----------------|----------|
| Plugin code (this repo) | `connormesec/puck-press` on GitHub | This repo |
| Recap graphics v1 | AWS API Gateway + Lambda `post-game-summary-graphic-api` (us-east-2), called from `includes/game-summary-post/` | AWS, source not in this repo |
| Recap graphics v2 | AWS HTTP API `post-game-graphics`, CloudFormation stack `PostGameGraphics` (CDK, us-east-2) | AWS, source not in this repo |
| Instagram post data | AWS Lambda `getWpPostFromInstaAPI` behind API Gateway | AWS, source not in this repo |
| USPHL game data | AWS Lambda `usphl-scraper-v3` and S3 bucket `usphl-scraper` | AWS, source not in this repo |
| Recap text | OpenAI, called from the plugin with a key saved in WordPress options | Each site's settings |

If a bug is in what a backend returns (an image, scraped data), fix it in that backend, not by working around it in the plugin. Ask Connor where the backend's source is if SYSTEMS.md doesn't say.

## Releases

`release.txt` is the release process. In short: bump the version in `puck-press.php` (header and `PUCK_PRESS_VERSION`), add a DB migration if the schema changes, commit, tag with a bare version (`1.0.51`, no `v`), push. `includes/update.php` reads GitHub's latest release, so **a pushed tag reaches every site that has auto-updates on**. Only Connor tags releases.

## Ownership and where this runs

- **Owner:** Connor Mesec. This repo on GitHub is the single source of truth. Work from a clone of `connormesec/puck-press`, not from a copy on one computer.
- **System map:** SYSTEMS.md (kept privately, not in this public repo) says which repo or AWS service owns each part of the hockey sites. Check it before changing code that talks to another service.
- **Live sites:** all client sites run on one Hostinger hosting account. See the Sites tab of the Website Clients sheet for the list.
- **Approval rule:** never change a live website, publish a release, push a tag or merge to `main` without Connor's yes. Open a pull request instead.
- **Secrets:** this repo is public. Never commit keys, passwords, tokens or `.env` files. API keys live in WordPress options on each site or in AWS, never in code.
