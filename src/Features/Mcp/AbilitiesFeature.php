<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

final class AbilitiesFeature
{
    public const OPTION_ENABLED = 'spoko_rest_mcp_abilities_enabled';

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
        if (!function_exists('wp_register_ability_category')) {
            return;
        }

        wp_register_ability_category(
            'spoko-content',
            [
                'label'       => __('SPOKO content workflows', 'spoko-enhanced-rest-api'),
                'description' => __('Headless content management: posts/pages/terms CRUD and Polylang translation pairing.', 'spoko-enhanced-rest-api'),
            ]
        );
    }

    public function registerAbilities(): void
    {
        if (!function_exists('wp_register_ability')) {
            return;
        }

        Posts::register();
        Pages::register();
        Terms::register();

        if (function_exists('pll_set_post_language') && function_exists('pll_save_post_translations')) {
            Translations::register();
        }
    }
}
