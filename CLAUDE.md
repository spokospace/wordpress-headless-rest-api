# Spoko Headless REST API

WordPress plugin that extends the REST API for headless CMS architecture. Used to power [polo.blue](https://polo.blue) blog built with Astro framework.

## Purpose

This plugin transforms WordPress into a powerful headless CMS by enhancing the REST API with additional endpoints and data fields. It enables building fast static sites with modern frameworks like Astro, Next.js, or Nuxt.

## Architecture

- **Pattern**: Singleton + Feature Factory
- **PHP Version**: 8.1+
- **WordPress**: 6.9+
- **Namespace**: `Spoko\EnhancedRestAPI`

### Directory Structure

```
src/
├── Core/
│   ├── Plugin.php          # Main orchestrator (singleton)
│   └── Singleton.php       # Base singleton class
├── Features/               # Feature modules (14 features)
│   ├── PostFields.php      # Extended post data (author, images, read_time)
│   ├── TaxonomyFields.php  # Extended taxonomy data
│   ├── MenusEndpoint.php   # Navigation menus REST API
│   ├── RelatedPosts.php    # Related posts endpoint
│   ├── TableOfContents.php # TOC generation from headings
│   ├── GA4PopularPosts.php # Google Analytics popular posts
│   ├── PolylangSupport.php # Multilingual support (PL/EN)
│   ├── HeadlessMode.php    # Redirect frontend to Astro
│   └── ...
├── Services/
│   ├── ErrorLogger.php     # Debug logging
│   ├── CacheVersion.php    # Versioned object cache keys (invalidation)
│   ├── TranslationCache.php # Cached translations_data
│   └── GA4Client.php       # Google Analytics 4 API client
└── Helpers/
    └── PostAccess.php      # May the visitor see or read a post
```

## Key Features

### REST API Endpoints

All custom endpoints use the `spoko/v1` namespace (following WordPress REST API best practices).

| Endpoint | Description |
|----------|-------------|
| `GET /wp-json/spoko/v1/navbar/{lang}` | Navigation menu for a Polylang language (or the site language) |
| `GET /wp-json/spoko/v1/menus` | List all menus |
| `GET /wp-json/spoko/v1/menus/{slug}` | Get menu by slug |
| `GET /wp-json/spoko/v1/posts/{id}/related` | Related posts by tags/categories |
| `GET /wp-json/spoko/v1/posts/{id}/toc` | Table of contents |
| `GET /wp-json/spoko/v1/pages/{id}/toc` | Table of contents for pages |
| `GET /wp-json/spoko/v1/posts/popular` | GA4 popular posts |

### Extended REST Fields

Posts and pages include additional fields:
- `author_data` - Full author object with avatar
- `featured_image_urls` - All image sizes
- `read_time` - Estimated reading time
- `translations_data` - Polylang translations
- `categories_data` / `tags_data` - Full taxonomy data
- `relative_link` - Relative URL for frontend routing

### Polylang Integration

The blog supports Polish (PL) and English (EN) languages via Polylang plugin. Menu endpoints and content filtering respect language context.

## Adding New Features

1. Create class in `src/Features/`
2. Implement one or more methods:
   - `register()` - Called on init (global features)
   - `registerRestRoutes()` - REST route registration
   - `registerRestFields()` - REST field registration
   - `registerAdmin()` - Admin UI (metaboxes, columns)
3. Add to `Plugin::initFeatures()` array

### Feature Example

```php
<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

class MyFeature
{
    private const REST_NAMESPACE = 'spoko/v1';

    public function registerRestRoutes(): void
    {
        if (!get_option('spoko_rest_myfeature_enabled', true)) {
            return;
        }

        register_rest_route(self::REST_NAMESPACE, '/myendpoint', [
            'methods' => 'GET',
            'callback' => [$this, 'handleRequest'],
            'permission_callback' => '__return_true'
        ]);
    }
}
```

## Configuration

All features can be toggled in wp-admin under **Settings → Headless REST API** (`AdminInterface`, Settings API with one option group per tab).

Options are stored with prefix `spoko_rest_*`:
- `spoko_rest_menus_enabled`
- `spoko_rest_menus_navbar` (language slug => menu term ID; the 1.x `_pl` / `_en` options are a read fallback)
- `spoko_rest_related_posts_enabled`
- `spoko_rest_toc_enabled`
- `spoko_rest_headless_mode_enabled`
- `spoko_rest_headless_client_url`

## Frontend Integration

The Astro frontend at polo.blue fetches data from these endpoints:

```typescript
// Example: Fetching navigation menu
const response = await fetch(`${WP_API}/spoko/v1/navbar/${lang}`);
const menu = await response.json();

// Example: Fetching related posts
const related = await fetch(`${WP_API}/spoko/v1/posts/${postId}/related`);

// Example: Fetching posts with extended data (native WP endpoint with custom fields)
const posts = await fetch(`${WP_API}/wp/v2/posts?_embed`);
```

## Caching

- Uses WordPress Object Cache (Redis when available); the GA4 pageviews are transients
- Cache group: `spoko_rest_api` (`CacheVersion::GROUP`)
- Build every key with `CacheVersion::key()`. It carries two stamps: a content stamp, bumped when a
  post is saved, deleted or linked as a translation, when a term or attachment changes and when the
  featured image meta (`_thumbnail_id`, image alt text, image sizes) changes (other meta writes, such
  as the editor lock, do not bump it), and a settings stamp, bumped on a `spoko_rest_*`, permalink,
  front page or Polylang option change and on "Clear cache". `key()` takes the name only. Never delete
  object cache entries one by one and never call `wp_cache_flush()`. The GA4 pageviews do not depend
  on posts and must outlive the request without a persistent object cache, so they are transients
  (`CacheVersion::PAGEVIEWS_TRANSIENT` + period), deleted in `CacheVersion::bumpSettings()` with the
  settings stamp. A new cached value that depends on another event or meta key
  needs it in `CacheVersion`
- The stamps are stored with an explicit week-long TTL, not through `wp_cache_set_last_changed()`:
  LiteSpeed's object cache (used on blog.polo.blue) gives entries without one a 6-minute lifetime
- Configurable TTL per feature
- Manual cache clear via admin panel

## Development Notes

- All files use `declare(strict_types=1)`
- Error handling with try-catch and graceful fallbacks
- ErrorLogger writes to `debug.log` when `WP_DEBUG` is enabled
- No external composer dependencies
- Every PHP file starts with `defined('ABSPATH') || exit;` (after `namespace`); scripts and styles live in
  `src/js/` and `src/css/` and are enqueued, never printed inline
- Coding standards: `phpcs.xml.dist` (WordPress-Extra without the pure code-style sniffs, plus
  PHPCompatibilityWP for PHP 8.1+). Install PHPCS, WPCS 3 and PHPCompatibilityWP outside the repo and run
  `phpcs` from the plugin root; it must report no errors. Every `phpcs:ignore` carries its reason
- `uninstall.php` lists every option the plugin stores: add new options there too
