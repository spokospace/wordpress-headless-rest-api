<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Services;

defined('ABSPATH') || exit;

/**
 * translations_data of posts and terms, under keys from CacheVersion::key().
 */
class TranslationCache
{
    // Cache lifetime (1 hour)
    private const CACHE_EXPIRE = HOUR_IN_SECONDS;

    // Cache key prefix
    private const CACHE_KEY_PREFIX = 'translation_';

    public function __construct(
        private ErrorLogger $logger
    ) {}

    public function get(string $type, int $id, callable $callback): ?array
    {
        $key = CacheVersion::key(self::CACHE_KEY_PREFIX . "_{$type}_{$id}");
        $data = wp_cache_get($key, CacheVersion::GROUP);

        if ($data === false) {
            try {
                $data = $callback();
                if ($data !== null) {
                    wp_cache_set($key, $data, CacheVersion::GROUP, self::CACHE_EXPIRE);
                }
            } catch (\Exception $e) {
                $this->logger->logError('Cache callback error', [
                    'type' => $type,
                    'id' => $id,
                    'error' => $e->getMessage()
                ]);
                return null;
            }
        }

        return $data;
    }

    /**
     * The "Clear cache" button: every versioned entry of the plugin (translations, popular posts)
     * becomes stale.
     */
    public function clear(): void
    {
        CacheVersion::purge();

        $this->logger->logError('Cache cleared', [
            'group' => CacheVersion::GROUP,
            'time' => current_time('mysql')
        ]);
    }

    public function getStats(): array
    {
        $stats = [
            'group' => CacheVersion::GROUP,
            'expire_time' => self::CACHE_EXPIRE . 's',
            'using_redis' => false,
            'last_cleared' => get_option('spoko_rest_cache_last_clear')
        ];

        $redis = function_exists('wp_redis') ? wp_redis() : null;
        if ($redis) {
            try {
                $info = $redis->info();
                $stats['using_redis'] = true;
                $stats['redis_version'] = $info['redis_version'] ?? 'unknown';
                $stats['redis_memory_used'] = $info['used_memory_human'] ?? 'unknown';
                $stats['redis_hits'] = $info['keyspace_hits'] ?? 0;
                $stats['redis_misses'] = $info['keyspace_misses'] ?? 0;
            } catch (\Exception $e) {
                $this->logger->logError('Redis stats error', [
                    'error' => $e->getMessage()
                ]);
            }
        }

        return $stats;
    }

    public function sanitizeData(?array $data): ?array
    {
        if (!is_array($data)) {
            return null;
        }

        return array_filter($data, function ($langData) {
            return !empty($langData) && is_array($langData) &&
                !empty($langData['id']) && !empty($langData['link']);
        });
    }
}