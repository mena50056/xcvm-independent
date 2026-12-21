<?php
declare(strict_types=1);

// Exercise the production cURL configuration without making external requests.
namespace XcVm\Domain\External\Mirror {
    final class ArtworkHttpFixture {
        public static array $requests = [];
        public static array $payload = [];
        public static int $status = 200;
        public static ?string $body = null;
        public static array $headers = [];
        public static array $starts = [];
    }
    function curl_init(string $url): object { return (object) ['url' => $url, 'options' => []]; }
    function curl_setopt_array(object $handle, array $options): bool { $handle->options = $options; return true; }
    function curl_exec(object $handle): bool {
        ArtworkHttpFixture::$starts[] = hrtime(true);
        ArtworkHttpFixture::$requests[] = $handle;
        foreach (ArtworkHttpFixture::$headers as $line) ($handle->options[CURLOPT_HEADERFUNCTION])($handle, $line);
        $body = ArtworkHttpFixture::$body ?? json_encode(ArtworkHttpFixture::$payload, JSON_THROW_ON_ERROR);
        return ($handle->options[CURLOPT_WRITEFUNCTION])($handle, $body) === strlen($body);
    }
    function curl_getinfo(object $handle, int $option): int { return ArtworkHttpFixture::$status; }
    function curl_close(object $handle): void {}
}

namespace {
    require dirname(__DIR__) . '/panel/src/Domain/External/Mirror/TmdbArtwork.php';
    use XcVm\Domain\External\Mirror\TmdbArtwork;
    use XcVm\Domain\External\Mirror\ArtworkHttpFixture;
    $checks = 0;
    function check(bool $value, string $message): void {
        global $checks;
        if (!$value) throw new \RuntimeException($message);
        $checks++;
        echo 'PASS ' . $message . PHP_EOL;
    }
    $settings = ['tmdb_api_key' => 'PRIVATE_TEST_KEY', 'tmdb_language' => 'ar-EG'];
    $movie = ['id' => 12, 'title' => 'The Matrix', 'original_title' => 'The Matrix', 'release_date' => '1999-03-31',
        'poster_path' => '/matrixPoster.jpg', 'backdrop_path' => '/matrixBackdrop.webp'];
    $show = ['id' => 31, 'name' => 'Example Show', 'original_name' => 'Example Show', 'first_air_date' => '2021-01-01',
        'poster_path' => '/show.png', 'backdrop_path' => '/showBackdrop.jpg'];
    $season = ['id' => 80, 'season_number' => 1, 'episodes' => [
        ['id' => 81, 'episode_number' => 1, 'season_number' => 1, 'still_path' => '/episodeOne.jpg'],
        ['id' => 82, 'episode_number' => 2, 'season_number' => 1, 'still_path' => '/episodeTwo.jpg'],
    ]];

    $calls = [];
    $fixtures = ['/movie/12' => $movie, '/search/movie' => ['results' => [$movie]],
        '/tv/31' => $show, '/search/tv' => ['results' => [$show]], '/tv/31/season/1' => $season];
    $request = static function (string $path, array $query) use (&$calls, &$fixtures): ?array {
        $calls[] = [$path, $query];
        if (!array_key_exists($path, $fixtures)) throw new \RuntimeException('Unexpected fixture request');
        return $fixtures[$path];
    };
    $noKey = new TmdbArtwork($request, []);
    $blank = $noKey->resolve('movie', ['name' => 'The Matrix', 'stream_icon' => 'https://source.invalid/private-poster.jpg']);
    check($blank['state'] === 'missing_key' && $blank['poster'] === '' && $calls === [], 'Missing TMDB key leaves art blank without requesting or copying source images');
    $art = new TmdbArtwork($request, $settings);
    $live = $art->resolve('live', ['name' => 'News', 'tmdb_id' => 12, 'stream_icon' => 'https://source.invalid/news.png']);
    check($live['poster'] === '' && $live['episode_still'] === '' && $calls === [], 'Live channels never request any logo or TMDB data');

