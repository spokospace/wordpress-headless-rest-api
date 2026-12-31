<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Services;

defined('ABSPATH') || exit;

/**
 * Google Analytics 4 Data API Client
 *
 * Uses Service Account authentication with JWT tokens.
 * Communicates with GA4 Data API v1 via WordPress HTTP API.
 *
 * @see https://developers.google.com/analytics/devguides/reporting/data/v1
 */
class GA4Client
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const GA4_API_BASE = 'https://analyticsdata.googleapis.com/v1beta/properties/';
    /** Followed by a hash of the Service Account, so a new key (from any source) gets its own token. */
    private const TOKEN_CACHE_KEY = 'spoko_ga4_access_token_';

    /** wp-config.php constant with the Service Account JSON, or the path to the JSON file. */
    public const CREDENTIALS_CONSTANT = 'SPOKO_REST_GA4_CREDENTIALS';

    private ?array $credentials = null;

    public function __construct(
        private ErrorLogger $logger
    ) {}

    /**
     * Fetch page view data from GA4
     *
     * @param string $propertyId GA4 Property ID (numeric)
     * @param string $period Date range: 7d, 14d, 30d, 90d
     * @param int $limit Maximum results to return
     * @return array Array of ['path' => string, 'pageviews' => int]
     */
    public function fetchPageViews(string $propertyId, string $period = '30d', int $limit = 20): array
    {
        $credentials = $this->getCredentials();
        if (!$credentials) {
            return [];
        }

        $accessToken = $this->getAccessToken($credentials);
        if (!$accessToken) {
            return [];
        }

        return $this->runReport($propertyId, $accessToken, $period, $limit);
    }

    /**
     * Where the Service Account JSON comes from, in order:
     * 1. the SPOKO_REST_GA4_CREDENTIALS constant in wp-config.php, holding either the JSON itself
     *    or the absolute path to the JSON file (keep that file outside the web root);
     * 2. the spoko_rest_ga4_credentials option saved from the settings page (fallback).
     *
     * @return array{source: 'constant'|'file'|'option', json: string} (json is '' when nothing is configured)
     */
    public static function credentialsSource(): array
    {
        if (defined(self::CREDENTIALS_CONSTANT)) {
            $value = trim((string) constant(self::CREDENTIALS_CONSTANT));

            if (str_starts_with($value, '{')) {
                return ['source' => 'constant', 'json' => $value];
            }

            // A local file named in wp-config.php, not a URL.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            return ['source' => 'file', 'json' => is_readable($value) ? (string) file_get_contents($value) : ''];
        }

        return ['source' => 'option', 'json' => (string) get_option('spoko_rest_ga4_credentials', '')];
    }

    /**
     * Parse the Service Account credentials (see credentialsSource())
     */
    private function getCredentials(): ?array
    {
        if ($this->credentials !== null) {
            return $this->credentials;
        }

        ['source' => $source, 'json' => $credentialsJson] = self::credentialsSource();
        if ($credentialsJson === '') {
            if ($source === 'file') {
                $this->logger->logError('GA4: credentials file from ' . self::CREDENTIALS_CONSTANT . ' is missing or unreadable');
            }
            return null;
        }

        $credentials = json_decode($credentialsJson, true);
        if (!$credentials || !isset($credentials['client_email'], $credentials['private_key'])) {
            $this->logger->logError('GA4: Invalid credentials format', ['source' => $source]);
            return null;
        }

        $this->credentials = $credentials;
        return $credentials;
    }

    /**
     * Get or refresh OAuth2 access token using JWT
     */
    private function getAccessToken(array $credentials): ?string
    {
        // Check cache first
        $tokenKey = self::TOKEN_CACHE_KEY . md5($credentials['client_email'] . $credentials['private_key']);
        $cached = wp_cache_get($tokenKey, CacheVersion::GROUP);
        if ($cached && isset($cached['token'], $cached['expires']) && $cached['expires'] > time()) {
            return $cached['token'];
        }

        $jwt = $this->createJWT($credentials);
        if (!$jwt) {
            return null;
        }

        $response = wp_remote_post(self::TOKEN_ENDPOINT, [
            'timeout' => 10,
            'body' => [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt
            ]
        ]);

        if (is_wp_error($response)) {
            $this->logger->logError('GA4: Token request failed', ['error' => $response->get_error_message()]);
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!isset($body['access_token'])) {
            $this->logger->logError('GA4: Invalid token response', [
                'response' => $body
            ]);
            return null;
        }

        // Cache token (usually valid for 1 hour, cache for 55 minutes)
        $expiresIn = $body['expires_in'] ?? 3600;
        wp_cache_set(
            $tokenKey,
            [
                'token' => $body['access_token'],
                'expires' => time() + $expiresIn - 300
            ],
            CacheVersion::GROUP,
            $expiresIn - 300
        );

        return $body['access_token'];
    }

    /**
     * Create JWT for Service Account authentication
     */
    private function createJWT(array $credentials): ?string
    {
        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT'
        ];

        $now = time();
        $payload = [
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
            'aud' => self::TOKEN_ENDPOINT,
            'iat' => $now,
            'exp' => $now + 3600
        ];

        $headerEncoded = $this->base64UrlEncode((string) wp_json_encode($header));
        $payloadEncoded = $this->base64UrlEncode((string) wp_json_encode($payload));
        $signatureInput = "{$headerEncoded}.{$payloadEncoded}";

        $privateKey = openssl_pkey_get_private($credentials['private_key']);
        if (!$privateKey) {
            $this->logger->logError('GA4: Invalid private key');
            return null;
        }

        $signature = '';
        $signResult = openssl_sign($signatureInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        if (!$signResult) {
            $this->logger->logError('GA4: Failed to sign JWT');
            return null;
        }

        return "{$signatureInput}." . $this->base64UrlEncode($signature);
    }

    /**
     * Run GA4 Data API report
     */
    private function runReport(string $propertyId, string $accessToken, string $period, int $limit): array
    {
        $startDate = $this->parseperiodToDate($period);

        $requestBody = [
            'dateRanges' => [
                ['startDate' => $startDate, 'endDate' => 'today']
            ],
            'dimensions' => [
                ['name' => 'pagePath']
            ],
            'metrics' => [
                ['name' => 'screenPageViews']
            ],
            'orderBys' => [
                [
                    'metric' => ['metricName' => 'screenPageViews'],
                    'desc' => true
                ]
            ],
            'limit' => $limit * 3, // Fetch more to account for filtering
            'dimensionFilter' => [
                'filter' => [
                    'fieldName' => 'pagePath',
                    'stringFilter' => [
                        'matchType' => 'BEGINS_WITH',
                        'value' => '/'
                    ]
                ]
            ]
        ];

        $response = wp_remote_post(
            self::GA4_API_BASE . $propertyId . ':runReport',
            [
                'timeout' => 10,
                'headers' => [
                    'Authorization' => "Bearer {$accessToken}",
                    'Content-Type' => 'application/json'
                ],
                'body' => wp_json_encode($requestBody)
            ]
        );

        if (is_wp_error($response)) {
            $this->logger->logError('GA4: Report request failed', [
                'error' => $response->get_error_message()
            ]);
            return [];
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($statusCode !== 200) {
            $errorMessage = $body['error']['message'] ?? 'Unknown error';
            $this->logger->logError('GA4: API error', [
                'status' => $statusCode,
                'error' => $errorMessage
            ]);
            return [];
        }

        // A 200 that is not a JSON object (a proxy's page): no report, as for a failed request.
        if (!is_array($body)) {
            $this->logger->logError('GA4: The report is not JSON', ['status' => $statusCode]);
            return [];
        }

        return $this->parseReportResponse($body);
    }

    /**
     * Parse GA4 API response into simplified array
     */
    private function parseReportResponse(array $response): array
    {
        $results = [];

        if (!isset($response['rows'])) {
            return $results;
        }

        foreach ($response['rows'] as $row) {
            $path = $row['dimensionValues'][0]['value'] ?? '';
            $pageviews = (int) ($row['metricValues'][0]['value'] ?? 0);

            // Skip empty paths, admin paths, and common non-content paths
            if (
                empty($path) ||
                $path === '/' ||
                strpos($path, '/wp-admin') === 0 ||
                strpos($path, '/wp-json') === 0 ||
                strpos($path, '/wp-login') === 0 ||
                strpos($path, '/wp-content') === 0 ||
                strpos($path, '/?') === 0
            ) {
                continue;
            }

            $results[] = [
                'path' => $path,
                'pageviews' => $pageviews
            ];
        }

        return $results;
    }

    /**
     * Convert period string to start date
     */
    private function parseperiodToDate(string $period): string
    {
        $days = match ($period) {
            '7d' => 7,
            '14d' => 14,
            '30d' => 30,
            '90d' => 90,
            default => 30
        };

        return gmdate('Y-m-d', strtotime("-{$days} days"));
    }

    /**
     * Base64 URL-safe encoding
     */
    private function base64UrlEncode(string $data): string
    {
        // base64url for the signed JWT that Google's token endpoint expects.
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '='); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    }
}
