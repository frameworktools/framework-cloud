# Carbon bug hunt, 2026-12-09

Gemini 4 Carbon reviewed every package and Cloud, read-only. Two of eight reviews finished before the Antigravity quota ran out. The findings below are Carbon's claims; each fix agent checks a finding before fixing it.

## Status

| Review | Result |
| --- | --- |
| framework-stata and framework-plugins | Done: 12 Stata, 2 plugin findings |
| Cloud app/Http, routes, MCP | Done: 16 findings |
| framework R | Quota; not run |
| framework-py | Quota; not run |
| fw CLI | Quota; not run |
| framework-embed (includes the WordPress plugin) | Quota; not run |
| Cloud Support, Services, jobs, migrations, config, self-host | Quota; not run |
| Cloud resources/js, views, public/vendor | Quota; not run |

Rerun the six on Carbon two at a time after the quota resets.

## Cloud: app/Http, routes, MCP

Carbon reports most of these reproduced in PHPUnit.

1. Untrusted blueprints write blocked files. `Resolver::checkTrust()` (app/Support/Resolver.php:562) skips the structure facet. Blueprint and facet `fork()` copy another user's layer without `Trust::blockedFiles()`, and the copy then counts as the user's own. Directory prefixes match case-sensitively (`.Claude/`, `.GitHub/workflows/`).
2. Email pre-claim. `Settings\AccountController::update()` (line 53) swaps in an unverified email and keeps tokens, passkeys, and MCP connections. Magic-link and GitHub sign-in match by email and mark it verified, so the real owner signs into the attacker's account. `/oauth/authorize` in routes/ai.php lacks `verified`.
3. MCP consent skipped. Hosts compare case-sensitively, so `http://LOCALHOST:port` is remembered as a web app (McpApprovedApp.php:19, AppServiceProvider.php:98, ApproveMcpAuthorizationController.php:48). Passport's `hasGrantedScopes()` auto-approves while a 1-hour token exists, even after Forget. `prompt=consent` is ignored. An omitted `redirect_uri` hides the destination.
4. Unlisted items leak. API and MCP listings, `Catalog::for()` and `packageOptions()` use `visibleTo()` instead of `listedFor()`. Web routes bind sequential ids and authorize with `isVisibleTo()`.
5. `/downloads/{key}` keeps serving after the project becomes sensitive or links a private repository. Only enabling the toggle checks eligibility.
6. Reports. `ShareController::open()` has no report check; `ReportPublisher::saveDraft()` sets public without the public-artifact check. Unlisted reports with `share_unlisted` accept private artifacts. reports/show.blade.php shows unavailable artifacts' titles in the contents and aria-label, and their captions.
7. Trashed projects: `Document::readableUrl()` 500s on a null project; `/go/{code}` and `/share/artifact/{id}` 500; unlisted go links still redirect and QR downloads still work.
8. Trashed rows collide: skill fork, GitHub skill import, and external artifact store omit `withTrashed()` and 500 on the unique index.
9. `PATCH /account/account` without `handle` 500s (AccountController.php:61).
10. Unfiled collections show no artifacts: `CollectionItem::isShareable()` ignores `is_home`.
11. Project slugs `data`, `setup`, `pull`, `preview` are shadowed by static API routes; numeric slugs hit the id routes; legacy `register()` can store an empty slug.
12. `ArtifactPublisher::merge()` copies files without `PublishingQuota::check()`.
13. Unlisted collections accept private artifacts; titles near 255 characters overflow `collections.slug` on Postgres.
14. `ProjectRepositoryController::link()` names another account's project slug and ignores trashed projects.
15. `/d/{key}/raw`, `/download`, asset paths, and `POST /unlock` answer 403 or 422 for private artifacts where the page answers 404.
16. `skills_show` lacks the documented `public_url` and links other users to `/skills/{id}/edit`.

## framework-stata

Carbon reproduced these in Stata 14.2 unless noted.