    $source = ['id' => 99, 'name' => '[AR] The.Matrix.(1999) [1080p]', 'year' => 1999, 'tmdb_id' => 12,
        'stream_icon' => 'https://source.invalid/logo.png', 'movie_image' => 'file:///tmp/private', 'cover' => '//evil.invalid/image.jpg', 'order' => 7];
    $before = $source;
    $result = $art->resolve('movie', $source);
    check($result['state'] === 'matched' && $result['tmdb_id'] === 12, 'Typed TMDB ID is verified against normalized title and release year');
    check($result['poster'] === 'https://image.tmdb.org/t/p/w500/matrixPoster.jpg' && $result['backdrops'] === ['https://image.tmdb.org/t/p/w1280/matrixBackdrop.webp'], 'Only TMDB detail artwork becomes canonical image URLs');
    check($source === $before, 'Artwork enrichment never changes the source name, metadata or ordering');
    check(count($calls) === 1 && $calls[0][0] === '/movie/12' && $calls[0][1] === ['language' => 'ar-EG'], 'Verified ID uses one request and injected requests never receive the API key');
    $art->resolve('movie', $source);
    check(count($calls) === 1, 'Repeated media shares its resolved artwork within a worker chunk');

    $fixtures['/movie/44'] = ['id' => 44, 'title' => 'Another Movie', 'release_date' => '1999-01-01'];
    $calls = [];
    $wrongId = (new TmdbArtwork($request, $settings))->resolve('movie', ['name' => 'The Matrix', 'year' => 1999, 'tmdb_id' => 44]);
    check($wrongId['tmdb_id'] === 12 && array_column($calls, 0) === ['/movie/44', '/search/movie', '/movie/12'], 'A mismatched upstream TMDB ID is rejected before exact title search');
    check(($calls[1][1]['year'] ?? null) === '1999' && $calls[1][1]['include_adult'] === 'false', 'Movie search retains the source year and excludes adult results');

    $fixtures['/search/movie'] = ['results' => [$movie, array_replace($movie, ['id' => 13])]];
    $calls = [];
    $ambiguous = (new TmdbArtwork($request, $settings))->resolve('movie', ['name' => 'The Matrix', 'year' => 1999]);
    check($ambiguous['state'] === 'ambiguous' && $ambiguous['poster'] === '' && count($calls) === 1, 'Ambiguous exact matches leave artwork blank rather than choosing the first result');
    $fixtures['/search/movie'] = ['results' => [array_replace($movie, ['title' => 'The Matrix Resurrections', 'original_title' => 'The Matrix Resurrections'])]];
    $noMatch = (new TmdbArtwork($request, $settings))->resolve('movie', ['name' => 'The Matrix']);
    check($noMatch['state'] === 'not_found' && $noMatch['poster'] === '', 'Fuzzy or unrelated search results never borrow artwork');
    $fixtures['/search/movie'] = ['results' => [array_replace($movie, ['release_date' => '2000-01-01'])]];
    check((new TmdbArtwork($request, $settings))->resolve('movie', ['name' => 'The Matrix', 'year' => 1999])['state'] === 'not_found', 'A wrong-year remake is not used for a known source year');
    $fixtures['/search/movie'] = ['results' => [$movie, $movie]];
    check((new TmdbArtwork($request, $settings))->resolve('movie', ['name' => 'The Matrix'])['tmdb_id'] === 12, 'Duplicate rows with the same TMDB ID do not create false ambiguity');

    foreach (['https://evil.invalid/p.jpg', 'https://image.tmdb.org/t/p/w500/p.jpg', '//evil.invalid/p.jpg', '/../private.jpg', '/p.jpg?secret=1', '/p.svg'] as $path) {
        $fixtures['/movie/12'] = array_replace($movie, ['poster_path' => $path, 'backdrop_path' => $path]);
        $invalid = (new TmdbArtwork($request, $settings))->resolve('movie', ['name' => 'The Matrix', 'tmdb_id' => 12]);
        check($invalid['poster'] === '' && $invalid['backdrops'] === [], 'Image file paths reject arbitrary URLs, traversal, queries and active formats');
    }
    $fixtures['/movie/12'] = $movie;

