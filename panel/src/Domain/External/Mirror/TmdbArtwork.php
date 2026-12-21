<?php
declare(strict_types=1);

namespace XcVm\Domain\External\Mirror;

use XcVm\Core\Config\SettingsManager;

/**
 * Resolves artwork independently from upstream media metadata.
 *
 * Only title, year, TMDB IDs and season/episode numbers enter a request. Source
 * artwork is never read. Matching does not change a media name or its order.
 * The legacy TMDB wrapper exits from its constructor and uses HTTP, so this
 * worker adapter shares its settings while using bounded fixed-HTTPS requests.
 */
final class TmdbArtwork
{
    private const API = 'https://api.themoviedb.org/3';
    private const IMAGE = 'https://image.tmdb.org/t/p/';
    private const MAX_RESPONSE = 2 * 1024 * 1024;
    private const MAX_CACHE = 8 * 1024 * 1024;
    private const MAX_RESOLVED = 2048;
    private static int $lastHttpStart = 0;
    private ?\Closure $request;
    private string $key;
    private string $language;
    private array $cache = [];
    private array $cacheBytes = [];
    private int $cachedBytes = 0;
    private array $resolved = [];
    private ?string $blockedState = null;
    private ?int $retryAt = null;
    private ?string $failureCode = null;
    private mixed $httpHandle = null;

    public function deferredUntil(): ?int { return $this->retryAt; }
    public function authenticationFailed(): bool { return $this->failureCode === 'TMDB_AUTH'; }

    public function __destruct()
    {
        if ($this->httpHandle !== null) {
            $handle = $this->httpHandle; $this->httpHandle = null;
            curl_close($handle);
        }
    }

    /** $request receives a fixed API path and public parameters, never the key. */
    public function __construct(?callable $request = null, ?array $settings = null)
    {
        $settings ??= SettingsManager::getAll();
        $key = trim((string) ($settings['tmdb_api_key'] ?? ''));
        $this->key = strlen($key) <= 4096 && !preg_match('/[\x00-\x20\x7f]/', $key) ? $key : '';
        $language = (string) ($settings['tmdb_language'] ?? '');
        $this->language = preg_match('/^[a-z]{2,3}(?:-[a-z]{2})?$/iD', $language) ? $language : 'en-US';
        $this->request = $request === null ? null : \Closure::fromCallable($request);
    }

    /**
     * @return array{poster:string,backdrops:array,episode_still:string,tmdb_id:?int,episode_tmdb_id:?int,state:string}
     */
    public function resolve(string $kind, array $item, array $context = []): array
    {
        if ($this->retryAt !== null && $this->retryAt <= time()) {
            $this->retryAt = null; $this->blockedState = null; $this->failureCode = null; $this->resolved = [];
        }
        // Live channels deliberately have no logo, even with a configured key.
        if ($kind === 'live') return self::empty('not_found');
        if (!in_array($kind, ['movie', 'series', 'episode'], true)) return self::empty('not_found');
        if ($this->key === '') return self::empty('missing_key');
        $identity = [
            $kind, (string) ($item['name'] ?? $item['title'] ?? ''),
            $item['year'] ?? null, $item['tmdb_id'] ?? null,
            $item['season'] ?? null, $item['episode'] ?? null,
            $context['tmdb_id'] ?? null, $context['season'] ?? null, $context['episode'] ?? null,
            is_array($context['parent'] ?? null) ? [
                $context['parent']['name'] ?? $context['parent']['title'] ?? '',
                $context['parent']['year'] ?? null, $context['parent']['tmdb_id'] ?? null,
            ] : null,
        ];
        $cacheKey = hash('sha256', serialize($identity));
        if (isset($this->resolved[$cacheKey])) return $this->resolved[$cacheKey];
        if ($this->blockedState !== null) return self::empty($this->blockedState);
        try {
            $result = $kind === 'episode' ? $this->episode($item, $context) : $this->media($kind, $item);
        } catch (\Throwable $error) {
            // No remote URL, token, response body or exception message is exposed.
            $code = $error->getMessage();
            // Only rejected credentials are terminal. An unexpected response
            // must defer before Engine can publish an empty replacement image.
            $state = $code === 'TMDB_AUTH' ? 'error' : 'pending';
            $this->failureCode = $code === 'TMDB_AUTH' ? 'TMDB_AUTH' : null;
            if ($state === 'pending') $this->retryAt ??= time() + 30;
            $this->blockedState = $state;
            $result = self::empty($state);
        }
        if (count($this->resolved) >= self::MAX_RESOLVED) unset($this->resolved[array_key_first($this->resolved)]);
        return $this->resolved[$cacheKey] = $result;
    }