1. `fw__mixed()` (ado/fw_estimates.mata:653) indexes equations as levels. Two equations at one level publish the wrong variances and `n_groups`.
2. `fw_structure` (ado/fw_structure.mata:515) publishes names inside private or ignored ancestors with several folders or a subfolder, in git and gitignore modes.
3. `_fw_need_project` (line 6) and `fw_flatten` keep the first project after `cd`. Saves and publishes go to the wrong project with its token.
4. `fw_import_na()` (ado/fw_data.mata:556) destrings `1d2`, `.a`, and leading-zero codes, ignoring `stringcols()`.
5. `fw_abs()` (ado/fw_core.mata:231) crashes with r(3301) when `..` pops the first segment; UNC paths lose a slash.
6. `fw_dag using file.dagitty` without `labels()` writes DAGitty text to `saving(*.json)` and bundles with `representation: null`.
7. `fw_csv_column()` (ado/fw_outputs.mata:246) quotes missing values as `"NA"` in labeled and date columns.
8. `fw_logout` skips the legacy keychain entry and `~/.secrets/framework/token` that `user_token` still reads. Not reproduced.
9. `fw_url_quote()` (ado/fw_publish.mata:155) leaves `/` unescaped in path segments and writes one-digit escapes below 16.
10. `fw_save` and `fw_use` drop extra positional arguments (plausible). `bayesmh` with only scalar parameters emits an empty Coefficients table.

## framework-plugins

framework-plugins holds the Claude, Codex, and ChatGPT plugin, not WordPress.

1. skills/writing-reports/SKILL.md:28 tells agents to pass the project as `slug` to `reports_create`; it takes `project`, and `slug` names the report.
2. skills/designing-blueprints/SKILL.md:33 names `languages` and `workflows`; `blueprints_create` takes singular `language`, `workflow`, and `notebook_format`, and drops unknown keys.

## Fable 5.2 reviews

Fable 5.2 ran the six reviews Carbon could not. Every finding went to a fix agent; the reports are in the fix results below.

- **framework R:** private publish to a legacy bucket uploads public-read; `scaffold()` commits an enclosing repo; the hook and audit miss git-quoted paths; a settings parse error disables the hook; split catalog written from subfolders; `publish_structure()` publishes ignored names (NFD, nested repos); `upgrade()` skips non-default environments; and about 25 smaller items.
- **framework-py:** `.git/config` in a spec runs commands at creation; folder publishing deletes foreign files; `"nan"` from `col_types="c"` on pandas 2.2; audit misses non-ASCII paths; narrow publish privacy rule; framework.db races; logout leaves R's token file; double renders.
- **fw CLI:** env tokens sent to project-named servers; `.git/config` in Stata layers runs commands; folder publishing deletes foreign files; `.env` and `.git` published; and smaller items.
- **framework-embed:** WordPress runs shortcodes and texturize over block output; dark colors follow the OS while the script follows the page; plugins skip the script for themed figures; custom-element load timing; nested form; orphaned tooltips; dark copy printed.
- **Cloud services and jobs:** account deletion 500 when blueprints use the account's pieces; share-image memory; large CSV fatals; self-host single-user mode open to the LAN; setup lost updates; queue `retry_after` below a job timeout; non-atomic sign-in tokens; leftover files.
- **Cloud frontend:** no XSS. Undefined `serverFlag` on Tokens; scripts projects can't be edited; autosave drops edits on navigation; collection delete promises the Trash; dead Stata switch; login errors hidden; and smaller items.

## Fixes

Opus agents fixed every confirmed finding. Each fix has a test that failed before it. Nothing is committed.

