<?php

namespace Kraftausdruck\InstagramFeed\Service;

use RuntimeException;
use GuzzleHttp\Client;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Config\Config;
use GuzzleHttp\Exception\GuzzleException;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use GuzzleHttp\Exception\RequestException;
use Kraftausdruck\InstagramFeed\Control\InstaAuthController;

class InstagramApiClient
{
    use Configurable;
    use Injectable;

    public const API_URL = 'https://graph.instagram.com/';
    public const AUTH_URL = 'https://www.instagram.com/oauth/authorize';
    public const TOKEN_URL = 'https://api.instagram.com/oauth/access_token';
    public const EXCHANGE_TOKEN_URL = 'https://graph.instagram.com/access_token';
    public const REFRESH_TOKEN_URL = 'https://graph.instagram.com/refresh_access_token';

    private static string $api_version = 'v20.0';

    private static string $user_fields = 'user_id, username, name, profile_picture_url, biography, website';

    private static string $media_fields = 'caption, id, media_type, media_url, permalink, thumbnail_url, comments_count, like_count, timestamp, username, children{id, media_type, media_url, permalink, thumbnail_url, timestamp, username}';

    private static float $timeout = 30.0;

    private static float $connect_timeout = 10.0;

    private ?string $appId = null;

    private ?string $appSecret = null;

    private ?string $redirectUri = null;

    private ?string $accessToken = null;

    private Client $httpClient;

    public function __construct(array|string|null $config = null, ?Client $httpClient = null)
    {
        if (is_array($config)) {
            $this->appId = $config['appId'] ?? null;
            $this->appSecret = $config['appSecret'] ?? null;
            $this->redirectUri = $config['redirectUri'] ?? null;
        } elseif (is_string($config)) {
            $this->accessToken = $config;
        }

        $this->httpClient = $httpClient ?? new Client([
            'timeout' => (float) $this->config()->get('timeout'),
            'connect_timeout' => (float) $this->config()->get('connect_timeout'),
        ]);
    }

    public static function fromConfig(): self
    {
        $instaCredentials = [];
        if (Config::inst()->exists(InstaAuthController::class, 'credentials')) {
            $instaCredentials = Config::inst()->get(InstaAuthController::class, 'credentials') ?: [];
        }

        $appId = Environment::getEnv('KRAFT_INSTAFEED_APP_ID') ?: ($instaCredentials['appId'] ?? '');
        $appSecret = Environment::getEnv('KRAFT_INSTAFEED_APP_SECRET') ?: ($instaCredentials['appSecret'] ?? '');
        $redirectUri = InstaAuthController::getAuthControllerRoute();

        return new self([
            'appId' => $appId,
            'appSecret' => $appSecret,
            'redirectUri' => $redirectUri,
        ]);
    }

    public function setAccessToken(string $token): self
    {
        $this->accessToken = $token;

        return $this;
    }

    public function getLoginUrl(array $scopes = ['instagram_business_basic'], string $state = ''): string
    {
        $params = [
            'client_id' => $this->appId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => implode(',', $scopes),
            'state' => $state,
        ];

        return self::AUTH_URL . '?' . http_build_query($params);
    }

    public function getOAuthToken(string $code): object
    {
        $response = $this->request('POST', self::TOKEN_URL, [
            'form_params' => [
                'client_id' => $this->appId,
                'client_secret' => $this->appSecret,
                'grant_type' => 'authorization_code',
                'redirect_uri' => $this->redirectUri,
                'code' => $code,
            ],
        ]);

        if (!isset($response->access_token)) {
            throw new RuntimeException('Error getting access token: ' . json_encode($response));
        }

        $this->setAccessToken((string) $response->access_token);

        return $response;
    }

