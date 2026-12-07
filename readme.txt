=== Spoko Headless REST API ===
Contributors: spoko
Tags: rest-api, headless, cms, api, polylang, multilingual, astro, nextjs
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Enhances WordPress REST API with additional fields, optimizations, and relative URL support. Perfect for headless WordPress setups.

== Description ==

Plugin enhances WordPress REST API with additional fields, optimizations, and relative URL support. Designed specifically for headless WordPress setups (Headless CMS) where WordPress serves as a backend API, while the frontend is built with modern frameworks like Astro, Next.js, Nuxt, or any other JavaScript framework.

= Why use this plugin? =

* Perfect for headless WordPress architectures
* Optimized for modern frontend frameworks (especially Astro)
* Simplified URL management across environments
* Enhanced data structure for better frontend integration
* Built-in support for multilingual sites (Polylang)

= Key Features =

**Enhanced Post Data**

* `author_data` - Extended author information including:
  * ID, name, nicename
  * Relative URL to author page
  * Avatar URL
  * Author description
* `featured_image_urls` - All registered image sizes with URLs
* `relative_link` - Post URL relative to site root
* `read_time` - Estimated reading time (e.g., "5 min read")
* `categories_data` - Enhanced category information:
  * ID, name, slug
  * Description and post count
  * Parent category ID
  * Relative URL to category archive
* `tags_data` - Enhanced tag information:
  * ID, name, slug
  * Description and post count
  * Relative URL to tag archive

**URL Management**

All URLs in the API response are converted to relative paths:

* Post permalinks
* Author page URLs
* Category archive URLs
* Tag archive URLs
* Featured image URLs
* Translation URLs (when Polylang is active)

This ensures consistent URL format across different environments (development, staging, production).

**Taxonomy Ordering**

* Custom term ordering via `term_order` parameter
* Works for both categories and tags
* Default ascending order for categories
* Example: `/wp-json/wp/v2/categories?orderby=term_order`

**Polylang Integration**

When Polylang is active, adds:

* `translations_data` - Available translations for:
  * Posts (with title, excerpt, status)
  * Categories (with name and slug)
  * Tags (with name and slug)
* `available_languages` - List of site languages
* Automatic language filtering in API requests

**Comments Support (Optional)**

Configurable via admin panel:

* Anonymous Comments - Allow posting comments via REST API without authentication
* Comment Notifications - Automatic email notifications to moderators when new comments are created via REST API

**Headless Mode (Optional)**

Complete headless WordPress functionality:

* Frontend Redirect - Automatically redirects all visitors to your headless frontend application
* Admin Access - Users with edit_posts capability can still access WordPress admin
* API Access - REST API, GraphQL, WP-CLI, and CRON continue to work normally
* Path Preservation - URL paths are preserved during redirect
* 301 Redirects - Permanent redirects for SEO
* No External Plugin Needed - Replaces standalone headless mode plugins

= Perfect for Headless WordPress =

This plugin is specifically designed for headless WordPress setups where:

* WordPress acts as a backend CMS/API
* Frontend is built with modern frameworks (Astro, Next.js, Nuxt, SvelteKit, etc.)
* You need consistent relative URLs across environments
* You want enhanced data structure without additional API calls

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/spoko-headless-rest-api` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress
3. The plugin works automatically - no configuration needed
4. (Optional) Install Polylang plugin for multilingual support

== Frequently Asked Questions ==

= Do I need to configure anything after activation? =

No, the plugin works automatically after activation. All REST API endpoints are enhanced immediately.

= Does this work with Polylang? =

Yes! The plugin automatically detects Polylang and adds translation data to posts, categories, and tags.

= Will this work with other page builders? =

Yes, the plugin enhances the core WordPress REST API, so it works with any setup including page builders like Elementor, Gutenberg, etc.

= Can I use this with non-headless WordPress? =

Yes, but it's specifically designed for headless setups. Traditional WordPress sites can use it too, but the benefits are optimized for headless architectures.

= What endpoints does this plugin enhance? =

* `/wp-json/wp/v2/posts`
* `/wp-json/wp/v2/pages`
* `/wp-json/wp/v2/categories`
* `/wp-json/wp/v2/tags`
* Custom post types (automatically)

= Does this plugin slow down my site? =

No, the plugin is optimized for performance and only adds minimal processing to API requests. It doesn't affect frontend performance at all.

== Screenshots ==

1. Enhanced post data with author information and relative URLs
2. Category data with custom ordering support
3. Multilingual support with Polylang integration
4. All image sizes available in REST API response

== Changelog ==

= Unreleased =
* Removed: the MCP abilities (`spoko/*` in the `spoko-content` category) and their "MCP Abilities" switch. They moved to Spoko Content Editor for MCP, which edits drafts only and asks a person before publishing. Its counterparts: `find-posts`, `get-blocks`, `create-draft`, `update-draft`, `create-term`, `check-links`. Still to come there: Rank Math SEO fields, media translation, attachments rewire and internal-link suggestions. Sites that use these abilities (polo.blue) stay on 1.2.0 until that work is done.
* Removed: the `spoko_rest_mcp_abilities_enabled` option, deleted on update.
* Removing the MCP abilities does not change the REST output (`spoko/v1` routes and the extra fields).
* Security: `translations_data` on posts and pages lists only published translations. Draft, pending, private and scheduled translations are no longer returned (they were visible to guests), and a password-protected translation's excerpt is empty
* Security: `GET /spoko/v1/menus` lists only the navbar menus mapped in the settings unless the user can `edit_theme_options`; `/menus/{slug}` and `/navbar/{lang}` are unchanged
* Security: `lang` of `GET /spoko/v1/posts/popular` must be a registered Polylang language slug (or empty); anything else is rejected with `400 rest_invalid_param`. Without Polylang, a lowercase slug is accepted and ignored
* Security: GA4 Service Account credentials can come from the `SPOKO_REST_GA4_CREDENTIALS` constant in wp-config.php (the JSON itself, or the path to a JSON file outside the web root); the key saved on the settings page is used only when the constant is not defined
* Security: Headless Mode rebuilds the redirect on the configured frontend origin and base path, keeps the request path, sends visitors to the frontend's base URL when the path contains dot segments, backslashes, control or encoded slash/dot characters, and redirects through `wp_redirect()`. A frontend URL that is not an absolute http(s) URL now shows the Headless Mode notice instead of redirecting
* Fixed: `author_data.url` is the relative author archive link, as documented (it returned the profile website with its host stripped)
* Changed: requires PHP 8.1 (was 8.3) and WordPress 6.3 (was 5.0); tested up to 7.1
* Changed: deactivating the plugin keeps its settings (it used to reset Related Posts to on). Deleting the plugin removes its `spoko_rest_*` settings, the GA4 key included; category images, term order and formatted headlines stay
* Changed: saving a post no longer flushes the whole object cache. The plugin's own cache entries (`translations_data`, the popular posts list) are versioned instead: they are rebuilt after a post is saved (status change, trash and restore included), deleted or linked as a translation, after a featured image is set or removed (also without a post save) or an image's alt text or sizes change, and after a term or attachment changes (category counts included). A changed plugin setting, permalink, front page or Polylang setting and the "Clear cache" button make them stale too. The GA4 pageviews themselves stay cached for the configured hours. Changes made straight in the database, past the WordPress API, show after the cache expires (an hour for `translations_data`)
* Fixed: on a WordPress without the `wp_terms.term_order` column (core has none; term-ordering plugins add it), categories and tags no longer fail with an SQL error. There `orderby=term_order` is rejected with `400 rest_invalid_param`. The column check is stored, redone once a day and after a plugin is activated, deactivated or deleted (on every site of a network for a network-wide change)
* Fixed: the `term_order` field returns the order categories and tags are sorted by (the `wp_terms.term_order` column). With Polylang active it returned the `term_order` term meta (usually 0) instead; that meta is now used only when the column is missing. The field reads the cached term instead of one query per term
* Fixed: Headless Mode shows its notice instead of redirecting visitors to wp-admin when WordPress rejects the frontend URL. The settings page no longer replaces an unusable frontend URL with an empty one while reporting success: it keeps the previous URL and shows an error
* Fixed: a failed or empty GA4 report is asked again after 5 minutes, not on every request
* Security: the popular posts list, cached for every reader, shows an empty excerpt for a password-protected post (as core REST does); before, the first reader's password cookie decided what everyone saw
* Fixed: the settings page styles load only on that page (they widened `.card` on every admin screen), and every script and style is enqueued instead of printed inline
* Security: the category image and term headline fields save only with their own nonce; the "check again" link for unsynced category images needs one too. Form input is unslashed and sanitized, admin output escaped
* Fixed: `author_data` is read from the post, so it is filled in (and raises no PHP warning) when the request's `_fields` leaves out `author`, e.g. `?_fields=id,author_data`. Post types without author support still get `null`
* Fixed: `GET /spoko/v1/posts/{id}/related` works without Polylang: related posts by shared tags, then by shared categories, with no language filter. A post that does not exist gets `404`. With Polylang nothing changes
* Fixed: category `featured_image_urls` is in the REST API without Polylang too; only `translations_data` needs Polylang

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
* Current stable version
* Enhanced post data with author, categories, tags
* Relative URL support
* Polylang integration
* Custom taxonomy ordering

= 1.0.0 =
* Initial release

== Upgrade Notice ==

= 1.0.8 =
Major new feature: Headless Mode - Replaces standalone headless mode plugins. Redirect visitors to your headless frontend while keeping WordPress admin and API accessible.

= 1.0.7 =
Important bug fix for REST route registration. New features: read time calculation and optional anonymous comments support with email notifications.

= 1.0.6 =
Current stable version with full feature set for headless WordPress setups.

== Usage Examples ==

**Basic Post Request**

`
fetch('/wp-json/wp/v2/posts')
  .then(res => res.json())
  .then(posts => {
    const post = posts[0];
    console.log(post.relative_link);        // "/blog/post-title"
    console.log(post.author_data.url);      // "/author/john-doe"
  });
`

**Categories with Custom Order**

`
fetch('/wp-json/wp/v2/categories?orderby=term_order')
  .then(res => res.json())
  .then(categories => {
    // Returns categories in custom order
  });
`

**Multilingual Support (Polylang)**

`
fetch('/wp-json/wp/v2/posts/123')
  .then(res => res.json())
  .then(post => {
    console.log(post.translations_data); // All translations
    console.log(post.available_languages); // ["en", "pl"]
  });
`

== Support ==

For support, please visit: [https://github.com/spoko-space](https://github.com/spoko-space)

== Credits ==

Developed by [spoko.space](https://spoko.space)