<?php

declare(strict_types=1);

namespace Plugin\AlbumartItunesDeezer;

use App\Entity\Interfaces\SongInterface;
use App\Media\AlbumArtHandler\AbstractAlbumArtHandler;
use GuzzleHttp\Client;
use Throwable;

class ItunesAlbumArtHandler extends AbstractAlbumArtHandler
{
    private const string API_URL = 'https://itunes.apple.com/search';

    public function __construct(
        private readonly Client $httpClient,
        private readonly Config $config,
        private readonly TrackMatcher $matcher,
    ) {
    }

    public function getServiceName(): string
    {
        return 'iTunes';
    }

    public function isSupported(): bool
    {
        return $this->config->itunesEnabled;
    }

    public function getAlbumArt(SongInterface $song): ?string
    {
        $artist = (string) ($song->artist ?? '');
        $title = (string) ($song->title ?? '');
        $text = (string) ($song->text ?? '');

        $query = $this->matcher->buildQuery($artist, $title, $text);
        if ($query === null) {
            return null;
        }

        $parts = $this->matcher->extractTrackParts($artist, $title, $text);
        $wantArtist = $parts['artist'];
        $wantTitle = $parts['title'];

        try {
            if ($this->config->itunesCountry !== '') {
                $countryResult = $this->search($query, $this->config->itunesCountry, $wantArtist, $wantTitle);
                if ($countryResult['url'] !== null) {
                    return $countryResult['url'];
                }

                // Do not retry globally on transport/HTTP failure to avoid doubling timeouts.
                if (!$countryResult['ok']) {
                    return null;
                }
            }

            $globalResult = $this->search($query, null, $wantArtist, $wantTitle);
            return $globalResult['url'];
        } catch (Throwable $e) {
            $this->logWarning(
                sprintf('iTunes album art lookup failed for "%s": %s', $query, $e->getMessage())
            );
            return null;
        }
    }

    /**
     * @return array{ok: bool, url: ?string}
     */
    private function search(string $query, ?string $country, string $wantArtist, string $wantTitle): array
    {
        $params = [
            'term' => $query,
            'entity' => 'song',
            'limit' => 5,
        ];

        if ($country !== null && $country !== '') {
            $params['country'] = $country;
        }

        $response = $this->httpClient->get(self::API_URL, [
            'query' => $params,
            'connect_timeout' => $this->config->getConnectTimeout(),
            'timeout' => $this->config->getRequestTimeout(),
            'http_errors' => false,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);

        $status = $response->getStatusCode();
        if ($status !== 200) {
            $this->logWarning(
                sprintf(
                    'iTunes API returned HTTP %d for "%s"%s.',
                    $status,
                    $query,
                    $country !== null ? " (country={$country})" : ''
                )
            );
            return ['ok' => false, 'url' => null];
        }

        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data) || !isset($data['results']) || !is_array($data['results'])) {
            $this->logWarning(
                sprintf('iTunes API returned invalid JSON for "%s".', $query)
            );
            return ['ok' => false, 'url' => null];
        }

        $size = $this->config->itunesSize;

        foreach ($data['results'] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $gotArtist = (string) ($item['artistName'] ?? '');
            $gotTitle = (string) ($item['trackName'] ?? '');
            $artworkUrl = (string) ($item['artworkUrl100'] ?? $item['artworkUrl60'] ?? '');

            if ($artworkUrl === '') {
                continue;
            }

            if (!$this->matcher->isAcceptableMatch($wantArtist, $wantTitle, $gotArtist, $gotTitle)) {
                continue;
            }

            $hdUrl = $this->rewriteArtworkSize($artworkUrl, $size);
            if ($hdUrl !== null) {
                return ['ok' => true, 'url' => $hdUrl];
            }
        }

        return ['ok' => true, 'url' => null];
    }

    private function rewriteArtworkSize(string $url, int $size): ?string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }

        $rewritten = preg_replace(
            '#/\d+x\d+bb(\.[a-z0-9]+(?:\?.*)?)$#i',
            sprintf('/%dx%dbb$1', $size, $size),
            $url
        );

        return is_string($rewritten) && $rewritten !== '' ? $rewritten : $url;
    }

    private function logWarning(string $message): void
    {
        if (isset($this->logger)) {
            $this->logger->warning($message);
        }
    }
}