    public function getLongLivedToken(): object
    {
        if (!$this->accessToken) {
            throw new RuntimeException('No access token set. Call getOAuthToken() first.');
        }

        $response = $this->request('GET', self::EXCHANGE_TOKEN_URL, [
            'query' => [
                'grant_type' => 'ig_exchange_token',
                'client_secret' => $this->appSecret,
                'access_token' => $this->accessToken,
            ],
        ]);

        if (!isset($response->access_token)) {
            throw new RuntimeException('Error getting long-lived token: ' . json_encode($response));
        }

        $this->setAccessToken((string) $response->access_token);

        return $response;
    }

    public function refreshLongLivedToken(?string $token = null): object
    {
        $tokenToRefresh = $token ?: $this->accessToken;
        if (!$tokenToRefresh) {
            throw new RuntimeException('No access token set.');
        }

        $response = $this->request('GET', self::REFRESH_TOKEN_URL, [
            'query' => [
                'grant_type' => 'ig_refresh_token',
                'access_token' => $tokenToRefresh,
            ],
        ]);

        if (!isset($response->access_token)) {
            throw new RuntimeException('Error refreshing long-lived token: ' . json_encode($response));
        }

        $this->setAccessToken((string) $response->access_token);

        return $response;
    }

    public function getUserProfile(): object
    {
        return $this->apiGet('me', [
            'fields' => (string) $this->config()->get('user_fields'),
        ]);
    }

    public function getUserMedia(string $userId = 'me', int $limit = 10, array $pagination = []): object
    {
        $params = [
            'fields' => (string) $this->config()->get('media_fields'),
        ];

        if ($limit > 0) {
            $params['limit'] = $limit;
        }

        foreach (['since', 'until', 'before', 'after'] as $key) {
            if (isset($pagination[$key])) {
                $params[$key] = $pagination[$key];
            }
        }

        return $this->apiGet($userId . '/media', $params);
    }

    /**
     * Fetch user media across API pages up to $limit (0 = all available),
     * including paginated carousel children.
     *
     * @return object[]
     */
    public function getUserMediaPaginated(string $userId = 'me', int $limit = 0): array
    {
        $items = [];
        $pageLimit = $limit > 0 ? min($limit, 100) : 100;
        $response = $this->getUserMedia($userId, $pageLimit);

        while (true) {
            if (!property_exists($response, 'data') || !is_array($response->data)) {
                throw new RuntimeException('Unexpected Instagram API response while fetching media');
            }

            foreach ($response->data as $item) {
                if (!is_object($item) || empty($item->id) || empty($item->media_type) || !is_string($item->media_type)) {
                    throw new RuntimeException('Incomplete Instagram media response: item without id or media_type');
                }

                if ($item->media_type === 'CAROUSEL_ALBUM') {
                    try {
                        $allChildren = $this->fetchAllCarouselChildren($item);
                        $item->children = (object) ['data' => $allChildren];
                    } catch (RuntimeException $e) {
                        $item->children_error = $e->getMessage();
                        unset($item->children);
                    }
                }

                $items[] = $item;
                if ($limit > 0 && count($items) >= $limit) {
                    return $items;
                }
            }

            $nextUrl = $this->extractNextPageUrl($response);
            if ($nextUrl === null) {
                break;
            }

            $response = $this->request('GET', $nextUrl);
        }

        return $items;
    }

    /**
     * @return object[]
     */
    private function fetchAllCarouselChildren(object $item): array
    {
        $children = [];
        if (property_exists($item, 'children') && is_object($item->children)) {
            $current = $item->children;
        } else {
            $current = $this->apiGet((string) $item->id . '/children', [
                'fields' => 'id, media_type, media_url, permalink, thumbnail_url, timestamp, username',
                'limit' => 100,
            ]);
        }

        while (true) {
            if (!property_exists($current, 'data') || !is_array($current->data)) {
                throw new RuntimeException('Incomplete Instagram carousel response: missing children data');
            }

            foreach ($current->data as $child) {
                if (!is_object($child) || empty($child->id)) {
                    throw new RuntimeException('Incomplete Instagram carousel response: child item missing id');
                }
                $children[] = $child;
            }

            $nextUrl = $this->extractNextPageUrl($current);
            if ($nextUrl === null) {
                break;
            }

            $current = $this->request('GET', $nextUrl);
        }

        return $children;
    }

