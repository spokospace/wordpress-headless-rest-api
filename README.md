# Spoko Headless REST API

Formerly *SPOKO Enhanced WP REST API*. The REST namespace (`spoko/v1`), field names and `spoko_rest_*` options did not change with the name.

Plugin enhances WordPress REST API with additional fields, optimizations, relative URL support, and GA4 Popular Posts integration. Designed specifically for headless WordPress setups (Headless CMS) where WordPress serves as a backend API, while the frontend is built with modern frameworks like Astro, Next.js, Nuxt, or any other JavaScript framework.

## Why use this plugin?
- Perfect for headless WordPress architectures
- Optimized for modern frontend frameworks (especially Astro)
- Simplified URL management across environments
- Enhanced data structure for better frontend integration
- Built-in support for multilingual sites (Polylang)

## Key Features

### Enhanced Post Data
- `author_data` - Extended author information including:
 - ID, name, nicename
 - Relative URL to author page
 - Avatar URL
 - Author description
- `featured_image_urls` - All registered image sizes with URLs
- `relative_link` - Post URL relative to site root
- `read_time` - Estimated reading time (e.g., "5 min read")
- `categories_data` - Enhanced category information:
 - ID, name, slug
 - Description and post count
 - Parent category ID
 - Relative URL to category archive
- `tags_data` - Enhanced tag information:
 - ID, name, slug
 - Description and post count
 - Relative URL to tag archive

### URL Management
With the "Relative URLs" switch on (the default), URLs in the API response are relative paths:
- Post permalinks
- Author page URLs
- Category archive URLs
- Tag archive URLs
- Featured image URLs
- Translation URLs (when Polylang is active)

This ensures consistent URL format across different environments (development, staging, production).

### Taxonomy Ordering
- Custom term ordering via `term_order` parameter
- Works for both categories and tags
- Default ascending order for categories
- Example: `/wp-json/wp/v2/categories?orderby=term_order`

### Polylang Integration
When Polylang is active, adds:
- `translations_data` - Available translations for:
 - Posts (with title, excerpt, status)
 - Categories (with name and slug)
 - Tags (with name and slug)
- `available_languages` - List of site languages
- Automatic language filtering in API requests

### Comments Support (Optional)
Configurable via admin panel:
- **Anonymous Comments** - Allow posting comments via REST API without authentication
- **Comment Notifications** - Email about each new comment created via REST API: to the post author when it is approved, to the moderators when it waits for approval (each when that email is on in Settings → Discussion)

### Headless Mode (Optional)
Complete headless WordPress functionality:
- **Frontend Redirect** - Automatically redirects all visitors to your headless frontend application
- **Admin Access** - Users with `edit_posts` capability can still access WordPress admin
- **API Access** - REST API, GraphQL, WP-CLI, and CRON continue to work normally
- **Path Preservation** - URL paths are preserved during redirect (e.g., `/blog/post-slug` → `https://frontend.com/blog/post-slug`)
- **301 Redirects** - Permanent redirects for SEO
- **No External Plugin Needed** - Replaces standalone headless mode plugins

### GA4 Popular Posts (Optional)
Fetch popular posts based on real Google Analytics 4 pageview data:
- **Real Analytics Data** - Posts ranked by actual pageviews from GA4
- **Multilingual Support** - Filter by language (Polylang integration)
- **Configurable Period** - 7, 14, 30, or 90 days
- **Smart Caching** - Configurable cache duration (1-24 hours)
- **Service Account Auth** - Secure JWT-based authentication with Google
- **No Google SDK Required** - Lightweight implementation using WordPress HTTP API

## Usage Examples

### Basic Post Request
```javascript
// Fetch posts with enhanced data
fetch('/wp-json/wp/v2/posts')
 .then(res => res.json())
 .then(posts => {
   const post = posts[0];
   
   // Relative URLs
   console.log(post.relative_link);        // "/blog/post-title"
   console.log(post.author_data.url);      // "/author/john-doe"
   
   // Enhanced author data
   console.log(post.author_data);
   // {
   //   id: 1,
   //   name: "John Doe",
   //   nicename: "john-doe",
   //   slug: "john-doe",
   //   avatar: "/path/to/avatar.jpg",
   //   description: "Author bio...",
   //   url: "/author/john-doe"
   // }
   
   // Image sizes
   console.log(post.featured_image_urls);
   // {
   //   thumbnail: "/uploads/image-150x150.jpg",
   //   medium: "/uploads/image-300x200.jpg",
   //   large: "/uploads/image-1024x768.jpg",
   //   full: "/uploads/image.jpg"
   // }
 });
```

### Categories with Custom Order