| Repo | Worktree and branch | Result |
| --- | --- | --- |
| Cloud | `framework-cloud-fix-auth`, `fix/trust-and-auth` | 1–3 fixed. Suite 1044 passed |
| Cloud | `framework-cloud-fix-visibility`, `fix/visibility-leaks` | 4–6, 13–15 fixed. Suite 1051 passed |
| Cloud | `framework-cloud-fix-robustness`, `fix/robustness` | 7–12, 16, merge cleanup fixed. Suite 1038 passed |
| Cloud | `framework-cloud-fix-services`, `fix/services` | Fable services findings fixed. Suite 1044 passed |
| Cloud | `framework-cloud-fix-frontend`, `fix/frontend` | Fable frontend findings fixed. Suite 1033 passed, JS 29 |
| framework-stata | `framework-stata-fix`, `fix/review-findings` | All fixed. 199 passed; PowerShell unrun |
| framework-plugins | `framework-plugins-fix`, `fix/skill-tool-args` | Both fixed; version 1.1.2 |
| fw CLI | `framework-cli-fix`, `fix/review-findings` | All fixed. go test -race and lint pass |
| framework-py | `framework-py-fix`, `fix/review-findings` | All fixed. 1553 passed |
| framework-embed | `framework-embed-fix`, `fix/review-findings` | All fixed but `--` texturize in block themes. All suites pass |
| framework R | `framework-fix-security`, `fix/security-publish` | All fixed, including `.git` paths in the schemas |
| framework R | `framework-fix-data`, `fix/data-config` | All fixed |

All worktrees are under `/Users/erik/Projects/`.

## Open items

- Cloud branches overlap: `ShareController.php` (visibility, robustness), `reports/show.blade.php` and `Account.vue` (visibility or auth, frontend). Merge in order and resolve.
- Email pre-claim backfill: done on `fix/trust-and-auth` (suite 1052 passed). `EmailClaims::signInUser()` decides every email sign-in match. A migration moves a used unverified account's address to `pending_email` and frees it. framework.pub's one unverified account is unused, so the migration changes nothing there. Gaps: released holders on mail-less self-hosts need a manual fix; the session check needs the database session driver.
- `DB_QUEUE_RETRY_AFTER` is unset on framework.pub, so the new 660-second default applies after merge.
- Self-host single-user mode keeps refusing to start unless `HTTP_BIND` is loopback. Compose can't default the bind by mode, and servers need `0.0.0.0`.
- Decided: `FW_CLOUD_TOKEN` in CI needs `FW_CLOUD_URL` in the environment for fw.
- SQL Server `TrustServerCertificate` defaults to `no` in R, like Microsoft's ODBC Driver 18. Self-signed servers set `trust_server_certificate: true`.
- Unlisted skills and pieces share by link key on `fix/visibility-leaks` (suite 1061 passed, JS 23): `/s/{key}`, `/p/{key}`, `?key=` app links, Share dialogs. Checked in a browser: light, dark, 390px, no overflow, wrong key and no key 404. Blueprints, skills and pieces now all get keys at creation through `Shareable` (suite 1065 passed).
- After the R branch merges, sync the layers schemas into the CLI (`go run ./tools/syncassets`) and Python.
- R skips OS junk files in skill hashes; Python and Go may not, which breaks hash parity.
- Both R branches add a NEWS dev heading; the security branch put its block under 2.1.9 by mistake.
- R `docs.db` needs regenerating for the changed help pages.
- The targets branch (`framework-targets`, `feat/targets-coexist`) is still uncommitted and touches the same R DB functions.
- framework-embed changes need the manual release steps once merged.

## Shipped

All shipped 2026-12-09.

| What | Version or commit |
| --- | --- |
| Cloud, deployed | `2d7e5295`: merged fixes, Carbon follow-ups, `.git` paths blocked for every owner, schemas and pins at R 2.1.10 |
| Production scaffolder | `framework-scaffolder:r2.1.10`; r2.1.3 kept stopped as `framework-scaffolder-old` |
| framework R | 2.1.10 (includes targets support) |
| framework-py | 0.1.0.dev43 |
| fw CLI | 0.8.10; Homebrew tap updated by hand |
| framework-stata | 0.3.18 (0.3.17 for the fixes, 0.3.18 for the fw_dag reference) |
| framework-embed | 0.14.2 (0.14.1 texturize, 0.14.2 smilies); Cloud's vendored css and js are identical |
| framework-plugins | 1.1.2 |

Carbon re-reviewed the merged Cloud code. All 8 findings were real and fixed (`fix/carbon-followups`).

## Still open

- `HOMEBREW_TAP_TOKEN` replaced 2026-12-10.
- Merged branches remain on the remotes: `fix/*`, `release/*`, `chore/package-pins-2.1.10`, `docs/fw-dag-reference`.