    $calls = [];
    $seriesArt = new TmdbArtwork($request, $settings);
    $parent = ['id' => 600, 'name' => 'Example Show', 'year' => 2021, 'tmdb_id' => 31, 'cover' => 'https://source.invalid/series.jpg'];
    $series = $seriesArt->resolve('series', $parent);
    $episode1 = $seriesArt->resolve('episode', ['id' => 601, 'name' => 'Custom source title one', 'season' => 1, 'episode' => 1, 'cover' => 'https://source.invalid/e1.jpg'], ['parent' => $parent, 'tmdb_id' => 31]);
    $episode2 = $seriesArt->resolve('episode', ['id' => 602, 'name' => 'Custom source title two', 'season' => 1, 'episode' => 2], ['parent' => $parent, 'tmdb_id' => 31]);
    check($series['poster'] === 'https://image.tmdb.org/t/p/w500/show.png', 'Series cover comes from its typed TMDB show details');
    check($episode1['episode_still'] === 'https://image.tmdb.org/t/p/w780/episodeOne.jpg' && $episode2['episode_still'] === 'https://image.tmdb.org/t/p/w780/episodeTwo.jpg', 'Episodes use the matching TMDB season and episode still');
    check($episode1['tmdb_id'] === 31 && $episode1['episode_tmdb_id'] === 81, 'Episode artwork identifies the verified parent and actual TMDB episode separately');
    check(array_column($calls, 0) === ['/tv/31', '/tv/31/season/1'], 'All episodes in a season share one season request and reuse parent matching');
    $badEpisode = $seriesArt->resolve('episode', ['season' => '1/../2', 'episode' => 1], ['parent' => $parent]);
    check($badEpisode['state'] === 'not_found' && count($calls) === 2, 'Invalid episode numbers cannot enter an API path');
    $missingEpisode = $seriesArt->resolve('episode', ['season' => 1, 'episode' => 99], ['parent' => $parent]);
    check($missingEpisode['state'] === 'not_found' && $missingEpisode['episode_still'] === '', 'A missing episode never falls back to source art or another still');
    $fixtures['/tv/31'] = $movie;
    check((new TmdbArtwork($request, $settings))->resolve('episode', ['season' => 1, 'episode' => 1], ['tmdb_id' => 31])['state'] === 'not_found', 'Episode context IDs must resolve to an actual TV show');
    $fixtures['/tv/31'] = $show;

    foreach (['TMDB_AUTH' => 'error', 'TMDB_RATE_LIMIT' => 'pending', 'TMDB_INVALID_RESPONSE' => 'pending',
        'TMDB_REQUEST_FAILED' => 'pending', 'upstream failure containing PRIVATE_TEST_KEY' => 'pending'] as $failure => $state) {
        $requests = 0;
        $broken = new TmdbArtwork(static function () use (&$requests, $failure): ?array { $requests++; throw new \RuntimeException($failure); }, $settings);
        $first = $broken->resolve('movie', ['name' => 'The Matrix']);
        $next = $broken->resolve('movie', ['name' => 'Another Title']);
        check($first['state'] === $state && $next['state'] === $state && $requests === 1, 'Auth, rate limits and outages pause artwork requests without blocking catalog import');
        check(!str_contains(json_encode([$first, $next]), 'PRIVATE_TEST_KEY'), 'Artwork errors never expose API keys or raw transport exceptions');
        check($failure === 'TMDB_AUTH' ? $broken->authenticationFailed() && $broken->deferredUntil() === null : $broken->deferredUntil() >= time() + 29,
            'Authentication is explicit while transient failures expose a bounded retry time');
    }

    $retryParser = new ReflectionMethod(TmdbArtwork::class, 'retryAfter');$now = 1700000000;
    foreach (['120' => 120, '0' => 1, '9999999999' => 3600, '-1' => 30, 'invalid' => 30, str_repeat('9', 129) => 30,
        gmdate('D, d M Y H:i:s \G\M\T', $now + 600) => 600, gmdate('D, d M Y H:i:s \G\M\T', $now - 30) => 1] as $header => $delay) {
        check($retryParser->invoke(null, (string) $header, $now) === $now + $delay, 'Retry-After seconds and dates have safe minimum, fallback and one-hour bounds');
    }
    $cached = new TmdbArtwork(static fn(): array => ['results' => []], $settings);
    for ($index = 0; $index < 2055; $index++) $cached->resolve('movie', ['name' => 'Missing fixture ' . $index]);
    check(count((new ReflectionProperty(TmdbArtwork::class, 'resolved'))->getValue($cached)) === 2048,
        'Process-reused resolved artwork cache stays bounded across thousands of titles');

    $fixtures['/search/movie'] = ['results' => [['id' => 19, 'title' => '1917', 'release_date' => '2019-12-25']]];
    $fixtures['/movie/19'] = ['id' => 19, 'title' => '1917', 'release_date' => '2019-12-25', 'poster_path' => '/numeric.jpg'];
    $calls = [];
    check((new TmdbArtwork($request, $settings))->resolve('movie', ['name' => '1917', 'year' => 2019])['tmdb_id'] === 19 && $calls[0][1]['query'] === '1917', 'A numeric movie name remains a title and is not guessed as a TMDB ID');