    private static function empty(string $state, ?int $id = null): array
    {
        return ['poster' => '', 'backdrops' => [], 'episode_still' => '', 'tmdb_id' => $id,
            'episode_tmdb_id' => null, 'state' => $state];
    }

    private function media(string $kind, array $item): array
    {
        [$query, $year] = self::title((string) ($item['name'] ?? $item['title'] ?? ''), $item['year'] ?? null);
        $id = self::id($item['tmdb_id'] ?? null);
        $type = $kind === 'movie' ? 'movie' : 'tv';
        $details = null;
        if ($id !== null) {
            $candidate = $this->call('/' . $type . '/' . $id);
            if (self::validMedia($candidate, $kind, $id) && ($query === '' || self::matches($candidate, $kind, $query, $year))) {
                $details = $candidate;
            }
        }
        if ($details === null) {
            if ($query === '') return self::empty('not_found');
            $parameters = ['query' => $query, 'include_adult' => 'false', 'page' => '1'];
            if ($year !== null) $parameters[$kind === 'movie' ? 'year' : 'first_air_date_year'] = (string) $year;
            $response = $this->call('/search/' . $type, $parameters);
            $matches = [];
            foreach (is_array($response['results'] ?? null) ? $response['results'] : [] as $row) {
                $candidateId = is_array($row) ? self::id($row['id'] ?? null) : null;
                if ($candidateId !== null && self::validMedia($row, $kind, $candidateId) && self::matches($row, $kind, $query, $year)) {
                    $matches[$candidateId] = $row;
                }
            }
            if (count($matches) > 1) return self::empty('ambiguous');
            if ($matches === []) return self::empty('not_found');
            $id = (int) array_key_first($matches);
            $details = $this->call('/' . $type . '/' . $id);
            if (!self::validMedia($details, $kind, $id) || !self::matches($details, $kind, $query, $year)) {
                return self::empty('not_found');
            }
        }
        $result = self::empty('matched', self::id($details['id']));
        $result['poster'] = self::image($details['poster_path'] ?? null, 'w500');
        $backdrop = self::image($details['backdrop_path'] ?? null, 'w1280');
        if ($backdrop !== '') $result['backdrops'][] = $backdrop;
        return $result;
    }

    private function episode(array $item, array $context): array
    {
        $season = self::number($context['season'] ?? $item['season'] ?? null, 0, 1000);
        $episode = self::number($context['episode'] ?? $item['episode'] ?? null, 1, 10000);
        if ($season === null || $episode === null) return self::empty('not_found');
        $parent = $context['parent'] ?? null;
        if (is_array($parent) && $parent !== []) {
            // A previously resolved local parent avoids searching it again on
            // every worker chunk, while its title/year still verify the ID.
            if (($knownId = self::id($context['tmdb_id'] ?? null)) !== null) $parent['tmdb_id'] = $knownId;
            $show = $this->resolve('series', $parent);
            if ($show['state'] !== 'matched' || $show['tmdb_id'] === null) return self::empty($show['state']);
            $id = $show['tmdb_id'];
        } else {
            $id = self::id($context['tmdb_id'] ?? null);
            if ($id === null || !self::validMedia($this->call('/tv/' . $id), 'series', $id)) return self::empty('not_found');
        }
        // One season request is shared by all of its episodes in the worker chunk.
        $details = $this->call('/tv/' . $id . '/season/' . $season);
        if (!is_array($details) || self::number($details['season_number'] ?? null, 0, 1000) !== $season) {
            return self::empty('not_found', $id);
        }
        foreach (is_array($details['episodes'] ?? null) ? $details['episodes'] : [] as $row) {
            if (!is_array($row) || self::number($row['episode_number'] ?? null, 1, 10000) !== $episode) continue;
            if (isset($row['season_number']) && self::number($row['season_number'], 0, 1000) !== $season) continue;
            $result = self::empty('matched', $id);
            $result['episode_tmdb_id'] = self::id($row['id'] ?? null);
            $result['episode_still'] = self::image($row['still_path'] ?? null, 'w780');
            return $result;
        }
        return self::empty('not_found', $id);
    }

