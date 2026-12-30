<?php

declare(strict_types=1);

namespace Plugin\AlbumartItunesDeezer;

readonly class Config
{
    public const string DEFAULT_ITUNES_COUNTRY = 'ID';
    public const int DEFAULT_ITUNES_SIZE = 600;
    public const string DEFAULT_DEEZER_SIZE = 'big';
    public const int DEFAULT_TIMEOUT = 5;
    public const string DEFAULT_IGNORE_REGEX = '/\b(?:station\s+offline|azuracast|station\s+ids?|jingles?|sweepers?|bumpers?|top\s+of\s+(?:the\s+)?hour|ad\s+break|commercials?|iklan|spot|toh|ilm|psa|tvc|ids)\b/iu';

    public function __construct(
        public bool $itunesEnabled = true,
        public string $itunesCountry = self::DEFAULT_ITUNES_COUNTRY,
        public int $itunesSize = self::DEFAULT_ITUNES_SIZE,
        public bool $deezerEnabled = true,
        public string $deezerSize = self::DEFAULT_DEEZER_SIZE,
        public int $timeout = self::DEFAULT_TIMEOUT,
        public string $ignoreRegex = self::DEFAULT_IGNORE_REGEX,
    ) {
    }

    public static function fromEnv(): self
    {
        $itunesEnabled = self::readBool('ALBUMART_ITUNES_ENABLED', true);

        $rawCountry = self::readRaw('ALBUMART_ITUNES_COUNTRY');
        if ($rawCountry === null) {
            $itunesCountry = self::DEFAULT_ITUNES_COUNTRY;
        } else {
            $country = strtoupper(trim($rawCountry));
            $itunesCountry = preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : '';
        }

        $itunesSize = self::readInt('ALBUMART_ITUNES_SIZE', self::DEFAULT_ITUNES_SIZE, 100, 3000);
        $deezerEnabled = self::readBool('ALBUMART_DEEZER_ENABLED', true);

        $rawDeezerSize = self::readRaw('ALBUMART_DEEZER_SIZE');
        $deezerSize = match (strtolower(trim($rawDeezerSize ?? self::DEFAULT_DEEZER_SIZE))) {
            'xl', '1000', '1000x1000' => 'xl',
            default => 'big',
        };

        $timeout = self::readInt('ALBUMART_TIMEOUT', self::DEFAULT_TIMEOUT, 1, 30);

        $rawRegex = self::readRaw('ALBUMART_IGNORE_REGEX');
        $ignoreRegex = $rawRegex === null ? self::DEFAULT_IGNORE_REGEX : trim($rawRegex);

        return new self(
            itunesEnabled: $itunesEnabled,
            itunesCountry: $itunesCountry,
            itunesSize: $itunesSize,
            deezerEnabled: $deezerEnabled,
            deezerSize: $deezerSize,
            timeout: $timeout,
            ignoreRegex: $ignoreRegex,
        );
    }

    public function getConnectTimeout(): float
    {
        return min(3.0, (float) $this->timeout);
    }

    public function getRequestTimeout(): float
    {
        return (float) $this->timeout;
    }

    public function getDeezerCoverField(): string
    {
        return $this->deezerSize === 'xl' ? 'cover_xl' : 'cover_big';
    }

    private static function readRaw(string $name): ?string
    {
        $val = getenv($name);
        if ($val !== false) {
            return (string) $val;
        }

        if (array_key_exists($name, $_ENV)) {
            return (string) $_ENV[$name];
        }

        return null;
    }

    private static function readBool(string $name, bool $default): bool
    {
        $raw = self::readRaw($name);
        if ($raw === null || trim($raw) === '') {
            return $default;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? $default;
    }

    private static function readInt(string $name, int $default, int $min, int $max): int
    {
        $raw = self::readRaw($name);
        if ($raw === null || trim($raw) === '') {
            return $default;
        }

        $val = filter_var($raw, FILTER_VALIDATE_INT);
        if ($val === false) {
            return $default;
        }

        return max($min, min($max, $val));
    }
}
