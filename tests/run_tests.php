<?php

declare(strict_types=1);

// Zero-dependency standalone test runner for azuracast-albumart-itunes-deezer.
// Stubs the minimal AzuraCast 0.24.x / PSR / Guzzle contracts so CI runs without vendor/.

namespace Psr\Log {
    if (!interface_exists(LoggerInterface::class)) {
        interface LoggerInterface
        {
            public function warning(string|\Stringable $message, array $context = []): void;
        }
    }

    if (!trait_exists(LoggerAwareTrait::class)) {
        trait LoggerAwareTrait
        {
            protected ?LoggerInterface $logger = null;

            public function setLogger(LoggerInterface $logger): void
            {
                $this->logger = $logger;
            }
        }
    }
}

namespace Psr\Container {
    if (!interface_exists(ContainerInterface::class)) {
        interface ContainerInterface
        {
            public function get(string $id): mixed;
            public function has(string $id): bool;
        }
    }
}

namespace GuzzleHttp {
    final class MockResponse
    {
        public function __construct(
            private readonly int $statusCode,
            private readonly string $body,
        ) {
        }

        public function getStatusCode(): int
        {
            return $this->statusCode;
        }

        public function getBody(): string
        {
            return $this->body;
        }
    }

    class Client
    {
        /** @var list<array{url: string, options: array<string, mixed>}> */
        public array $requests = [];

        /** @var list<MockResponse|\Throwable> */
        private array $queue = [];

        public function enqueue(MockResponse|\Throwable ...$items): void
        {
            foreach ($items as $item) {
                $this->queue[] = $item;
            }
        }

        /**
         * @param array<string, mixed> $options
         */
        public function get(string $uri, array $options = []): MockResponse
        {
            $this->requests[] = [
                'url' => $uri,
                'options' => $options,
            ];

            if ($this->queue === []) {
                throw new \RuntimeException('Mock GuzzleHttp\Client queue is empty for: ' . $uri);
            }

            $next = array_shift($this->queue);
            if ($next instanceof \Throwable) {
                throw $next;
            }

            return $next;
        }
    }
}

namespace App\Entity\Interfaces {
    interface SongInterface
    {
    }
}

namespace App\Event\Media {
    use App\Entity\Interfaces\SongInterface;

    class GetAlbumArt
    {
        private ?string $albumArt = null;
        private bool $propagationStopped = false;

        public function __construct(
            private readonly SongInterface $song,
        ) {
        }

        public function getSong(): SongInterface
        {
            return $this->song;
        }

        public function getAlbumArt(): ?string
        {
            return $this->albumArt;
        }

        public function setAlbumArt(?string $albumArt): void
        {
            $this->albumArt = $albumArt;
            if ($albumArt !== null) {
                $this->propagationStopped = true;
            }
        }

        public function isPropagationStopped(): bool
        {
            return $this->propagationStopped;
        }
    }
}

namespace App {
    interface CallableEventDispatcherInterface
    {
        public function addCallableListener(
            string $eventName,
            string $className,
            ?string $method = '__invoke',
            int $priority = 0
        ): void;
    }
}

namespace App\Media\AlbumArtHandler {
    use App\Entity\Interfaces\SongInterface;
    use App\Event\Media\GetAlbumArt;
    use Psr\Log\LoggerAwareTrait;

    abstract class AbstractAlbumArtHandler
    {
        use LoggerAwareTrait;

        public function __invoke(GetAlbumArt $event): void
        {
            if (!$this->isSupported()) {
                return;
            }

            try {
                $albumArt = $this->getAlbumArt($event->getSong());
            } catch (\Throwable $e) {
                if (str_contains(strtolower($e->getMessage()), 'rate limit')) {
                    return;
                }
                throw new \RuntimeException($e->getMessage(), 0, $e);
            }

            if ($albumArt !== null) {
                $event->setAlbumArt($albumArt);
            }
        }

        abstract protected function getAlbumArt(SongInterface $song): ?string;

        abstract protected function getServiceName(): string;

        public function isSupported(): bool
        {
            return true;
        }
    }
}