    if (function_exists('curl_init')) {
        ArtworkHttpFixture::$payload = $movie;
        ArtworkHttpFixture::$requests = [];
        $network = (new TmdbArtwork(null, $settings))->resolve('movie', ['name' => 'The Matrix', 'tmdb_id' => 12]);
        $sent = ArtworkHttpFixture::$requests[0];
        check($network['state'] === 'matched' && parse_url($sent->url, PHP_URL_SCHEME) === 'https' && parse_url($sent->url, PHP_URL_HOST) === 'api.themoviedb.org', 'Production transport only requests the fixed official TMDB HTTPS API');
        check($sent->options[CURLOPT_FOLLOWLOCATION] === false && $sent->options[CURLOPT_SSL_VERIFYPEER] === true && $sent->options[CURLOPT_SSL_VERIFYHOST] === 2, 'Production transport verifies TLS and never forwards credentials through redirects');
        check($sent->options[CURLOPT_CONNECTTIMEOUT_MS] === 1000 && $sent->options[CURLOPT_TIMEOUT_MS] === 3000, 'Artwork network calls have worker-safe connection and total deadlines');
        ArtworkHttpFixture::$body = str_repeat('x', 2 * 1024 * 1024 + 1);
        check((new TmdbArtwork(null, $settings))->resolve('movie', ['name' => 'The Matrix', 'tmdb_id' => 12])['state'] === 'pending', 'Oversized API bodies are stopped before parsing or retaining image data');
        ArtworkHttpFixture::$body = null;
        ArtworkHttpFixture::$requests = [];
        (new TmdbArtwork(null, ['tmdb_api_key' => 'HEADER.TEST.TOKEN']))->resolve('movie', ['name' => 'The Matrix', 'tmdb_id' => 12]);
        $sent = ArtworkHttpFixture::$requests[0];
        check(!str_contains($sent->url, 'HEADER.TEST.TOKEN') && in_array('Authorization: Bearer HEADER.TEST.TOKEN', $sent->options[CURLOPT_HTTPHEADER], true), 'Read access tokens use an authorization header rather than the query');
        ArtworkHttpFixture::$status = 429;ArtworkHttpFixture::$headers = ["Retry-After: 120\r\n"];
        $limited = new TmdbArtwork(null, $settings);$limited->resolve('movie', ['name' => 'The Matrix', 'tmdb_id' => 12]);
        check($limited->deferredUntil() >= time() + 119 && $limited->deferredUntil() <= time() + 120, 'Actual transport parses Retry-After from a429 response');
        ArtworkHttpFixture::$status = 503;ArtworkHttpFixture::$headers = [];
        $unavailable = new TmdbArtwork(null, $settings);$unavailable->resolve('movie', ['name' => 'The Matrix', 'tmdb_id' => 12]);
        check($unavailable->deferredUntil() >= time() + 29 && $unavailable->deferredUntil() <= time() + 30, 'A transient server outage uses a30-second retry without exposing response content');
        foreach ([200,400] as $unexpectedStatus) {
            ArtworkHttpFixture::$status = $unexpectedStatus;
            ArtworkHttpFixture::$body = $unexpectedStatus === 200 ? '{malformed response' : null;
            ArtworkHttpFixture::$requests = [];
            $unexpected = new TmdbArtwork(null, $settings);
            $first = $unexpected->resolve('movie', ['name' => 'The Matrix', 'tmdb_id' => 12]);
            $next = $unexpected->resolve('movie', ['name' => 'Another Title']);
            check($first['state'] === 'pending' && $next['state'] === 'pending' && count(ArtworkHttpFixture::$requests) === 1
                && !$unexpected->authenticationFailed() && $unexpected->deferredUntil() >= time() + 29,
                'Malformed200 and unexpected400 responses defer the same row without poisoning later artwork as terminal errors');
        }
        ArtworkHttpFixture::$body = null;
        ArtworkHttpFixture::$status = 200;ArtworkHttpFixture::$starts = [];
        for ($index = 0; $index < 3; $index++) (new TmdbArtwork(null, $settings))->resolve('movie', ['name' => 'The Matrix', 'tmdb_id' => 12]);
        $starts = ArtworkHttpFixture::$starts;
        check(count($starts) === 3 && $starts[1] - $starts[0] >= 99000000 && $starts[2] - $starts[1] >= 99000000,
            'Actual HTTP starts across resolver instances are paced at no more than ten per second');
        $fastStart = hrtime(true);
        for ($index = 0; $index < 20; $index++) (new TmdbArtwork(static fn(): array => ['results' => []], $settings))->resolve('movie', ['name' => 'Injected ' . $index]);
        check(hrtime(true) - $fastStart < 1000000000, 'Injected unit request callbacks remain unthrottled');
    }
    echo 'Artwork policy assertions: ' . $checks . PHP_EOL;
}