```javascript
// Custom term order for categories
fetch('/wp-json/wp/v2/categories?orderby=term_order')
  .then(res => res.json())
  .then(categories => {
    // Response example:
    // [
    //   {
    //     "id": 5,
    //     "count": 12,
    //     "description": "Main category",
    //     "link": "/category/main",
    //     "name": "Main Category",
    //     "slug": "main",
    //     "taxonomy": "category",
    //     "parent": 0,
    //     "term_order": 1
    //   },
    //   ...
    // ]
  });

// Same works for tags
fetch('/wp-json/wp/v2/tags?orderby=term_order')
```

### Multilingual Support (Polylang)

```javascript
// Get post with translations
fetch('/wp-json/wp/v2/posts/123')
  .then(res => res.json())
  .then(post => {
    // translations_data example:
    // {
    //   "id": 123,
    //   "translations_data": {
    //     "en": {
    //       "id": 123,
    //       "title": "English Title",
    //       "slug": "english-title",
    //       "link": "/blog/english-title",
    //       "excerpt": "Post excerpt...",
    //       "status": "publish",
    //       "featured_image": 456
    //     },
    //     "pl": {
    //       "id": 124,
    //       "title": "Polski Tytuł",
    //       "slug": "polski-tytul",
    //       "link": "/pl/blog/polski-tytul",
    //       "excerpt": "Fragment wpisu...",
    //       "status": "publish",
    //       "featured_image": 457
    //     }
    //   }
    // }
    
    // Get category with translations
    fetch('/wp-json/wp/v2/categories/45')
      .then(res => res.json())
      .then(category => {
        // translations_data example:
        // {
        //   "id": 45,
        //   "translations_data": {
        //     "en": {
        //       "id": 45,
        //       "name": "News",
        //       "slug": "news",
        //       "link": "/category/news"
        //     },
        //     "pl": {
        //       "id": 46,
        //       "name": "Aktualności",
        //       "slug": "aktualnosci",
        //       "link": "/pl/kategoria/aktualnosci"
        //     }
        //   }
        // }
      });
  });

// Get all available languages
fetch('/wp-json/wp/v2/posts/123')
  .then(res => res.json())
  .then(post => {
    console.log(post.available_languages); // ["en", "pl"]
  });
```

### GA4 Popular Posts

```javascript
// Get the 20 most popular posts from the last 30 days (defaults)
fetch('/wp-json/spoko/v1/posts/popular')
  .then(res => res.json())
  .then(data => {
    // Response example:
    // {
    //   "posts": [
    //     {
    //       "id": 123,
    //       "title": { "rendered": "Most Popular Article" },
    //       "slug": "most-popular-article",
    //       "link": "/blog/most-popular-article",
    //       "date": "2025-01-15T10:30:00+00:00",
    //       "pageviews": 1542,
    //       "featured_image_urls": { "thumbnail": "...", "medium": "...", "full": "..." },
    //       "excerpt": { "rendered": "Article excerpt..." },
    //       "categories_data": [{ "id": 5, "name": "News", "slug": "news" }],
    //       "lang": "en"
    //     },
    //     ...
    //   ],
    //   "total": 12,
    //   "period": "30d",
    //   "cached": true,
    //   "cached_at": "2025-01-20T08:00:00+00:00"
    // }
  });

// Get popular posts with custom parameters
fetch('/wp-json/spoko/v1/posts/popular?limit=6&period=7d&lang=pl')
  .then(res => res.json())
  .then(data => {
    // Returns 6 most popular Polish posts from last 7 days
    console.log(data.posts);
  });

// Available parameters:
// - limit: 1-50 (default: 20)
// - period: 7d, 14d, 30d, 90d (default: 30d)
// - lang: language slug, e.g., "en", "pl" (requires Polylang)
```

## GA4 Configuration

To use the GA4 Popular Posts feature, you need to configure Google Analytics 4 access:

### 1. Create a Service Account
1. Go to [Google Cloud Console → Service Accounts](https://console.cloud.google.com/iam-admin/serviceaccounts)
2. Select your project (or create one)
3. Click "Create Service Account"
4. Give it a name (e.g., "WordPress GA4 Reader")
5. Click "Create and Continue"
6. Skip the optional steps and click "Done"

### 2. Generate JSON Key
1. Click on the newly created service account
2. Go to "Keys" tab
3. Click "Add Key" → "Create new key"
4. Select "JSON" and click "Create"
5. Save the downloaded JSON file

### 3. Grant GA4 Access
1. Go to [Google Analytics](https://analytics.google.com/)
2. Navigate to Admin → Property Access Management
3. Click "+" to add a new user
4. Enter the service account email (from the JSON file: `client_email`)
5. Set role to "Viewer"
6. Click "Add"

### 4. Configure Plugin
1. Go to Settings → Headless REST API in WordPress admin
2. Open the "Popular posts" tab
3. Enable the feature
4. Enter your GA4 Property ID (numeric, e.g., `123456789`)
5. Paste the entire JSON credentials content

To keep the private key out of the database, define the credentials in `wp-config.php` instead of
pasting them; the constant wins over the saved key:

```php
// Path to the JSON key file, kept outside the web root (or the JSON string itself)
define('SPOKO_REST_GA4_CREDENTIALS', '/home/example/ga4-service-account.json');
```
6. Set cache duration (recommended: 6 hours)
7. Save settings

## Updates and releases

There are two builds of the same code:

- **GitHub build** (`dist/spoko-headless-rest-api.zip`, the GitHub release asset) updates itself
  from this repo's GitHub releases (`updater.php`): the Plugins screen shows the new version, and
  with **Enable auto-updates** on, WordPress installs it by itself. A release counts when its tag
  is a higher version (`v2.0.1`), it is not a draft or a prerelease, and it has the asset
  `spoko-headless-rest-api.zip`. Its **View details** popup shows the plugin's WordPress.org page
  (banner, description, FAQ, screenshots, ratings) with the GitHub release's version and package;
  a release WordPress.org does not have yet adds its notes on top of the changelog.
- **WordPress.org build** (`dist/wporg/spoko-headless-rest-api.zip`) has no `updater.php`, since
  the plugin directory does not allow plugins to update themselves; WordPress.org delivers its
  updates. The plugin loads the updater only when the file is there.

A git checkout of this repository used as the plugin folder (a dev site, a junction to a worktree)
has `updater.php` too, so WordPress offers it the GitHub releases as updates; installing one
replaces the checkout's files with the zip. Leave auto-updates off for such a copy.

Both zips have the top folder `spoko-headless-rest-api/` and hold only the plugin itself: the main
file, `uninstall.php`, `src/`, `readme.txt` and `LICENSE` (the GitHub build adds `updater.php` and
this README). `CLAUDE.md`, `docs/`, `art/`, `tests/`, `bin/`, `composer.json` and `phpcs.xml.dist`
stay in the repository.

Releasing (no CI needed):

1. Bump `Version:` in the plugin header, `Plugin::VERSION` in `src/Core/Plugin.php` and
   `Stable tag` in `readme.txt` (the script refuses if they differ), add the changelog entry and
   an upgrade notice (at most 300 characters) to `readme.txt`, merge to `main`.
2. On `main`, run `bin/release.sh --publish`. It builds both zips with `git archive` from the
   committed `HEAD` (it refuses with uncommitted changes) and creates the GitHub release
   `v<version>` with the GitHub build and this version's `readme.txt` changelog entry as notes.
   Without `--publish` it only builds the zips. On Windows, run it from Git Bash: `bash` started
   from PowerShell may be WSL, whose git sees the checkout as modified and the script refuses.
3. WordPress.org (SVN `https://plugins.svn.wordpress.org/spoko-headless-rest-api`): unzip the
   WordPress.org build into the SVN checkout's `trunk/` (replacing its files),
   `svn copy trunk tags/<version>`, and `svn commit --username spokospace`. SVN wants the SVN
   password generated under Account & Security on profiles.wordpress.org, not the login password.
   The directory assets are `art/wporg/*.jpg|png` and go to SVN `assets/` (not `trunk/`) with
   `svn:mime-type` set.

`.gitattributes` keeps the zips on LF line endings, also when the checkout uses `core.autocrlf`.

Before a WordPress.org release, run [Plugin Check](https://wordpress.org/plugins/plugin-check/)
on the WordPress.org build (`wp plugin check spoko-headless-rest-api --include-experimental`) and
fix what it reports. Keep every upgrade notice under 300 characters.

Last run: Plugin Check 2.2.0 on the 2.0.0 WordPress.org build, 2026-12-07, every check including the
experimental and runtime ones: no errors, no warnings. The first run found five warnings, fixed in
2.0.0: four `TextDomainMismatch` (the page quick edit borrowed core's text domain) and one
`PostNotIn_post__not_in` (related posts now ask for one post more and drop the post itself).

Plugin Check runs its runtime checks from WP-CLI only when the checked plugin is active,
`plugin check` comes first on the command line (before `--path` and the other global options),
Plugin Check's own folder is named `plugin-check`, and `wp-content/object-cache.php` is absent or
its own drop-in. Otherwise it runs the static checks alone and does not say so.

## Tests

No WordPress install or database needed: WordPress functions are stubbed.

```bash
php tests/cache.php
php tests/navbar.php
php tests/rest-fields.php
php tests/security.php
php tests/settings.php
php tests/updater.php
```

`tests/toc.php` checks the heading IDs with WordPress's real HTML API, so it needs a WordPress folder
(any copy that holds `wp-includes`); without `WP_CORE_DIR` it is skipped:

```bash
WP_CORE_DIR=/path/to/wordpress php tests/toc.php
```