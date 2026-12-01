<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

final class AbilitiesFeature
{
    public const OPTION_ENABLED = 'spoko_rest_mcp_abilities_enabled';

    /** Abilities API category shared with Spoko Content Editor for MCP. */
    public const CATEGORY = 'spoko-content';

    public function register(): void
    {
        if (!self::isEnabled()) {
            return;
        }

        add_action('wp_abilities_api_categories_init', [$this, 'registerCategory']);
        add_action('wp_abilities_api_init', [$this, 'registerAbilities']);
    }

    public static function isEnabled(): bool
    {
        return get_option(self::OPTION_ENABLED, '1') === '1' && function_exists('wp_register_ability');
    }

    public function registerCategory(): void
    {
        // Spoko Content Editor for MCP registers the same category. Whichever plugin runs first registers it; the
        // other skips, since registering it twice makes WordPress log a _doing_it_wrong notice on every request.
        if (!function_exists('wp_register_ability_category') || wp_has_ability_category(self::CATEGORY)) {
            return;
        }

        wp_register_ability_category(
            self::CATEGORY,
            [
                'label'       => __('SPOKO content workflows', 'spoko-enhanced-rest-api'),
                'description' => __('Headless content management: read/list/CRUD for posts/pages/terms, Rank Math SEO, featured images, Polylang translation pairing, and internal-linking helpers.', 'spoko-enhanced-rest-api'),
            ]
        );
    }

    public function registerAbilities(): void
    {
        if (!function_exists('wp_register_ability')) {
            return;
        }

        Read::register();
        Posts::register();
        Pages::register();
        Terms::register();
        Links::register();

        if (function_exists('pll_set_post_language') && function_exists('pll_save_post_translations')) {
            Translations::register();
            Translate::register();
            Rewire::register();
        }
    }
}
