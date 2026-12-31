=== Spoko Headless REST API ===
Contributors: spokospace
Tags: headless, rest-api, headless-cms, astro, polylang
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Extra REST API fields and routes for headless WordPress: menus, related posts, table of contents, relative links and Polylang translations.

== Description ==

Spoko Headless REST API is for sites where WordPress is only the place to write, and readers get a frontend built with Astro, Next.js, Nuxt, SvelteKit or any other framework that fetches content over the REST API.

The core REST API returns IDs where a frontend needs names, absolute URLs where it needs paths, and no menus at all. This plugin adds what a headless frontend would otherwise fetch with extra requests or rebuild itself: author and term data, every image size, relative links, reading time, translations, menus, related posts and a table of contents. It powers the Astro blog [polo.blue](https://polo.blue), where WordPress runs on a separate host with no public theme.

Every feature can be turned off on its settings screen in wp-admin (**Settings → Headless REST API**).

= Extra fields on core endpoints =

On `/wp/v2/posts`, `/wp/v2/pages` and every other public post type:

* `author_data`: ID, name, slug, avatar URL, description and the relative link to the author archive. On media, and on a post in a status other than `publish`, it is `null` for visitors when that user has no published post, as core hides such users.
* `featured_image_urls`: the featured image in every registered size.
* `relative_link`: the permalink without the host, for example `/blog/post-title/`. The core `link` field becomes relative too.
* `read_time`: estimated reading time, for example `5 min read`.
* `categories_data` and `tags_data` (posts): ID, name, slug, description, post count, parent and relative link of each term.
* `translations_data` (with Polylang): the published translations, keyed by language, with ID, title, slug, relative link and excerpt.
* `formatted_headline` (posts and pages): an optional headline with a few inline HTML tags (`strong`, `em`, `br`, `span`, `mark` and some more), edited in a box on the edit screen.

On `/wp/v2/categories` and `/wp/v2/tags`:

* `term_order`, and `orderby=term_order` on the collection, for a custom order of terms.
* `total_count` (categories): published posts in the category and all its subcategories.
* `formatted_headline`: the same optional headline, edited on the term screen.
* `featured_image_urls` (categories): an image picked on the category screen, in every size.
* `translations_data` (with Polylang): the term's translations.

Pages also get an excerpt field in the editor. Term links in responses are made relative as well, and during REST requests so are the links to the REST API itself (`rest_url()`: `_links` and the `Link` and `Location` headers). Both are on by default, with a switch, so the same content works on development, staging and production hosts.

= Routes in the spoko/v1 namespace =

* `GET /wp-json/spoko/v1/navbar/{lang}`: the menu picked for that language in the settings, as a tree of items with `child_items` and a `relative_url` each. `{lang}` is a Polylang language slug, such as `en` or `de`; without Polylang, the site language (`de` for `de_DE`). A language the site does not have gets `404`.
* `GET /wp-json/spoko/v1/menus` and `GET /wp-json/spoko/v1/menus/{slug}`: the menus, and one of them by slug. Guests get only the menus mapped as navbars; users who can edit theme options get all. If Advanced Custom Fields is active, an item's `acf` object holds only the fields of field groups with "Show in REST API" switched on, in ACF's REST format.
* `GET /wp-json/spoko/v1/posts/{id}/related`: posts that share a tag with the post, or a category when none shares a tag, with `limit` (1 to 20, default 8) and `orderby` (`date`, `title`, `menu_order` or `rand`). With Polylang, only posts in the post's language.
* `GET /wp-json/spoko/v1/posts/{id}/toc` and `GET /wp-json/spoko/v1/pages/{id}/toc`: a table of contents built from the headings (title, level, anchor and nested children), with the same anchors added to the rendered content.
* `GET /wp-json/spoko/v1/posts/popular`: the most viewed posts from Google Analytics 4, each with its number of page views (optional, off by default; anyone can read the list once it is on), with `limit`, `period` (`7d`, `14d`, `30d`, `90d`) and `lang`.

= Optional integrations =

* **Polylang**: `translations_data` on posts, pages and terms, `available_languages` on posts, categories and tags, language filtering of REST queries, related posts limited to the post's language, and category images copied to the category's translations. Without Polylang these parts stay off; related posts and category images still work.
* **Google Analytics 4**: the popular posts route, with a service account that has read access to the property. See "External services" below.
* **Headless Mode**: sends visitors of the WordPress host to your frontend with a 301 redirect that keeps the path. wp-admin, the REST API, WP-CLI and cron keep working, and users who can edit posts still reach the admin.
* **Comments over REST**: comments from guests through the REST API, and an email about each new one: to the post author when it is approved, to the moderators when it waits for approval, each when that email is on in Settings → Discussion. Both are off by default.

= Stored data =

Settings are options whose names start with `spoko_rest_`; one more option, `spoko_category_images_synced`, notes that category images were copied to their translations. The category image is stored in the term meta key `featured_image` and a term's order in `term_order`. These two keys keep their names without a prefix for compatibility with sites that already use them. A formatted headline is stored in the meta key `_formatted_headline` of the post or term. Translation data and the popular posts list are cached in the object cache group `spoko_rest_api`, and the page views from Google Analytics in transients whose names start with `spoko_rest_ga4_pageviews_`; the settings screen has a button that clears both.

= Example =

Fetch a post with its extra fields and the menu from an Astro, Next.js or Nuxt build:

`
const api = 'https://cms.example.com/wp-json';
const [post] = await fetch(`${api}/wp/v2/posts?slug=hello-world`).then(r => r.json());
post.relative_link;      // "/hello-world/"
post.author_data.url;    // "/author/jane/"
post.featured_image_urls.large;
const menu = await fetch(`${api}/spoko/v1/navbar/en`).then(r => r.json());
`

== Installation ==

1. Install the plugin from Plugins > Add New, or upload the `spoko-headless-rest-api` folder to `/wp-content/plugins/`.
2. Activate it. The extra fields appear in REST responses at once.
3. Open **Settings → Headless REST API** in wp-admin (or **Settings** under the plugin on the Plugins screen) to turn features on or off, pick the navbar menus, and set up Headless Mode or Google Analytics 4 if you need them.
4. Optional: install Polylang for translations and a menu per language.

== Frequently Asked Questions ==

= Do I need to configure anything? =

No. The fields and routes work after activation with their defaults. Headless Mode, GA4 popular posts and comments over REST stay off until you turn them on.

= Does it work without Polylang? =

Yes. Without Polylang there is no `translations_data` or `available_languages`, and related posts are picked from all posts, not only those in one language. Everything else works the same.

= How do I sort categories in my own order? =

Request `/wp-json/wp/v2/categories?orderby=term_order`. The order comes from the `term_order` value, which a term-ordering plugin or your own code sets.

= Does it change what my theme shows? =

No. It adds data to REST responses and does not change the theme's pages. With Headless Mode on, visitors of the WordPress host are redirected to your frontend.

= Does it slow the site down? =

The extra fields are computed only for REST requests. Translation data and the popular posts list are kept in the object cache, so a persistent cache such as Redis helps. Page views from Google Analytics are stored for the time you set, with or without one. Related posts and the table of contents are computed on each request: on a busy site, cache the REST responses at your CDN or in your static build.

= Can AI agents edit content through this plugin? =

No. Version 1.2.0 had MCP abilities for that; they moved to the separate plugin [Spoko Content Editor for MCP](https://wordpress.org/plugins/spoko-content-mcp/), which edits drafts block by block and asks a person before publishing.

= Where do I report a bug or ask for help? =

On the plugin's support forum on WordPress.org, or in the [GitHub repository](https://github.com/spokospace/wordpress-headless-rest-api/issues). The plugin is developed by [spoko.space](https://spoko.space/wordpress-headless-rest-api/).

== Screenshots ==

1. Settings → Headless REST API, Features tab: the status tiles (Headless Mode, navbar menus, popular posts, cache) and a switch for every REST feature, from related posts and the table of contents to relative URLs, post counters and comments.
2. The Menus tab: one row per language, each choosing the menu served at `/spoko/v1/navbar/{lang}`.
3. A post from `/wp/v2/posts` with fields the plugin adds: `author_data`, `featured_image_urls` in every size, `relative_link`, `read_time` and `translations_data`. The core `link` is relative too.
4. The navbar menu from `/spoko/v1/navbar/en`: menu items with a `relative_url` each and their `child_items`, ready for a frontend's navigation.
5. The table of contents from `/spoko/v1/posts/{id}/toc`: each heading with its level and the anchor added to the rendered content.

== External services ==

The plugin connects to an external service only when you turn on **GA4 Popular Posts** on its settings screen and enter a Google Analytics 4 property ID and service account credentials. With the feature off, nothing is sent.

It uses Google Analytics 4, a service by Google LLC, to rank posts by page views for `GET /wp-json/spoko/v1/posts/popular`. The page views are stored in the site's database (or its persistent object cache) for the time you set, 6 hours by default; only when they are missing or out of date does a request to that route make the site contact Google:

* `https://oauth2.googleapis.com/token`: the site sends a JSON Web Token signed with the service account's private key (the account's email address, the read-only Analytics scope and a time stamp) and gets an access token back, which it keeps in the object cache for up to 55 minutes and never in the database. The private key itself is not sent.
* `https://analyticsdata.googleapis.com/v1beta/properties/{property-id}:runReport`: the site sends the access token, the GA4 property ID and a report request (page paths with their page views for the chosen period, at most 300 rows). No data about the visitor who made the request is sent.

Google's [Terms of Service](https://policies.google.com/terms), [Google Analytics Terms of Service](https://marketingplatform.google.com/about/analytics/terms/us/) and [Privacy Policy](https://policies.google.com/privacy).

== Changelog ==

= 2.0.0 =
* Changed: new name, Spoko Headless REST API (was SPOKO Enhanced WP REST API). The folder and main file are now `spoko-headless-rest-api/spoko-headless-rest-api.php` and the text domain `spoko-headless-rest-api`, so WordPress sees a new plugin: deactivate the old one before activating this one, then delete the old folder. The `spoko/v1` routes, the REST field names, the `spoko_rest_*` settings and the term meta keys did not change, so settings and content carry over.
* Changed: requires WordPress 6.9 (was 5.0) and PHP 8.1 (was 8.3); tested up to 7.2.
* Added: the GitHub build (the zip attached to each release on GitHub) updates itself from the plugin's GitHub releases, with **View details** taken from WordPress.org. The WordPress.org build gets its updates from WordPress.org and has no updater.
* Removed: the MCP abilities (`spoko/*` in the `spoko-content` category) and their "MCP Abilities" switch. They moved to Spoko Content Editor for MCP, which edits drafts only and asks a person before publishing. Its counterparts: `find-posts`, `get-blocks`, `create-draft`, `update-draft`, `create-term`, `check-links`. Still to come there: Rank Math SEO fields, media translation, attachments rewire and internal-link suggestions. Sites that use these abilities (polo.blue) stay on 1.2.0 until that work is done. The `spoko_rest_mcp_abilities_enabled` option is deleted on update. Removing the abilities does not change the REST output.
* Changed: `GET /spoko/v1/navbar/{lang}` works for every Polylang language, not only `pl` and `en`. A language the site does not have gets `404 language_not_found` instead of `404 rest_no_route`. Without Polylang the route serves the site language (the locale's language code, e.g. `de` for `de_DE`) and every language that already has a menu.
* Changed: the navbar menus are stored in one option, `spoko_rest_menus_navbar` (language slug => menu ID), with one row per language on the settings screen. On update, `spoko_rest_menus_navbar_pl` and `_en` are copied into it; they are still read for a language the new option lacks, and deleted when the menu settings are saved. `/navbar/pl`, `/navbar/en` and `/menus` answer as before.
* Changed: the settings screen moved to **Settings → Headless REST API** (with a **Settings** link on the Plugins screen) and has tabs (Features, Menus, Headless mode, Popular posts, Headlines, Cache) and status tiles, in the look of Spoko Content Editor for MCP. Settings are saved through the WordPress Settings API, one tab at a time; the option names are unchanged. Every admin string, notice and metabox label is translatable. The "Excerpt" label of the page quick edit now comes from the plugin's own translations instead of WordPress core's, so it stays in English until the plugin is translated into the site language.
* Changed: deactivating the plugin keeps its settings (it used to reset Related Posts to on). Deleting the plugin removes its `spoko_rest_*` settings, the GA4 key included; category images, term order and formatted headlines stay.
* Changed: saving a post no longer flushes the whole object cache. The plugin's own cache entries (`translations_data`, the popular posts list) are versioned instead: they are rebuilt after a post is saved (status change, trash and restore included), deleted or linked as a translation, after a featured image is set or removed (also without a post save) or an image's alt text or sizes change, and after a term or attachment changes (category counts included). A changed plugin setting, permalink, front page or Polylang setting and the "Clear cache" button make them stale too. The GA4 pageviews stay stored through post and term changes, for the configured hours; a changed setting or the "Clear cache" button drops them. Changes made straight in the database, past the WordPress API, show after the cache expires (an hour for `translations_data`).
* Security: `translations_data` on posts and pages lists only published translations. Draft, pending, private and scheduled translations are no longer returned (they were visible to guests), and a password-protected translation's excerpt is empty.
* Security: `GET /spoko/v1/menus` and `GET /spoko/v1/menus/{slug}` serve guests only the menus mapped as navbars in the settings (any other menu gets `404`), unless the user can `edit_theme_options`. A menu item that links to a draft, private or scheduled post is left out for visitors who cannot see that post.
* Security: menu items from `/spoko/v1/menus/{slug}` and `/spoko/v1/navbar/{lang}` carry only the ACF fields that ACF itself shows in the REST API: the field group needs **Show in REST API** switched on (ACF 5.11 or newer), and values come in ACF's REST format (e.g. an image as its ID, unless the `rest_api_format` setting is `standard`). Before, every ACF field of the item was returned.
* Security: `author_data` of a media item, or of a post in a status other than `publish` (a public status added by another plugin), is `null` for visitors when that user has no published post. Core hides such users from guests (`/wp/v2/users/{id}` answers `401`); before, their name, slug and description were returned.
* Security: the popular posts list is cached for everyone only when a guest's request builds it, so an excerpt that another plugin extends for logged-in readers does not reach guests.
* Security: `orderby` of `GET /spoko/v1/posts/{id}/related` accepts only `date`, `title`, `menu_order` and `rand`; anything else is rejected with `400 rest_invalid_param`.
* Security: the headline preview in the editor shows only the allowed tags, without running anything else in the text.
* Security: `GET /spoko/v1/posts/{id}/toc`, `GET /spoko/v1/pages/{id}/toc` and `GET /spoko/v1/posts/{id}/related` answer `404` for a post the visitor cannot read (draft, private, scheduled, or password-protected without `edit_post`).
* Security: the table of contents and the excerpts of related and popular posts are rendered with that post as the global post, as core's posts endpoint does. A plugin that restricts content by the current post (a membership or paywall plugin) now restricts them too; before, a member-only post's headings and the start of its text could be returned to guests.
* Security: the heading IDs the plugin adds to post content are read and written with WordPress's HTML API, which escapes them. When two headings shared an ID written in single quotes with a double quote inside, the renumbered heading kept the rest of that value as attributes of the tag; now only the ID changes. A heading that has a `data-id` but no `id` gets an ID.
* Security: heading IDs are added only to heading tags of the document. Text that only looks like a heading, inside an attribute value, a script, a textarea or a comment, is left as it is, and so is not listed in the table of contents. A `>` inside a quoted attribute no longer hides a heading from it.
* Security: `read_time` is `0 min read` for a post the visitor may not read, such as a post behind a password, whose content core keeps back.
* Fixed: a headline field sent as a list is ignored (it ended in an error), and an answer from Google Analytics that is not JSON counts as an empty report.
* Security: `lang` of `GET /spoko/v1/posts/popular` must be a registered Polylang language slug (or empty); anything else is rejected with `400 rest_invalid_param`. Without Polylang, a lowercase slug is accepted and ignored.
* Security: the popular posts list, cached for every reader, shows an empty excerpt for a password-protected post (as core REST does); before, the first reader's password cookie decided what everyone saw.
* Security: GA4 Service Account credentials can come from the `SPOKO_REST_GA4_CREDENTIALS` constant in wp-config.php (the JSON itself, or the path to a JSON file outside the web root); the key saved on the settings page is used only when the constant is not defined.
* Security: Headless Mode rebuilds the redirect on the configured frontend origin and base path, keeps the request path, sends visitors to the frontend's base URL when the path contains dot segments, backslashes, control or encoded slash/dot characters, and redirects through `wp_redirect()`. A frontend URL that is not an absolute http(s) URL now shows the Headless Mode notice instead of redirecting.
* Security: the category image and term headline fields save only with their own nonce; the "check again" link for unsynced category images needs one too. Form input is unslashed and sanitized, admin output escaped.
* Fixed: `author_data.url` is the relative author archive link, as documented (it returned the profile website with its host stripped).
* Fixed: `author_data` is read from the post, so it is filled in (and raises no PHP warning) when the request's `_fields` leaves out `author`, e.g. `?_fields=id,author_data`. Post types without author support still get `null`.
* Fixed: `GET /spoko/v1/posts/{id}/related` works without Polylang: related posts by shared tags, then by shared categories, with no language filter. A post that does not exist gets `404`. With Polylang nothing changes.
* Fixed: category `featured_image_urls` is in the REST API without Polylang too; only `translations_data` needs Polylang.
* Fixed: on a WordPress without the `wp_terms.term_order` column (core has none; term-ordering plugins add it), categories and tags no longer fail with an SQL error. There `orderby=term_order` is rejected with `400 rest_invalid_param`. The column check is stored, redone once a day and after a plugin is activated, deactivated or deleted (on every site of a network for a network-wide change).
* Fixed: the `term_order` field returns the order categories and tags are sorted by (the `wp_terms.term_order` column). With Polylang active it returned the `term_order` term meta (usually 0) instead; that meta is now used only when the column is missing. The field reads the cached term instead of one query per term.
* Fixed: Headless Mode shows its notice instead of redirecting visitors to wp-admin when WordPress rejects the frontend URL. The settings page no longer replaces an unusable frontend URL with an empty one while reporting success: it keeps the previous URL and shows an error.
* Fixed: the Headless Mode notice page uses the site language in `<html lang>` (it was always `en`), and its text is translatable.
* Fixed: a failed or empty GA4 report is asked again after 5 minutes, not on every request.
* Fixed: without a persistent object cache, every request to `/spoko/v1/posts/popular` called Google. The page views are now stored in a transient for the configured hours. `cached_at` is the time they were fetched (it was the current time).
* Fixed: the "Table of contents" switch turns off the `/toc` routes too, and the "Relative URLs" switch also decides the `link` of categories and tags (it was always relative).
* Fixed: with comment emails on, only ordinary comments send an email. An editor note (WordPress 6.9) sent the post author a second one, and a reaction to a note (WordPress 7.2) a "new comment" email.
* Fixed: a headline, or a category image, is saved only on the post or term being edited, not on another one saved in the same request. An excerpt saved with Quick Edit keeps its backslashes, and Quick Edit on pages is offered only to users who can edit the page.
* Fixed: the settings page styles load only on that page (they widened `.card` on every admin screen), and every script and style is enqueued instead of printed inline.
* Docs: readme rewritten for the WordPress.org directory, with an "External services" section for Google Analytics 4 and screenshots. The plugin's page is https://spoko.space/wordpress-headless-rest-api/ and support is on GitHub (`spokospace`).

= 1.2.0 =
* Added: MCP Abilities feature &mdash; nineteen Abilities API endpoints (read/list, posts/pages/terms CRUD with Rank Math SEO + featured images, Polylang translation pairing, post translation with media duplication, attachment rewire, and internal-linking helpers list/suggest/apply) for headless content workflows
* Added: Admin toggle "MCP Abilities" in Features Management
* Feature: Status-aware capability checks on post/page create and update
* Feature: Post-type guard prevents cross-post-type mutation
* Feature: Polylang translation linking is additive and rejects multi-group fusion
* Requires WordPress 6.9+ for MCP features (silently disabled on older versions); rest of plugin unchanged

= 1.0.8 =
* Added: Headless Mode - Complete headless WordPress functionality
* Added: Frontend redirect with URL path preservation
* Added: Admin panel settings for headless frontend URL
* Feature: Replaces standalone headless mode plugins
* Feature: 301 permanent redirects for SEO
* Feature: Admin/editors can still access WordPress admin
* Feature: REST API, GraphQL, WP-CLI, and CRON continue to work

= 1.0.7 =
* Fixed: REST route registration error for related posts endpoint
* Added: Read time calculation for all posts (read_time field)
* Added: Optional anonymous comments support via REST API
* Added: Optional email notifications for comments created via REST API
* Improved: Plugin architecture and code organization

= 1.0.6 =
* Enhanced post data with author, categories, tags
* Relative URL support
* Polylang integration
* Custom taxonomy ordering

= 1.0.0 =
* Initial release

== Upgrade Notice ==

= 2.0.0 =
New folder and main file (spoko-headless-rest-api): deactivate SPOKO Enhanced WP REST API before activating it; settings carry over. The MCP abilities moved to Spoko Content Editor for MCP. Requires WordPress 6.9 and PHP 8.1. Security fixes; REST routes and fields are unchanged.

= 1.2.0 =
Adds MCP abilities for AI agents (WordPress 6.9 or newer). The rest of the plugin is unchanged.

= 1.0.8 =
New: Headless Mode redirects visitors to your headless frontend while wp-admin and the REST API stay reachable.

= 1.0.7 =
Fixes the registration of the related posts route. New: reading time and optional comments over REST with email notifications.