namespace {
    use App\CallableEventDispatcherInterface;
    use App\Entity\Interfaces\SongInterface;
    use App\Event\Media\GetAlbumArt;
    use GuzzleHttp\Client;
    use GuzzleHttp\MockResponse;
    use Plugin\AlbumartItunesDeezer\Config;
    use Plugin\AlbumartItunesDeezer\DeezerAlbumArtHandler;
    use Plugin\AlbumartItunesDeezer\ItunesAlbumArtHandler;
    use Plugin\AlbumartItunesDeezer\TrackMatcher;
    use Psr\Container\ContainerInterface;
    use Psr\Log\LoggerInterface;

    final class TestSong implements SongInterface
    {
        public function __construct(
            public string $song_id = 'test-id',
            public string $text = '',
            public string $artist = '',
            public string $title = '',
            public string $album = '',
        ) {
        }
    }

    final class TestLogger implements LoggerInterface
    {
        /** @var list<string> */
        public array $warnings = [];

        public function warning(string|\Stringable $message, array $context = []): void
        {
            $this->warnings[] = (string) $message;
        }
    }

    final class TestContainer implements ContainerInterface
    {
        /** @var array<string, mixed> */
        private array $resolved = [];

        /**
         * @param array<string, callable|object> $definitions
         */
        public function __construct(private readonly array $definitions)
        {
        }

        public function get(string $id): mixed
        {
            if (array_key_exists($id, $this->resolved)) {
                return $this->resolved[$id];
            }

            if (!$this->has($id)) {
                throw new \RuntimeException("Service not found: {$id}");
            }

            $def = $this->definitions[$id];
            $this->resolved[$id] = is_callable($def) ? $def($this) : $def;
            return $this->resolved[$id];
        }

        public function has(string $id): bool
        {
            return array_key_exists($id, $this->definitions);
        }
    }

    final class TestDispatcher implements CallableEventDispatcherInterface
    {
        /** @var list<array{event: string, service: string, method: ?string, priority: int}> */
        public array $listeners = [];

        public function addCallableListener(
            string $eventName,
            string $className,
            ?string $method = '__invoke',
            int $priority = 0
        ): void {
            $this->listeners[] = [
                'event' => $eventName,
                'service' => $className,
                'method' => $method,
                'priority' => $priority,
            ];
        }
    }

    $passed = 0;
    $failed = 0;

