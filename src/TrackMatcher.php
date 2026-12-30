<?php

declare(strict_types=1);

namespace Plugin\AlbumartItunesDeezer;

class TrackMatcher
{
    private const array TRANSLITERATION_MAP = [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE',
        'Ç' => 'C', 'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I',
        'Î' => 'I', 'Ï' => 'I', 'Ð' => 'D', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O',
        'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O', 'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'Ý' => 'Y', 'Þ' => 'TH', 'ß' => 'ss', 'ẞ' => 'SS', 'Ł' => 'L', 'Đ' => 'D', 'Š' => 'S',
        'Ž' => 'Z', 'Č' => 'C', 'Ć' => 'C', 'Ń' => 'N', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i',
        'î' => 'i', 'ï' => 'i', 'ð' => 'd', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o',
        'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'ý' => 'y', 'þ' => 'th', 'ÿ' => 'y', 'ł' => 'l', 'đ' => 'd', 'š' => 's', 'ž' => 'z',
        'č' => 'c', 'ć' => 'c', 'ń' => 'n', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
    ];

    private const array NOISE_TAG_PATTERNS = [
        // Featured artist clauses in parentheses or brackets.
        '/\s*[\(\[]\s*(?:feat(?:uring)?|ft|with)\.?\s+[^\)\]]+[\)\]]/iu',
        // Common video/edition/release descriptors in parentheses or brackets.
        '/\s*[\(\[]\s*(?:official(?:\s+(?:music|lyric|audio|hd|4k))*\s*(?:video|audio|mv|visualizer)?|lyric\s+video|lyrics?|music\s+video|audio|video|visualizer|mv|hd|hq|4k|(?:radio|single|clean|explicit|short|long|extended|club|dub|original|album|lp|deluxe)?\s*(?:edit|mix|version|remix|rework|vip|bootleg|acoustic|live(?:\s+(?:at|from|in)\s+[^\)\]]+)?|remaster(?:ed)?(?:\s+\d{4})?|bonus\s+track|instrumental|karaoke|demo|mono|stereo|slowed(?:\s*\+?\s*reverb)?|sped\s+up))\s*[\)\]]/iu',
        // Trailing unparenthesized "feat. ..." or "ft. ...".
        '/\s+(?:feat(?:uring)?|ft)\.?\s+.+$/iu',
    ];

