# Plan: publish the plugin on WordPress.org

Status: planned. Epic: see the `[Epic] Publish on WordPress.org` issue in this repository.
Reference: [spokospace/wordpress-content-mcp](https://github.com/spokospace/wordpress-content-mcp)
(Spoko Content Editor for MCP), which went through the same path in November 2026: rename, readme.txt,
directory assets, a two-zip release script, Plugin Check, review, SVN.

The findings below were taken from `main` at `00d8e20` (plugin version 1.2.0). Line numbers refer to
that commit.

## 1. Decisions

| # | Decision | Recommended | Alternative |
|---|---|---|---|
| D1 | Name, slug, repo | **Spoko Headless REST API**, slug and text domain `spoko-headless-rest-api`, main file `spoko-headless-rest-api.php`, repo `spokospace/wordpress-headless-rest-api`, Composer `spoko/headless-rest-api` | Fewer changes: **Spoko Enhanced REST API**, slug `spoko-enhanced-rest-api` (the main file and text domain already use it) |
| D2 | MCP abilities (`src/Features/Mcp/`) | **Move out** of this plugin, into Spoko Content Editor for MCP | Keep, but off by default and described in readme.txt |
| D3 | Update channel | **Two builds**, as in the reference: GitHub build with `updater.php`, WordPress.org build without it | WordPress.org only |

S1 confirms D1 with the owner before renaming anything; S2 confirms D2. D3 is settled in S7.

### Why rename (D1)

- "WP" adds nothing in the WordPress directory, and "WP REST API" was the name of the former official
  feature plugin. Reviewers reject a slug or name whose first terms are someone else's product or an
  open-source project name: the reference plugin had to become "… for MCP" after review (`42f9c86`
  there).
- "Enhanced REST API" alone is generic; the brand in front makes it distinct.
- The directory search weighs the name heavily, and "headless" is what people search for.
- **The slug cannot change after approval.** The display name can, any time.

### Why move MCP out (D2)

- About 3,000 of 7,800 lines, almost doubling what reviewers read.
- On by default (`src/Features/Mcp/AbilitiesFeature.php:26`, `spoko_rest_mcp_abilities_enabled`
  defaults to `'1'`) and `meta.mcp.public = true`, so every site exposes create, update, delete and
  publish abilities on the MCP Adapter's default server as soon as it is installed.
- None of the safety model of Spoko Content Editor for MCP (content hash, drafts only, publish approval).
- It registers the same Abilities API category `spoko-content` as Spoko Content Editor for MCP, which is
  already in the directory: two plugins of one author, overlapping.
- The security audit (FR-012, see section 3) requires it to be opt-in.
- The reference already planned to take these tools over (its `91fe9a8`: "becomes the public plugin that
  also takes over the planned spoko-mcp-abilities tools").

Capabilities that exist only here and need a home in wordpress-content-mcp before polo.blue upgrades:
`posts-translate` (with media translation), `attachments-rewire`, `posts-links-suggest` /
`posts-links-apply`, and the Rank Math SEO fields on read, create and update.

## 2. Contracts that must not change

The polo.blue Astro frontend reads these; the rename must not touch them:

- REST namespace `spoko/v1` and every route under it.
- Field names: `author_data`, `featured_image_urls`, `relative_link`, `read_time`, `translations_data`,
  `categories_data`, `tags_data`, `total_count`, `available_languages`, …
- Option names `spoko_rest_*` (settings survive the switch to the WordPress.org build).
- Term meta `featured_image` and `term_order` (existing data on polo.blue).
- The PHP namespace `Spoko\EnhancedRestAPI` stays: it is internal and renaming it buys nothing.

Behavior changes from the security slice (S3) are deliberate and go into the changelog: drafts and
private translations disappear from `translations_data`, and `/menus` stops listing every menu to guests.
Check each against what the polo.blue frontend reads before merging.

## 3. Findings

### Security (from the audit in the sandbox repo)

`spokospace/Enhanced-WP-REST-API-sandbox`, `context/discovery/discovery-notes.md`, FR-001 to FR-012.
Only FR-001 was fixed, and only in the sandbox (`85075a7` there).

| FR | Audit priority | Problem | Where |
|---|---|---|---|
| FR-001 | must | Draft, private and pending translations are returned to guests in `translations_data` | `src/Features/PostFields.php:169-204`, `status` at `:191`; `src/Services/TranslationCache.php:93-103` |
| FR-002 | nice | `/menus` lists every registered menu (names, slugs) to guests | `src/Features/MenusEndpoint.php:48` |
| FR-003 | must | `lang` of `/posts/popular` reaches Polylang without `sanitize_callback` or `enum` | `src/Features/GA4PopularPosts.php:65`, `:82` |
| FR-006 | nice | GA4 service account private key stored in plain text in `wp_options` | `src/Features/AdminInterface.php:228-249` (`spoko_rest_ga4_credentials`) |
| FR-007 | must | Headless redirect builds `trailingslashit($client_url) . $wp->request` without checking it stays on that origin, and sends it with a raw `header('Location: …')` | `src/Features/HeadlessMode.php:99` |
| FR-011 | must | `author_data.url` returns the profile website (`user_url`), while readme.txt says it is the author archive link | `src/Features/PostFields.php:92` |
| FR-012 | must | MCP abilities on by default (the audit kept `'1'` for polo.blue; a public plugin cannot) | `src/Features/Mcp/AbilitiesFeature.php:26` (moot if D2 moves them out) |

FR-004, FR-008 and FR-009 were verified safe; FR-005 (anonymous REST comments) is by design and already
off by default (`spoko_rest_anonymous_comments_enabled` = `'0'`); FR-010 (caching of `related` and
`toc`) was downgraded because polo.blue sits behind Cloudflare, which other sites may not: worth a
follow-up issue, not a blocker.

### Directory guidelines and Plugin Check

- **Direct file access:** no `defined('ABSPATH') || exit;` in any of the 34 PHP files in `src/`.
- **Input and output:**
  - `$_POST`, `$_GET` and `$_SERVER` read without `wp_unslash()` or sanitizing:
    `src/Features/AdminInterface.php:74` and `:142-249`, `src/Features/CategoryFeaturedImage.php:65`
    and `:304-308`, `src/Features/FormattedHeadlines.php:184-214`.
  - The term save in `src/Features/CategoryFeaturedImage.php:304` has no nonce of its own, and
    `force_sync_check` (`:65`) has none at all.
  - Unescaped `echo`: `src/Features/AdminInterface.php:773-778`.
- **Inline `<script>` and `<style>`** instead of `wp_enqueue_*` / `wp_add_inline_*`:
  `src/Features/PageExcerpt.php:116`, `src/Features/CategoryFeaturedImage.php:427`,
  `src/Features/AdminInterface.php:36`, `src/Features/HeadlessMode.php:119`. The admin CSS
  (`AdminInterface.php:36`, on `admin_head`) also restyles `.card` on every wp-admin screen: scope it to
  the plugin's own page.
- **Prefixes and caches:**
  - Unprefixed cache keys and transients: `rest_post_*`, `rest_prepare_post_*`, `rest_api_post_*`
    (`src/Features/TableOfContents.php:273-277`).
  - `src/Features/TableOfContents.php:280-293` flushes the whole object cache (`wp_cache_flush()`) and
    deletes `_transient_rest_api_%` with raw SQL, other plugins' transients included. Use the plugin's own
    cache group and prefixed keys.
  - Term meta `featured_image` and `term_order` have no prefix. Keep them (section 2) and say so in the
    readme, or migrate with a fallback read.
- **Breaks on a plain WordPress:** `src/Features/TermOrder.php:62-64` selects `wp_terms.term_order`, a
  column core does not have (term-ordering plugins add it). Check the column once and skip the field
  without it.
- **Lifecycle:**
  - The deactivation hook (`spoko-enhanced-rest-api.php:49`) deletes `spoko_rest_related_posts_enabled`,
    so a site that turned related posts off gets them back after a deactivate and reactivate. Remove it.
  - No `uninstall.php`: delete the `spoko_rest_*` options there, the GA4 key included.
- **Versions:**
  - `Requires PHP: 8.3`: a quick read shows no 8.2+ syntax. Confirm with PHPCompatibilityWP and lower
    to 8.1, as in the reference.
  - `Requires at least: 5.0` was never tested: set a version the plugin is tested on, and `Tested up to`
    the current release (7.1).

### Written for polo.blue only

- `navbar/{lang}` accepts only `pl|en` and stores two fixed options (`src/Features/MenusEndpoint.php:33`,
  `:41`): issue #9 has the full proposal and acceptance.
- The headless notice page hard-codes `<html lang="en">` (`src/Features/HeadlessMode.php:114`).
- The settings screen (`src/Features/AdminInterface.php`, 800 lines) has one translatable string; the
  rest is hard-coded English. Wrap them with the slug as text domain; Polish then comes through
  translate.wordpress.org.

### readme.txt

- `Contributors: spoko`: must be the WordPress.org account that submits, `spokospace` (the reference's
  account).
- 11 tags: the directory uses at most 5.
- Short description: at most 150 characters.
- No `== External services ==` section: GA4 sends requests to `oauth2.googleapis.com` and
  `analyticsdata.googleapis.com`. Say what is sent (a signed service-account JWT, the property ID, the
  report request), when (only with GA4 popular posts on, when the cache is empty), and link Google's terms
  and privacy policy.
- `== Screenshots ==` lists four captions with no images.
- Support link points to `https://github.com/spoko-space` (wrong organization).
- Changelog: "1.0.6 Current stable version"; no 1.2.0 upgrade notice; every upgrade notice under 300
  characters (Plugin Check warns).
- `== Usage Examples ==`, `== Support ==` and `== Credits ==` are not standard sections: move the examples
  to the FAQ or the description.

### Repository

- The repository is private. The GitHub updater (D3) and consistency with the reference need it public.
  The history has no credentials (checked for private keys, passwords and tokens).
- `.claude/settings.local.json` is committed and holds local Windows paths: delete it and ignore it.
- No `.gitattributes`: Windows checkouts with `core.autocrlf` would put CRLF into the zips
  (the reference's `14c2bb1`).
- The sandbox repo diverged (audit, the FR-001 fix, `context/`): archive it once S3 ports the fix.

## 4. Slices

One slice = one session = one branch = one PR that says `Part of #<epic>`. Tick the slice in the epic
after its PR is merged. Where a fix is cheap to cover, add a test in the reference's style
(`wordpress-content-mcp/tests/*.php`: plain PHP, WordPress functions stubbed, no database).

| Slice | Scope | Depends on |
|---|---|---|
| S1 | Rename and repository hygiene | – |
| S2 | MCP abilities out | S1 |
| S3 | Security fixes | S1 |
| S4 | Directory guidelines in code | S2, S3 |
| S5 | Not only polo.blue, translatable admin | S4 |
| S6 | readme.txt, directory assets, plugin page | S2 |
| S7 | Release tooling and Plugin Check | S4, S5, S6 |
| S8 | Submission and review | S7 |
| S9 | After approval | S8 |

S2 and S3 can run at the same time; S6 can run next to S3–S5. S4 and S5 both rewrite
`AdminInterface.php`: never at the same time.

### S1: Rename and repository hygiene

- Confirm D1 with the owner.
- Plugin header: `Plugin Name`, `Plugin URI` (the spoko.space page from S6), `Text Domain`, `Requires at
  least`, `Requires PHP`.
- Rename the main file and every text domain in `__()` calls; Composer `name`; README and readme.txt
  titles; the admin menu label.
- Delete `.claude/settings.local.json`; add `.gitignore` (`.claude/settings.local.json`, `dist/`) and
  `.gitattributes` (`* text=auto eol=lf`, binary images).
- Owner, on GitHub: rename the repository (GitHub redirects the old URL and remotes) and make it public.

Done when: no `spoko-enhanced-rest-api` text domain is left, the plugin activates under the new folder
name, and the REST responses of a post, a category and `navbar` are byte for byte what 1.2.0 returns.

### S2: MCP abilities out

- Confirm D2 with the owner.
- In wordpress-content-mcp, one issue per capability listed in section 1 (D2), unless one already
  covers it. Move #5 there too (it is about these abilities).
- Delete `src/Features/Mcp/`, `AbilitiesFeature` from `src/Core/Plugin.php`, the admin toggle, the MCP
  sections of README.md and readme.txt; delete the `spoko_rest_mcp_abilities_enabled` option on upgrade.
- Changelog entry: the abilities moved to Spoko Content Editor for MCP; polo.blue stays on 1.2.0 until
  those issues are done (S9).
- If D2 goes the other way: default off, the readme describes them, and FR-012 is done.

Done when: no `wp_register_ability` call is left and the plugin's REST output is unchanged.

### S3: Security fixes

- FR-001: port `85075a7` from the sandbox.
- FR-002: guests get only what the frontend needs (the menus mapped in the settings), or the list needs
  `edit_theme_options`; check what polo.blue calls first.
- FR-003: `sanitize_callback` plus a check against the registered languages.
- FR-006: credentials from a `wp-config.php` constant or a JSON file outside the web root; the option
  stays as a fallback.
- FR-007: keep the path, rebuild the URL on the configured origin, refuse anything else, `wp_redirect()`.
- FR-011: make code and readme agree (the archive link the readme promises, or the readme describes
  `user_url`); a changed value is a contract change, so check polo.blue's use of `author_data.url`.

Each fix lists its behavior change in the changelog.

Done when: a guest gets no draft, private or pending translation in `translations_data`; `/menus` gives
guests nothing beyond what FR-002's chosen rule allows; `/posts/popular?lang=<script>` is rejected;
GA4 works with the key only in `wp-config.php`; a redirect never leaves the configured frontend origin;
`author_data.url` matches its description.

### S4: Directory guidelines in code

ABSPATH guards; input and output; nonces; enqueue instead of inline tags, admin CSS only on the plugin's
page; prefixed cache keys and the cache purge; the `term_order` column check; lifecycle (deactivation
hook, `uninstall.php`); PHPCompatibilityWP and the version headers.

Done when: PHPCS with WordPress-Extra and PHPCompatibilityWP (8.1+) reports no errors in `src/` (ignores
only with a comment saying why), and the plugin runs on a plain WordPress without a `term_order` column.

### S5: Not only polo.blue, translatable admin

- #9 as specified there (any Polylang language, a single option, migration from `_pl` / `_en`).
- The headless notice page takes its language from the site.
- Search for other `pl` / `en` assumptions.
- Wrap every admin string in `__()` / `esc_html__()` with the new text domain.

Done when: #9's acceptance criteria pass and the settings screen has no untranslatable string.

### S6: readme.txt, directory assets, plugin page

- readme.txt: everything in section 3 under "readme.txt"; the description leads with headless use
  (Astro, Next.js, Nuxt), lists the REST fields and routes, and names Polylang, Rank Math and GA4 as
  optional integrations.
- `art/wporg/`: banners 772×250 and 1544×500, icons 128×128 and 256×256, screenshots 1280×800 with one
  caption each in `== Screenshots ==`. Reuse the reference's `banner.html`, `icon.html` and `render.py`.
- A page for the plugin on spoko.space (PR in `spokospace/spoko.space`) as `Plugin URI`; link both
  plugins to each other.

Done when: Plugin Check's readme checks pass and the assets render at their sizes.

### S7: Release tooling and Plugin Check

- `bin/release.sh` modeled on the reference:
  - It refuses when the `Version` header, a `VERSION` constant and `Stable tag` differ, or when the tree
    is dirty.
  - It builds `dist/<slug>.zip` (GitHub build, with `updater.php`) and `dist/wporg/<slug>.zip` (no
    updater) with `git archive` from an explicit file list, so `CLAUDE.md`, `.claude/`, `docs/`,
    `composer.json`, `art/` and `tests/` never ship.
  - `--publish` creates the GitHub release `v<version>`.
- `updater.php` ported from the reference (only this repo's releases, the exact asset URL, View details
  from WordPress.org). The plugin loads it only when the file exists.
- A Release section in README.md (the reference's "Updates and releases").
- Version 2.0.0: the rename and the MCP removal break existing installs (the main file path changes).
- Run Plugin Check (`wp plugin check <slug>`, experimental checks included) on the WordPress.org zip,
  fix what it reports, and record the run in README.md.
- No GitHub Actions: the account cannot run them. This replaces the Action-based deploy proposed in #12.

Done when: both zips build, Plugin Check reports no errors and no warnings.

### S8: Submission and review

- Owner: submit the WordPress.org zip at https://wordpress.org/plugins/developers/add/ from the
  `spokospace` account.
- Check the slug in the confirmation e-mail. It can be changed only before approval; ask the reviewers in
  the reply if it is wrong.
- Each review e-mail: a fix PR, a new zip uploaded on the same page, a reply to the e-mail.

### S9: After approval

- SVN `https://plugins.svn.wordpress.org/<slug>`: the WordPress.org zip into `trunk/`,
  `svn copy trunk tags/2.0.0`, `art/wporg/*` into `assets/` with `svn:mime-type` set. The SVN password is
  generated under Account & Security on profiles.wordpress.org.
- `bin/release.sh --publish` for the GitHub release.
- polo.blue, once wordpress-content-mcp covers the capabilities from S2:
  - **Deactivate the old plugin before activating the new one.** Both declare
    `Spoko\EnhancedRestAPI\initEnhancedWPRestAPI`, so two active copies end in a "Cannot redeclare" fatal.
  - Install from WordPress.org into `wp-content/plugins/<slug>/`. Settings carry over (same option
    names), then delete the old folder.
  - Check the Astro build against the new plugin (section 2).
- README badges (version, installs).
- Archive `spokospace/Enhanced-WP-REST-API-sandbox`.

## 5. Out of scope

- Composer and Packagist: stays in #12.
- A PHPUnit suite and CI: #11 (GitHub Actions do not run on this account).
- The roadmap issues #2–#8 and #10.

## Sources

- [Detailed Plugin Guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)
- [Plugin Developer FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/)
- [Review Walkthrough](https://make.wordpress.org/plugins/handbook/performing-reviews/review-walkthrough/)
- [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/)
- [Trademark Enforcement](https://make.wordpress.org/plugins/2019/08/08/trademark-enforcement/)
- [Add your Plugin](https://wordpress.org/plugins/developers/add/)
