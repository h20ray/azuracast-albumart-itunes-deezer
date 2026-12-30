<?php

declare(strict_types=1);

namespace Plugin\AlbumartItunesDeezer;

use App\Entity\Interfaces\SongInterface;
use App\Media\AlbumArtHandler\AbstractAlbumArtHandler;
use GuzzleHttp\Client;
use Throwable;

class DeezerAlbumArtHandler extends AbstractAlbumArtHandler
{
    private const string API_URL = 'https://api.deezer.com/search';

    public function __construct(
        private readonly Client $httpClient,
        private readonly Config $config,
        private readonly TrackMatcher $matcher,
    ) {
    }

    public function getServiceName(): string
    {
        return 'Deezer';
    }

    public function isSupported(): bool
    {
        return $this->config->deezerEnabled;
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
            $response = $this->httpClient->get(self::API_URL, [
                'query' => [
                    'q' => $query,
                    'limit' => 5,
                ],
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
                    sprintf('Deezer API returned HTTP %d for "%s".', $status, $query)
                );
                return null;
            }

            $data = json_decode((string) $response->getBody(), true);
            if (!is_array($data)) {
                $this->logWarning(
                    sprintf('Deezer API returned invalid JSON for "%s".', $query)
                );
                return null;
            }

            if (isset($data['error'])) {
                $errorMsg = is_array($data['error'])
                    ? (string) ($data['error']['message'] ?? 'API error')
                    : (string) $data['error'];
                $this->logWarning(
                    sprintf('Deezer API returned error for "%s": %s', $query, $errorMsg)
                );
                return null;
            }

            if (!isset($data['data']) || !is_array($data['data'])) {
                return null;
            }

            $preferredField = $this->config->getDeezerCoverField();
            $fallbackFields = $preferredField === 'cover_xl'
                ? ['cover_xl', 'cover_big', 'cover_medium']
                : ['cover_big', 'cover_xl', 'cover_medium'];

            foreach ($data['data'] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $artistData = $item['artist'] ?? null;
                $gotArtist = is_array($artistData) ? (string) ($artistData['name'] ?? '') : '';
                $gotTitle = (string) ($item['title'] ?? '');

                if (!$this->matcher->isAcceptableMatch($wantArtist, $wantTitle, $gotArtist, $gotTitle)) {
                    continue;
                }

                $albumData = $item['album'] ?? null;
                if (!is_array($albumData)) {
                    continue;
                }

                foreach ($fallbackFields as $field) {
                    $coverUrl = trim((string) ($albumData[$field] ?? ''));
                    if ($coverUrl !== '' && preg_match('#^https?://#i', $coverUrl) === 1) {
                        return $coverUrl;
                    }
                }
            }

            return null;
        } catch (Throwable $e) {
            $this->logWarning(
                sprintf('Deezer album art lookup failed for "%s": %s', $query, $e->getMessage())
            );
            return null;
        }
    }

    private function logWarning(string $message): void
    {
        if (isset($this->logger)) {
            $this->logger->warning($message);
        }
    }
}