    private readonly Config $config;

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? Config::fromEnv();
    }

    public function shouldIgnore(string $artist, string $title, string $text): bool
    {
        $artist = trim($artist);
        $title = trim($title);
        $text = trim($text);

        if ($artist === '' && $title === '' && $text === '') {
            return true;
        }

        $regex = $this->config->ignoreRegex;
        if ($regex === '') {
            return false;
        }

        $candidates = array_filter([
            $artist,
            $title,
            $text,
            trim($artist . ' - ' . $title, " -"),
        ], static fn (string $v): bool => $v !== '');

        foreach ($candidates as $candidate) {
            $matched = @preg_match($regex, $candidate);
            if ($matched === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{artist: string, title: string}
     */
    public function extractTrackParts(string $artist, string $title, string $text): array
    {
        $artist = trim($artist);
        $title = trim($title);
        $text = trim($text);

        if ($artist === '' && $title === '' && $text !== '') {
            if (preg_match('/^(.+?)\s+[-–—]\s+(.+)$/u', $text, $matches) === 1) {
                $artist = trim($matches[1]);
                $title = trim($matches[2]);
            } else {
                $title = $text;
            }
        } elseif ($title === '' && $text !== '') {
            $title = $text;
        }

        return [
            'artist' => $this->cleanArtist($artist),
            'title' => $this->cleanTitle($title),
        ];
    }

    public function buildQuery(string $artist, string $title, string $text): ?string
    {
        if ($this->shouldIgnore($artist, $title, $text)) {
            return null;
        }

        $parts = $this->extractTrackParts($artist, $title, $text);
        $query = trim($parts['artist'] . ' ' . $parts['title']);
        $query = preg_replace('/\s+/u', ' ', $query) ?? $query;

        return $query !== '' ? $query : null;
    }

    public function cleanArtist(string $artist): string
    {
        $cleaned = trim($artist);
        // Strip featured artists embedded in artist field (keep primary artist).
        $cleaned = preg_replace('/\s*[\(\[]\s*(?:feat(?:uring)?|ft)\.?\s+[^\)\]]+[\)\]]/iu', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s+(?:feat(?:uring)?|ft)\.?\s+.+$/iu', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned, " \t\n\r\0\x0B-–—");
    }

    public function cleanTitle(string $title): string
    {
        $cleaned = trim($title);
        foreach (self::NOISE_TAG_PATTERNS as $pattern) {
            $cleaned = preg_replace($pattern, '', $cleaned) ?? $cleaned;
        }

        $cleaned = preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned, " \t\n\r\0\x0B-–—");
    }

    public function isAcceptableMatch(
        string $wantArtist,
        string $wantTitle,
        string $gotArtist,
        string $gotTitle
    ): bool {
        $normWantTitle = $this->normalize($this->cleanTitle($wantTitle));
        $normGotTitle = $this->normalize($this->cleanTitle($gotTitle));

        if ($normWantTitle === '' || $normGotTitle === '') {
            return false;
        }

        $normWantArtist = $this->normalize($this->cleanArtist($wantArtist));
        $normGotArtist = $this->normalize($this->cleanArtist($gotArtist));

        $titleScore = $this->compareStrings($normWantTitle, $normGotTitle, true);

        if ($normWantArtist === '') {
            // No artist available: require very strong title match.
            return $titleScore >= 0.85;
        }

        if ($normGotArtist === '') {
            return false;
        }

        $artistScore = $this->compareStrings($normWantArtist, $normGotArtist, false);

        return $titleScore >= 0.72 && $artistScore >= 0.60;
    }

    private function compareStrings(string $want, string $got, bool $strictLength): float
    {
        if ($want === $got) {
            return 1.0;
        }

        $wantCompact = str_replace(' ', '', $want);
        $gotCompact = str_replace(' ', '', $got);
        if ($wantCompact !== '' && $wantCompact === $gotCompact) {
            return 0.98;
        }

        $wantTokens = $this->tokenize($want);
        $gotTokens = $this->tokenize($got);

        $overlapRecall = 0.0;
        $jaccard = 0.0;

        if ($wantTokens !== [] && $gotTokens !== []) {
            $common = array_intersect($wantTokens, $gotTokens);
            $overlapRecall = count($common) / count($wantTokens);
            $unionCount = count(array_unique(array_merge($wantTokens, $gotTokens)));
            $jaccard = $unionCount > 0 ? count($common) / $unionCount : 0.0;
        }

        similar_text($want, $got, $similarPct);
        $similar = $similarPct / 100.0;

        if ($strictLength) {
            // Avoid matching distinct short single-word titles like "ids" vs "kids" or "love" vs "live".
            if (count($wantTokens) === 1 && count($gotTokens) === 1) {
                $minLen = min(strlen($wantCompact), strlen($gotCompact));
                if ($minLen >= 6 && $similar >= 0.85) {
                    return $similar;
                }

                return 0.0;
            }

            // Prevent short titles like "ID" or "Home" from matching unrelated longer titles.
            if ($overlapRecall === 1.0 && $jaccard >= 0.65) {
                return max($similar, $jaccard);
            }

            if ($overlapRecall >= 0.75 && $jaccard >= 0.60) {
                return max($similar, ($overlapRecall + $jaccard) / 2.0);
            }

            return max($similar, $jaccard);
        }

        // Artist comparison allows collaborations like "Paul Aro & Friends" or "Plain White T's, LØLØ".
        if (
            (strlen($want) >= 3 && str_contains($got, $want))
            || (strlen($got) >= 3 && str_contains($want, $got))
        ) {
            return max($similar, 0.85);
        }

        return max($similar, $overlapRecall * 0.90, $jaccard);
    }

    private function normalize(string $value): string
    {
        $value = strtr($value, self::TRANSLITERATION_MAP);
        $value = mb_strtolower($value, 'UTF-8');

        // Remove apostrophes inside words so "T's" -> "ts" and "Don't" -> "dont".
        $value = preg_replace("/['’`]+/u", '', $value) ?? $value;
        // Replace "&" with "and" for consistency.
        $value = str_replace('&', ' and ', $value);
        // Replace remaining non-alphanumeric characters with spaces.
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    /**
     * @return list<string>
     */
    private function tokenize(string $normalized): array
    {
        if ($normalized === '') {
            return [];
        }

        $tokens = array_values(array_filter(
            explode(' ', $normalized),
            static fn (string $token): bool => $token !== ''
        ));

        return array_values(array_unique($tokens));
    }
}