    $assert = static function (bool $condition, string $message) use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            return;
        }
        $failed++;
        fwrite(STDERR, "FAIL: {$message}\n");
    };

    $assertSame = static function (mixed $expected, mixed $actual, string $message) use ($assert): void {
        $ok = $expected === $actual;
        $detail = $ok ? '' : sprintf(' (expected %s, got %s)', json_encode($expected), json_encode($actual));
        $assert($ok, $message . $detail);
    };

    $runTest = static function (string $name, callable $fn) use (&$failed): void {
        $before = $failed;
        try {
            $fn();
        } catch (\Throwable $e) {
            $failed++;
            fwrite(STDERR, 'FAIL: ' . $name . ' threw ' . $e::class . ': ' . $e->getMessage() . "\n");
        }
        $status = $failed === $before ? 'PASS' : 'FAIL';
        echo "[{$status}] {$name}\n";
    };

    $setEnv = static function (array $vars): void {
        $keys = [
            'ALBUMART_ITUNES_ENABLED',
            'ALBUMART_ITUNES_COUNTRY',
            'ALBUMART_ITUNES_SIZE',
            'ALBUMART_DEEZER_ENABLED',
            'ALBUMART_DEEZER_SIZE',
            'ALBUMART_TIMEOUT',
            'ALBUMART_IGNORE_REGEX',
        ];
        foreach ($keys as $key) {
            putenv($key);
            unset($_ENV[$key]);
        }
        foreach ($vars as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
        }
    };

    $rootDir = dirname(__DIR__);

    // 1. services.php autoloading + DI definitions
    $runTest('services.php registers autoloader and DI definitions', static function () use ($rootDir, $assert, $assertSame, $setEnv): void {
        $setEnv([]);
        $defs = require $rootDir . '/services.php';
        $assert(is_array($defs), 'services.php must return an array');
        $assert(class_exists(Config::class), 'Config autoloaded without Composer');
        $assert(class_exists(TrackMatcher::class), 'TrackMatcher autoloaded without Composer');
        $assert(class_exists(ItunesAlbumArtHandler::class), 'ItunesAlbumArtHandler autoloaded without Composer');
        $assert(class_exists(DeezerAlbumArtHandler::class), 'DeezerAlbumArtHandler autoloaded without Composer');

        $client = new Client();
        $logger = new TestLogger();
        $container = new TestContainer(array_merge($defs, [
            Client::class => $client,
            LoggerInterface::class => $logger,
        ]));

        $config = $container->get(Config::class);
        $matcher = $container->get(TrackMatcher::class);
        $itunes = $container->get(ItunesAlbumArtHandler::class);
        $deezer = $container->get(DeezerAlbumArtHandler::class);

        $assert($config instanceof Config, 'DI resolves Config');
        $assert($matcher instanceof TrackMatcher, 'DI resolves TrackMatcher');
        $assert($itunes instanceof ItunesAlbumArtHandler, 'DI resolves ItunesAlbumArtHandler');
        $assert($deezer instanceof DeezerAlbumArtHandler, 'DI resolves DeezerAlbumArtHandler');
        $assertSame('iTunes', $itunes->getServiceName(), 'iTunes service name');
        $assertSame('Deezer', $deezer->getServiceName(), 'Deezer service name');

        // Verify logger injection worked via DI by forcing an error response.
        $client->enqueue(new MockResponse(500, 'Internal error'));
        $result = $itunes->getAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya'));
        $assertSame(null, $result, 'HTTP 500 returns null');
        $assert(count($logger->warnings) === 1, 'DI-injected logger recorded warning');
    });

    // 2. events.php priorities and event binding
    $runTest('events.php registers handlers on GetAlbumArt at priority 20 and 15', static function () use ($rootDir, $assert, $assertSame): void {
        $register = require $rootDir . '/events.php';
        $assert(is_callable($register), 'events.php must return a callable');

        $dispatcher = new TestDispatcher();
        $register($dispatcher);

        $assertSame(2, count($dispatcher->listeners), 'Two listeners registered');
        $assertSame(GetAlbumArt::class, $dispatcher->listeners[0]['event'], 'First listener event');
        $assertSame(ItunesAlbumArtHandler::class, $dispatcher->listeners[0]['service'], 'First listener is iTunes');
        $assertSame('__invoke', $dispatcher->listeners[0]['method'], 'First listener method is __invoke');
        $assertSame(20, $dispatcher->listeners[0]['priority'], 'iTunes priority is 20');
        $assertSame(GetAlbumArt::class, $dispatcher->listeners[1]['event'], 'Second listener event');
        $assertSame(DeezerAlbumArtHandler::class, $dispatcher->listeners[1]['service'], 'Second listener is Deezer');
        $assertSame('__invoke', $dispatcher->listeners[1]['method'], 'Second listener method is __invoke');
        $assertSame(15, $dispatcher->listeners[1]['priority'], 'Deezer priority is 15');
    });

    // 3. Config defaults and overrides
    $runTest('Config::fromEnv handles defaults, overrides, empty values, and clamping', static function () use ($assertSame, $setEnv): void {
        $setEnv([]);
        $defaults = Config::fromEnv();
        $assertSame(true, $defaults->itunesEnabled, 'default itunesEnabled');
        $assertSame('ID', $defaults->itunesCountry, 'default itunesCountry');
        $assertSame(600, $defaults->itunesSize, 'default itunesSize');
        $assertSame(true, $defaults->deezerEnabled, 'default deezerEnabled');
        $assertSame('big', $defaults->deezerSize, 'default deezerSize');
        $assertSame('cover_big', $defaults->getDeezerCoverField(), 'default deezer cover field');
        $assertSame(5, $defaults->timeout, 'default timeout');
        $assertSame(3.0, $defaults->getConnectTimeout(), 'default connect timeout');

        $setEnv([
            'ALBUMART_ITUNES_ENABLED' => 'false',
            'ALBUMART_ITUNES_COUNTRY' => '',
            'ALBUMART_ITUNES_SIZE' => '1000',
            'ALBUMART_DEEZER_ENABLED' => '0',
            'ALBUMART_DEEZER_SIZE' => 'xl',
            'ALBUMART_TIMEOUT' => '2',
            'ALBUMART_IGNORE_REGEX' => '',
        ]);
        $custom = Config::fromEnv();
        $assertSame(false, $custom->itunesEnabled, 'custom itunesEnabled false');
        $assertSame('', $custom->itunesCountry, 'empty country disables country param');
        $assertSame(1000, $custom->itunesSize, 'custom itunesSize');
        $assertSame(false, $custom->deezerEnabled, 'custom deezerEnabled false');
        $assertSame('xl', $custom->deezerSize, 'custom deezerSize xl');
        $assertSame('cover_xl', $custom->getDeezerCoverField(), 'xl deezer cover field');
        $assertSame(2, $custom->timeout, 'custom timeout');
        $assertSame(2.0, $custom->getConnectTimeout(), 'connect timeout capped at timeout');
        $assertSame('', $custom->ignoreRegex, 'empty regex allowed');

        $setEnv([
            'ALBUMART_ITUNES_COUNTRY' => 'us',
            'ALBUMART_ITUNES_SIZE' => '99999',
            'ALBUMART_DEEZER_SIZE' => 'invalid',
            'ALBUMART_TIMEOUT' => '0',
        ]);
        $clamped = Config::fromEnv();
        $assertSame('US', $clamped->itunesCountry, 'country uppercased');
        $assertSame(3000, $clamped->itunesSize, 'size clamped max 3000');
        $assertSame('big', $clamped->deezerSize, 'invalid deezer size falls back to big');
        $assertSame(1, $clamped->timeout, 'timeout clamped min 1');
        $setEnv([]);
    });

    // 4. TrackMatcher ignore rules
    $runTest('TrackMatcher::shouldIgnore skips station IDs and jingles, keeps real tracks', static function () use ($assert, $assertSame): void {
        $matcher = new TrackMatcher(new Config());

        $assertSame(true, $matcher->shouldIgnore('UNDIP', 'IDs', 'UNDIP - IDs'), 'Ignore UNDIP - IDs');
        $assertSame(true, $matcher->shouldIgnore('', '', 'Station Offline'), 'Ignore Station Offline');
        $assertSame(true, $matcher->shouldIgnore('AzuraCast', 'Fallback', 'AzuraCast - Fallback'), 'Ignore AzuraCast');
        $assertSame(true, $matcher->shouldIgnore('Radio', 'Jingle 2026', 'Radio - Jingle 2026'), 'Ignore Jingle');
        $assertSame(true, $matcher->shouldIgnore('', 'TOH 12:00', 'TOH 12:00'), 'Ignore TOH');
        $assertSame(true, $matcher->shouldIgnore('SPOT', 'Ramadhan', 'SPOT - Ramadhan'), 'Ignore SPOT');
        $assertSame(true, $matcher->shouldIgnore('ILM', 'Kesehatan', 'ILM - Kesehatan'), 'Ignore ILM');
        $assertSame(true, $matcher->shouldIgnore('', '', ''), 'Ignore empty metadata');

        $assertSame(false, $matcher->shouldIgnore('Paul Aro', '10 Menit Untuk Selamanya', 'Paul Aro - 10 Menit Untuk Selamanya'), 'Keep Paul Aro');
        $assertSame(false, $matcher->shouldIgnore('leoleo', 'rearview', 'leoleo - rearview'), 'Keep leoleo');
        $assertSame(false, $matcher->shouldIgnore("Plain White T's", 'Hey There Delilah (feat. LØLØ)', "Plain White T's - Hey There Delilah (feat. LØLØ)"), 'Keep Plain White Ts');
        $assertSame(false, $matcher->shouldIgnore('MGMT', 'Kids', 'MGMT - Kids'), 'Keep MGMT - Kids');
        $assertSame(false, $matcher->shouldIgnore('Jennifer Hudson', 'Spotlight', 'Jennifer Hudson - Spotlight'), 'Keep Spotlight');
        $assertSame(false, $matcher->shouldIgnore('Film', 'Soundtrack', 'Film - Soundtrack'), 'Keep Film');

        // Invalid custom regex must never crash.
        $badRegexMatcher = new TrackMatcher(new Config(ignoreRegex: '/[invalid/'));
        $assert($badRegexMatcher->shouldIgnore('Artist', 'Title', 'Artist - Title') === false, 'Invalid regex fails open');
    });

    // 5. TrackMatcher query cleaning & text splitting
    $runTest('TrackMatcher::buildQuery cleans noise tags and splits Artist - Title', static function () use ($assertSame): void {
        $matcher = new TrackMatcher(new Config());

        $assertSame(
            "Plain White T's Hey There Delilah",
            $matcher->buildQuery("Plain White T's", 'Hey There Delilah (feat. LØLØ)', ''),
            'Strips (feat. LØLØ)'
        );
        $assertSame(
            'Coldplay Yellow',
            $matcher->buildQuery('Coldplay', 'Yellow [Official Video]', ''),
            'Strips [Official Video]'
        );
        $assertSame(
            'Daft Punk One More Time',
            $matcher->buildQuery('Daft Punk', 'One More Time (Radio Edit) [Remastered 2021]', ''),
            'Strips edit and remastered tags'
        );
        $assertSame(
            'Oasis Wonderwall',
            $matcher->buildQuery('Oasis', 'Wonderwall (Live at Wembley) (Remix)', ''),
            'Strips live and remix tags'
        );
        $assertSame(
            'Paul Aro 10 Menit Untuk Selamanya',
            $matcher->buildQuery('', '', 'Paul Aro - 10 Menit Untuk Selamanya'),
            'Splits Artist - Title from text'
        );
        $assertSame(
            'Dua Lipa Levitating',
            $matcher->buildQuery('Dua Lipa', 'Levitating ft. DaBaby', ''),
            'Strips trailing ft.'
        );
        $assertSame(null, $matcher->buildQuery('UNDIP', 'IDs', 'UNDIP - IDs'), 'Ignored track returns null query');
    });

    // 6. TrackMatcher match scoring
    $runTest('TrackMatcher::isAcceptableMatch accepts valid tracks and rejects mismatches', static function () use ($assertSame): void {
        $matcher = new TrackMatcher(new Config());

        $assertSame(true, $matcher->isAcceptableMatch('Paul Aro', '10 Menit Untuk Selamanya', 'Paul Aro', '10 Menit Untuk Selamanya'), 'Exact Indonesian match');
        $assertSame(true, $matcher->isAcceptableMatch('leoleo', 'rearview', 'leoleo', 'Rearview'), 'Case-insensitive match');
        $assertSame(true, $matcher->isAcceptableMatch('leoleo', 'rearview', 'Leo Leo', 'Rear View'), 'Compact space-insensitive match');
        $assertSame(true, $matcher->isAcceptableMatch("Plain White T's", 'Hey There Delilah (feat. LØLØ)', "Plain White T's", 'Hey There Delilah'), 'Stripped feat match');
        $assertSame(true, $matcher->isAcceptableMatch("Plain White T's", 'Hey There Delilah', "Plain White T's, LØLØ", 'Hey There Delilah (feat. LØLØ)'), 'Collab artist match');
        $assertSame(true, $matcher->isAcceptableMatch('Hindia', 'Evaluasi', 'Hindia', 'Evaluasi (Remastered 2024)'), 'Remastered match');

        $assertSame(false, $matcher->isAcceptableMatch('UNDIP', 'IDs', 'UNDIP', 'Kids'), 'Reject IDs vs Kids');
        $assertSame(false, $matcher->isAcceptableMatch('Paul Aro', '10 Menit Untuk Selamanya', 'Someone Else', '10 Menit Untuk Selamanya'), 'Reject wrong artist');
        $assertSame(false, $matcher->isAcceptableMatch('Coldplay', 'Yellow', 'Coldplay', 'Fix You'), 'Reject wrong song same artist');
        $assertSame(false, $matcher->isAcceptableMatch('Daft Punk', 'Love', 'Daft Punk', 'Live'), 'Reject Love vs Live');
        $assertSame(false, $matcher->isAcceptableMatch('', 'Home', 'Random', 'Home Coming Tonight'), 'Reject weak title-only partial match');
    });

    // 7. ItunesAlbumArtHandler happy path, country fallback, size rewrite, request options
    $runTest('ItunesAlbumArtHandler fetches HD cover and supports country fallback', static function () use ($assertSame): void {
        $client = new Client();
        $config = new Config(itunesCountry: 'ID', itunesSize: 600, timeout: 5);
        $handler = new ItunesAlbumArtHandler($client, $config, new TrackMatcher($config));
        $logger = new TestLogger();
        $handler->setLogger($logger);

        // Primary hit on country=ID.
        $client->enqueue(new MockResponse(200, json_encode([
            'resultCount' => 1,
            'results' => [
                [
                    'artistName' => 'Paul Aro',
                    'trackName' => '10 Menit Untuk Selamanya',
                    'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/Music126/v4/aa/bb/cc/source/100x100bb.jpg',
                ],
            ],
        ])));

        $url = $handler->getAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya'));
        $assertSame(
            'https://is1-ssl.mzstatic.com/image/thumb/Music126/v4/aa/bb/cc/source/600x600bb.jpg',
            $url,
            'Rewrites 100x100bb.jpg to 600x600bb.jpg'
        );
        $assertSame(1, count($client->requests), 'Single request when country hits');
        $req = $client->requests[0];
        $assertSame('https://itunes.apple.com/search', $req['url'], 'iTunes endpoint');
        $assertSame('ID', $req['options']['query']['country'], 'country=ID sent');
        $assertSame('song', $req['options']['query']['entity'], 'entity=song sent');
        $assertSame(5, $req['options']['query']['limit'], 'limit=5 sent');
        $assertSame(3.0, $req['options']['connect_timeout'], 'connect_timeout=3.0');
        $assertSame(5.0, $req['options']['timeout'], 'timeout=5.0');
        $assertSame(false, $req['options']['http_errors'], 'http_errors=false');

        // Country miss -> falls back to global (no country param).
        $client->requests = [];
        $client->enqueue(
            new MockResponse(200, json_encode(['resultCount' => 0, 'results' => []])),
            new MockResponse(200, json_encode([
                'resultCount' => 2,
                'results' => [
                    [
                        'artistName' => 'Wrong Artist',
                        'trackName' => 'Random Track',
                        'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/wrong/100x100bb.jpg',
                    ],
                    [
                        'artistName' => 'leoleo',
                        'trackName' => 'rearview',
                        'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/good/100x100bb.jpg',
                    ],
                ],
            ]))
        );

        $url2 = $handler->getAlbumArt(new TestSong(artist: 'leoleo', title: 'rearview'));
        $assertSame(
            'https://is1-ssl.mzstatic.com/image/thumb/good/600x600bb.jpg',
            $url2,
            'Falls back to global search and skips wrong track'
        );
        $assertSame(2, count($client->requests), 'Two requests on country miss');
        $assertSame(false, isset($client->requests[1]['options']['query']['country']), 'Global query omits country');

        // Empty country config skips country query entirely.
        $client->requests = [];
        $globalConfig = new Config(itunesCountry: '', itunesSize: 1000);
        $globalHandler = new ItunesAlbumArtHandler($client, $globalConfig, new TrackMatcher($globalConfig));
        $client->enqueue(new MockResponse(200, json_encode([
            'results' => [
                [
                    'artistName' => "Plain White T's",
                    'trackName' => 'Hey There Delilah',
                    'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/pwt/100x100bb.jpg',
                ],
            ],
        ])));
        $url3 = $globalHandler->getAlbumArt(new TestSong(
            artist: "Plain White T's",
            title: 'Hey There Delilah (feat. LØLØ)'
        ));
        $assertSame('https://is1-ssl.mzstatic.com/image/thumb/pwt/1000x1000bb.jpg', $url3, 'Custom 1000x1000 size');
        $assertSame(1, count($client->requests), 'Only global request when country empty');
        $assertSame(false, isset($client->requests[0]['options']['query']['country']), 'No country param');
    });

    // 8. ItunesAlbumArtHandler error handling & ignored tracks & disabled flag
    $runTest('ItunesAlbumArtHandler handles errors safely, ignores IDs, respects enabled flag', static function () use ($assert, $assertSame): void {
        $client = new Client();
        $config = new Config(itunesCountry: 'ID');
        $handler = new ItunesAlbumArtHandler($client, $config, new TrackMatcher($config));
        $logger = new TestLogger();
        $handler->setLogger($logger);

        // Ignored track makes zero HTTP requests.
        $assertSame(null, $handler->getAlbumArt(new TestSong(artist: 'UNDIP', title: 'IDs', text: 'UNDIP - IDs')), 'Ignored track returns null');
        $assertSame(0, count($client->requests), 'Zero HTTP requests for ignored track');

        // Network exception caught and logged; does NOT throw or retry global.
        $client->enqueue(new \RuntimeException('cURL timeout'));
        $assertSame(null, $handler->getAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya')), 'Exception returns null');
        $assertSame(1, count($client->requests), 'No global retry after transport exception');
        $assert(count($logger->warnings) === 1, 'Warning logged on exception');

        // Malformed JSON caught and logged.
        $client->requests = [];
        $client->enqueue(new MockResponse(200, '{not-json'));
        $assertSame(null, $handler->getAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya')), 'Malformed JSON returns null');
        $assertSame(1, count($client->requests), 'No global retry after invalid JSON');
        $assert(count($logger->warnings) === 2, 'Warning logged on invalid JSON');

        // Disabled handler.
        $disabled = new ItunesAlbumArtHandler($client, new Config(itunesEnabled: false), new TrackMatcher());
        $assertSame(false, $disabled->isSupported(), 'isSupported false when disabled');
        $event = new GetAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya'));
        $client->requests = [];
        $disabled($event);
        $assertSame(null, $event->getAlbumArt(), 'Disabled handler does nothing');
        $assertSame(0, count($client->requests), 'Disabled handler makes no requests');
    });

    // 9. DeezerAlbumArtHandler happy path, sizes, error handling, ignored tracks
    $runTest('DeezerAlbumArtHandler fetches big/xl covers and handles errors safely', static function () use ($assert, $assertSame): void {
        $client = new Client();
        $configBig = new Config(deezerSize: 'big');
        $handlerBig = new DeezerAlbumArtHandler($client, $configBig, new TrackMatcher($configBig));
        $logger = new TestLogger();
        $handlerBig->setLogger($logger);

        $client->enqueue(new MockResponse(200, json_encode([
            'data' => [
                [
                    'title' => '10 Menit Untuk Selamanya',
                    'artist' => ['name' => 'Paul Aro'],
                    'album' => [
                        'cover_medium' => 'https://cdn.deezer.com/med.jpg',
                        'cover_big' => 'https://cdn.deezer.com/big.jpg',
                        'cover_xl' => 'https://cdn.deezer.com/xl.jpg',
                    ],
                ],
            ],
        ])));

        $url = $handlerBig->getAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya'));
        $assertSame('https://cdn.deezer.com/big.jpg', $url, 'Returns cover_big by default');
        $assertSame('https://api.deezer.com/search', $client->requests[0]['url'], 'Deezer endpoint');
        $assertSame(3.0, $client->requests[0]['options']['connect_timeout'], 'Deezer connect_timeout=3.0');
        $assertSame(5.0, $client->requests[0]['options']['timeout'], 'Deezer timeout=5.0');
        $assertSame(false, $client->requests[0]['options']['http_errors'], 'Deezer http_errors=false');

        // XL size preference and fallback to cover_big when cover_xl missing.
        $configXl = new Config(deezerSize: 'xl');
        $handlerXl = new DeezerAlbumArtHandler($client, $configXl, new TrackMatcher($configXl));
        $client->enqueue(
            new MockResponse(200, json_encode([
                'data' => [
                    [
                        'title' => 'rearview',
                        'artist' => ['name' => 'leoleo'],
                        'album' => [
                            'cover_big' => 'https://cdn.deezer.com/leo-big.jpg',
                            'cover_xl' => 'https://cdn.deezer.com/leo-xl.jpg',
                        ],
                    ],
                ],
            ])),
            new MockResponse(200, json_encode([
                'data' => [
                    [
                        'title' => 'rearview',
                        'artist' => ['name' => 'leoleo'],
                        'album' => [
                            'cover_big' => 'https://cdn.deezer.com/leo-big-only.jpg',
                        ],
                    ],
                ],
            ]))
        );
        $assertSame('https://cdn.deezer.com/leo-xl.jpg', $handlerXl->getAlbumArt(new TestSong(artist: 'leoleo', title: 'rearview')), 'Returns cover_xl when configured');
        $assertSame('https://cdn.deezer.com/leo-big-only.jpg', $handlerXl->getAlbumArt(new TestSong(artist: 'leoleo', title: 'rearview')), 'Falls back to cover_big if cover_xl missing');

        // Deezer API JSON error object.
        $client->enqueue(new MockResponse(200, json_encode([
            'error' => ['type' => 'Exception', 'message' => 'Quota limit exceeded', 'code' => 4],
        ])));
        $assertSame(null, $handlerBig->getAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya')), 'Deezer error object returns null');
        $assert(count($logger->warnings) === 1, 'Warning logged on Deezer error object');

        // Transport exception.
        $client->enqueue(new \RuntimeException('Connection reset'));
        $assertSame(null, $handlerBig->getAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya')), 'Deezer exception returns null');
        $assert(count($logger->warnings) === 2, 'Warning logged on Deezer exception');

        // Ignored track makes zero HTTP requests.
        $client->requests = [];
        $assertSame(null, $handlerBig->getAlbumArt(new TestSong(artist: '', title: 'TOH 09:00', text: 'TOH 09:00')), 'Ignored track returns null');
        $assertSame(0, count($client->requests), 'Zero HTTP requests for ignored track');

        // Disabled handler.
        $disabled = new DeezerAlbumArtHandler($client, new Config(deezerEnabled: false), new TrackMatcher());
        $assertSame(false, $disabled->isSupported(), 'isSupported false when Deezer disabled');
    });

    // 10. End-to-end event propagation & fallback chain
    $runTest('Event dispatch stops on iTunes hit and falls back to Deezer on iTunes error/miss', static function () use ($assertSame): void {
        $client = new Client();
        $config = new Config(itunesCountry: 'ID', itunesSize: 600, deezerSize: 'xl');
        $matcher = new TrackMatcher($config);
        $itunes = new ItunesAlbumArtHandler($client, $config, $matcher);
        $deezer = new DeezerAlbumArtHandler($client, $config, $matcher);

        // Case A: iTunes hits -> stops propagation, Deezer never invoked.
        $client->enqueue(new MockResponse(200, json_encode([
            'results' => [
                [
                    'artistName' => 'Paul Aro',
                    'trackName' => '10 Menit Untuk Selamanya',
                    'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/a/100x100bb.jpg',
                ],
            ],
        ])));

        $eventA = new GetAlbumArt(new TestSong(artist: 'Paul Aro', title: '10 Menit Untuk Selamanya'));
        $itunes($eventA);
        if (!$eventA->isPropagationStopped()) {
            $deezer($eventA);
        }
        $assertSame(true, $eventA->isPropagationStopped(), 'iTunes hit stops propagation');
        $assertSame('https://is1-ssl.mzstatic.com/image/thumb/a/600x600bb.jpg', $eventA->getAlbumArt(), 'iTunes cover set');
        $assertSame(1, count($client->requests), 'Deezer not called after iTunes hit');

        // Case B: iTunes throws network error -> falls back cleanly to Deezer -> sets cover.
        $client->requests = [];
        $client->enqueue(
            new \RuntimeException('iTunes DNS failure'),
            new MockResponse(200, json_encode([
                'data' => [
                    [
                        'title' => 'Hey There Delilah',
                        'artist' => ['name' => "Plain White T's"],
                        'album' => [
                            'cover_xl' => 'https://cdn.deezer.com/pwt-xl.jpg',
                        ],
                    ],
                ],
            ]))
        );

        $eventB = new GetAlbumArt(new TestSong(
            artist: "Plain White T's",
            title: 'Hey There Delilah (feat. LØLØ)'
        ));
        $itunes($eventB);
        $assertSame(false, $eventB->isPropagationStopped(), 'iTunes error does not stop propagation');
        $assertSame(null, $eventB->getAlbumArt(), 'iTunes error leaves albumArt null');
        $deezer($eventB);
        $assertSame(true, $eventB->isPropagationStopped(), 'Deezer fallback stops propagation');
        $assertSame('https://cdn.deezer.com/pwt-xl.jpg', $eventB->getAlbumArt(), 'Deezer fallback sets XL cover');
    });

    echo sprintf("\nResults: %d passed, %d failed.\n", $passed, $failed);
    exit($failed > 0 ? 1 : 0);
}