    private static function validMedia(?array $row, string $kind, int $id): bool
    {
        if ($row === null || self::id($row['id'] ?? null) !== $id) return false;
        $expected = $kind === 'movie' ? 'movie' : 'tv';
        if (isset($row['media_type']) && $row['media_type'] !== $expected) return false;
        $keys = $kind === 'movie' ? ['title', 'original_title'] : ['name', 'original_name'];
        foreach ($keys as $key) if (is_string($row[$key] ?? null) && trim($row[$key]) !== '') return true;
        return false;
    }

    private static function matches(array $row, string $kind, string $query, ?int $year): bool
    {
        if ($year !== null) {
            $date = $row[$kind === 'movie' ? 'release_date' : 'first_air_date'] ?? '';
            if (!is_string($date) || self::year(substr($date, 0, 4)) !== $year) return false;
        }
        $wanted = self::normalized($query);
        foreach ($kind === 'movie' ? ['title', 'original_title'] : ['name', 'original_name'] as $key) {
            if (is_string($row[$key] ?? null) && self::normalized($row[$key]) === $wanted) return true;
        }
        return false;
    }

    /** A small allowlist removes common source labels without guessing a title. */
    private static function title(string $name, mixed $givenYear): array
    {
        if (strlen($name) > 2048 || !preg_match('//u', $name)) return ['', null];
        $name = trim(strip_tags($name));
        $languages = 'AR|ARA|EN|ENG|FR|FRA|ES|SPA|DE|GER|IT|ITA|PT|POR|TR|TUR|RU|RUS|NL|DUT|HI|HIN|UR|URD|FA|PER|ZH|CH|KOR|KR|JP|JA';
        $quality = '2160p|1080p|720p|480p|4K|UHD|FHD|HD|SD|HEVC|H[. ]?26[45]|WEB[ ._-]?DL|BLU[ ._-]?RAY|HDR';
        for ($i = 0; $i < 4; $i++) {
            $previous = $name;
            $name = preg_replace('~^\s*(?:\[(?:' . $languages . '|' . $quality . ')\]|(?:' . $languages . '|' . $quality . ')\s*[:|])\s*~iu', '', $name) ?? $name;
            $name = preg_replace('~[\s._-]*(?:\[(?:' . $quality . ')\]|\((?:' . $quality . ')\)|\b(?:' . $quality . '))\s*$~iu', '', $name) ?? $name;
            if ($previous === $name) break;
        }
        $year = self::year($givenYear);
        if (preg_match('~(?:[\s._-]+[\[(]?((?:18|19|20)\d{2})[\])]?)$~u', $name, $match)) {
            $parsed = self::year($match[1]);
            if ($parsed !== null) {
                $year ??= $parsed;
                $name = substr($name, 0, -strlen($match[0]));
            }
        }
        return [trim(str_replace(['.', '_'], ' ', $name)), $year];
    }