    private function extractNextPageUrl(object $response): ?string
    {
        if (!property_exists($response, 'paging') || $response->paging === null) {
            return null;
        }

        if (!is_object($response->paging)) {
            throw new RuntimeException('Incomplete Instagram media inventory: invalid paging object');
        }

        if (!property_exists($response->paging, 'next') || $response->paging->next === null) {
            return null;
        }

        $next = $response->paging->next;
        if (!is_string($next) || trim($next) === '' || !filter_var($next, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Incomplete Instagram media inventory: invalid paging.next URL');
        }

        $scheme = strtolower((string) parse_url($next, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Incomplete Instagram media inventory: invalid paging.next scheme');
        }

        return $next;
    }

    /**
     * Download a remote media file to a local path without browser Referer/Origin headers.
     *
     * @return string|null Content-Type header of the downloaded resource
     */
    public function downloadFile(string $url, string $targetPath): ?string
    {
        try {
            $response = $this->httpClient->request('GET', $url, [
                'sink' => $targetPath,
                'headers' => [
                    'User-Agent' => '',
                ],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException($this->formatSafeGuzzleError('GET', $url, $e, 'Instagram media download'));
        }

        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException(sprintf(
                'Instagram media download failed: HTTP %d from %s',
                $response->getStatusCode(),
                $this->sanitizeUrl($url),
            ));
        }

        $contentType = $response->getHeaderLine('Content-Type');

        return $contentType !== '' ? $contentType : null;
    }

    private function apiGet(string $endpoint, array $query = []): object
    {
        if (!$this->accessToken) {
            throw new RuntimeException('No access token set.');
        }

        $version = trim((string) $this->config()->get('api_version'), '/');
        $url = self::API_URL . $version . '/' . ltrim($endpoint, '/');
        $query['access_token'] = $this->accessToken;

        return $this->request('GET', $url, ['query' => $query]);
    }

    private function request(string $method, string $url, array $options = []): object
    {
        try {
            $response = $this->httpClient->request($method, $url, $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException($this->formatSafeGuzzleError($method, $url, $e, 'Instagram API request'));
        }

        $body = (string) $response->getBody();
        $decoded = json_decode($body);

        if (!is_object($decoded)) {
            throw new RuntimeException(sprintf(
                'Invalid JSON response from %s %s',
                $method,
                $this->sanitizeUrl($url),
            ));
        }

        if (isset($decoded->error)) {
            $message = $decoded->error->message ?? 'Unknown API error';
            $code = isset($decoded->error->code) ? ' (code ' . $decoded->error->code . ')' : '';

            throw new RuntimeException(sprintf(
                'Instagram API error on %s %s: %s%s',
                $method,
                $this->sanitizeUrl($url),
                $message,
                $code,
            ));
        }

        return $decoded;
    }

    private function formatSafeGuzzleError(string $method, string $url, GuzzleException $e, string $context): string
    {
        $safeUrl = $this->sanitizeUrl($url);

        if ($e instanceof RequestException && $e->hasResponse()) {
            $response = $e->getResponse();
            $status = $response->getStatusCode();
            $apiMessage = '';

            $decoded = json_decode((string) $response->getBody());
            if (is_object($decoded) && isset($decoded->error->message)) {
                $apiMessage = ': ' . $decoded->error->message;
            }

            return sprintf('%s failed (%s %s -> HTTP %d%s)', $context, $method, $safeUrl, $status, $apiMessage);
        }

        return sprintf('%s failed (%s %s -> %s)', $context, $method, $safeUrl, $e->getCode() ?: 'connection error');
    }

    private function sanitizeUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return '[invalid-url]';
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = $parts['path'] ?? '';

        return $scheme . $host . $port . $path;
    }
}