    private static function normalized(string $value): string
    {
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $value) ?? $value;
        $value = strtr($value, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي']);
        if (function_exists('iconv')) {
            $value = preg_replace_callback('/\p{Latin}+/u', static function (array $match): string {
                return iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $match[0]) ?: $match[0];
            }, $value) ?? $value;
        }
        $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? '');
    }

    private static function id(mixed $value): ?int
    {
        return self::number($value, 1, 2147483647);
    }

    private static function number(mixed $value, int $minimum, int $maximum): ?int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d{1,10}$/D', $value))) return null;
        $value = (int) $value;
        return $value >= $minimum && $value <= $maximum ? $value : null;
    }

    private static function year(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^((?:18|19|20)\d{2})(?:$|[-\/])/', $value, $match)) $value = $match[1];
        return self::number($value, 1870, (int) date('Y') + 2);
    }

    private static function image(mixed $path, string $size): string
    {
        // Only relative TMDB file names are accepted; no arbitrary host, query,
        // credentials, traversal, SVG or source-provided URL can enter artwork.
        return is_string($path) && preg_match('~^/[A-Za-z0-9_-]{1,180}\.(?:jpg|jpeg|png|webp)$~D', $path)
            ? self::IMAGE . $size . $path : '';
    }

    private function call(string $path, array $parameters = []): ?array
    {
        if (!preg_match('~^/(?:search/(?:movie|tv)|movie/[1-9]\d*|tv/[1-9]\d*(?:/season/\d+)?)$~D', $path)) {
            throw new \RuntimeException('TMDB_REQUEST_FAILED');
        }
        $parameters['language'] = $this->language;
        ksort($parameters);
        $cacheKey = $path . '?' . http_build_query($parameters);
        if (array_key_exists($cacheKey, $this->cache)) return $this->cache[$cacheKey];
        $response = $this->request !== null ? ($this->request)($path, $parameters) : $this->http($path, $parameters);
        if ($response !== null && !is_array($response)) throw new \RuntimeException('TMDB_INVALID_RESPONSE');
        $bytes = strlen(serialize($response));
        while ($this->cache !== [] && $this->cachedBytes + $bytes > self::MAX_CACHE) {
            $oldest = array_key_first($this->cache);
            $this->cachedBytes -= $this->cacheBytes[$oldest];
            unset($this->cache[$oldest], $this->cacheBytes[$oldest]);
        }
        if ($bytes <= self::MAX_CACHE) {
            $this->cache[$cacheKey] = $response;
            $this->cacheBytes[$cacheKey] = $bytes;
            $this->cachedBytes += $bytes;
        }
        return $response;
    }

    private function http(string $path, array $parameters): ?array
    {
        if (!function_exists('curl_init')) throw new \RuntimeException('TMDB_UNAVAILABLE');
        $headers = ['Accept: application/json'];
        if (str_contains($this->key, '.')) $headers[] = 'Authorization: Bearer ' . $this->key;
        else $parameters['api_key'] = $this->key;
        if ($this->httpHandle === null) {
            $handle = curl_init();
            if ($handle === false) throw new \RuntimeException('TMDB_UNAVAILABLE');
            $this->httpHandle = $handle;
        }
        $handle = $this->httpHandle;
        $body = ''; $retryAfter = '';
        try {
            if (!curl_setopt_array($handle, [
                CURLOPT_URL => self::API . $path . '?' . http_build_query($parameters),
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT_MS => 1000, CURLOPT_TIMEOUT_MS => 3000,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_MAXCONNECTS => 1,
                CURLOPT_USERAGENT => 'CatalogMirror/1.0', CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                    if (stripos($line, 'Retry-After:') === 0) $retryAfter = strlen($line) <= 160 ? trim(substr($line, 12)) : '';
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE) return 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ])) throw new \RuntimeException('TMDB_REQUEST_FAILED');
            // Only actual HTTP starts are paced. Injected fixture callbacks and
            // cache hits make no request and do not wait for this process limiter.
            while (($wait = self::$lastHttpStart + 100000000 - hrtime(true)) > 0) usleep((int) ceil($wait / 1000));
            self::$lastHttpStart = hrtime(true);
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            // PHP can retain callback zvals after curl_reset. Release the
            // request-capturing callbacks, then reset options without discarding
            // this resolver's bounded connection cache.
            try {
                if (!curl_setopt_array($handle, [CURLOPT_HEADERFUNCTION => null, CURLOPT_WRITEFUNCTION => null])) {
                    throw new \RuntimeException('TMDB_REQUEST_FAILED');
                }
            } finally {
                curl_reset($handle);
            }
        }
        if ($status === 429) { $this->retryAt = self::retryAfter($retryAfter, time()); throw new \RuntimeException('TMDB_RATE_LIMIT'); }
        if ($status === 401 || $status === 403) throw new \RuntimeException('TMDB_AUTH');
        if ($ok === false || $status >= 500 || $status === 0) throw new \RuntimeException('TMDB_UNAVAILABLE');
        if ($status === 404) return null;
        if ($status !== 200) throw new \RuntimeException('TMDB_REQUEST_FAILED');
        try { $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new \RuntimeException('TMDB_INVALID_RESPONSE'); }
        if (!is_array($data) || ($data['success'] ?? true) === false) throw new \RuntimeException('TMDB_INVALID_RESPONSE');
        return $data;
    }

    private static function retryAfter(string $value, int $now): int
    {
        $value = trim($value); $seconds = 30;
        if (strlen($value) <= 128 && preg_match('/^[0-9]{1,10}$/D', $value)) $seconds = (int) $value;
        elseif (strlen($value) <= 128 && preg_match('/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*[, ]/i', $value)) {
            $date = strtotime($value); if ($date !== false) $seconds = $date - $now;
        }
        return $now + max(1, min(3600, $seconds));
    }
}
