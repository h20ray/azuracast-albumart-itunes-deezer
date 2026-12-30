# AzuraCast Album Art Plugin — iTunes & Deezer

A zero-dependency, open-source plugin for **AzuraCast 0.24.x** that automatically fetches high-resolution album artwork from the **iTunes Search API** (primary) and **Deezer API** (fallback) — no API keys and no Composer rebuild required.

---

## Why This Plugin Exists

When AzuraCast broadcasts external relays, live DJ streams, or stations without embedded ID3 artwork on local MP3 files, it falls back to remote album art providers via the `App\Event\Media\GetAlbumArt` event:

- **Last.fm API** frequently returns `403 Pro Required` errors or stops serving cover art without paid access.
- **MusicBrainz** enforces strict rate limits and often lacks local, regional, or independent releases.
- Most modern radio streams still need crisp, accurate HD album art for Now Playing widgets, web players, and mobile apps.

This plugin plugs straight into AzuraCast's built-in `GetAlbumArt` event pipeline ahead of Last.fm (`priority: 10`) and MusicBrainz (`priority: -10`):

| Handler | Priority | API Endpoint | Artwork Resolution |
| :--- | :---: | :--- | :--- |
| `ItunesAlbumArtHandler` | `20` | `https://itunes.apple.com/search` | `600×600` (configurable) |
| `DeezerAlbumArtHandler` | `15` | `https://api.deezer.com/search` | `500×500` (`big`) or `1000×1000` (`xl`) |
| *Last.fm (built-in)* | `10` | Last.fm API | Built-in fallback |
| *MusicBrainz (built-in)* | `-10` | MusicBrainz / Cover Art Archive | Built-in fallback |

---

## Features

- **Zero API keys required** — uses the public iTunes Search API and Deezer API directly.
- **High-resolution artwork** — rewrites iTunes `100x100bb` thumbnails to `600x600bb` (configurable) and falls back to Deezer `cover_big` (`500×500`) or `cover_xl` (`1000×1000`).
- **Regional + global fallback** — searches your configured iTunes storefront country first, then retries globally if no match is found.
- **Works with `COMPOSER_PLUGIN_MODE=false`** — `services.php` registers a lightweight `spl_autoload_register` loader for `Plugin\AlbumartItunesDeezer\`, so no Composer dump/rebuild is needed.
- **Smart jingle & station-ID filtering** — ignores non-music metadata (e.g., `Station Offline`, `AzuraCast`, `IDs`, `Jingle`, `TOH`, `SPOT`, `ILM`) via a customizable regex.
- **Safe track matching** — strips noise tags like `(feat. ...)`, `[Official Video]`, `[Edit]`, `(Remix)`, and `(Live)` and validates artist/title token overlap so random wrong covers are rejected.
- **Graceful error handling** — catches network and JSON exceptions cleanly and returns `null` so fallback to the next provider always runs without tripping AzuraCast's exception handling.
- **Native 14-day AzuraCast caching** — AzuraCast caches resolved artwork URLs natively, keeping external API calls minimal.

---

## 3-Step Docker Installation

Assumes a standard AzuraCast Docker deployment in `/var/azuracast` (adjust paths if your install lives elsewhere).

### Step 1: Clone the repository

```bash
git clone https://github.com/h20ray/azuracast-albumart-itunes-deezer.git /var/azuracast/plugins/albumart-itunes-deezer
```

### Step 2: Mount it read-only in `docker-compose.override.yml`

Create or edit `/var/azuracast/docker-compose.override.yml`:

```yaml
services:
  web:
    volumes:
      - /var/azuracast/plugins/albumart-itunes-deezer:/var/azuracast/www/plugins/albumart-itunes-deezer:ro
    environment:
      ALBUMART_ITUNES_ENABLED: "true"
      ALBUMART_ITUNES_COUNTRY: "ID"
      ALBUMART_ITUNES_SIZE: "600"
      ALBUMART_DEEZER_ENABLED: "true"
      ALBUMART_DEEZER_SIZE: "big"
      ALBUMART_TIMEOUT: "5"
```

> **Note:** `COMPOSER_PLUGIN_MODE` can stay `false` (AzuraCast's default). No `composer install` or image rebuild is required.

### Step 3: Restart the AzuraCast container

```bash
cd /var/azuracast
docker compose up -d
```

AzuraCast automatically discovers plugins mounted under `/var/azuracast/www/plugins/` on startup.

---

## Configuration (Environment Variables)

All settings are optional and configured via environment variables on the `web` container:

| Variable | Default | Description |
| :--- | :--- | :--- |
| `ALBUMART_ITUNES_ENABLED` | `true` | Enable or disable the iTunes Search API handler (priority `20`). |
| `ALBUMART_ITUNES_COUNTRY` | `ID` | ISO 3166-1 alpha-2 storefront code for iTunes searches (e.g., `US`, `GB`, `ID`, `JP`). Leave empty for global search only; if a country search misses, the plugin automatically retries without `country`. |
| `ALBUMART_ITUNES_SIZE` | `600` | Square artwork dimension in pixels for iTunes (`100x100bb` is rewritten to `{size}x{size}bb`, e.g. `600`, `1000`, `1200`). |
| `ALBUMART_DEEZER_ENABLED` | `true` | Enable or disable the Deezer API fallback handler (priority `15`). |
| `ALBUMART_DEEZER_SIZE` | `big` | Deezer cover size: `big` (`500×500`) or `xl` (`1000×1000`). |
| `ALBUMART_TIMEOUT` | `5` | HTTP request timeout in seconds for outbound API calls. |
| `ALBUMART_IGNORE_REGEX` | *(built-in)* | Case-insensitive regex matching station IDs, jingles, ads, or offline notices to skip (defaults to skipping `Station Offline`, `AzuraCast`, `IDs`, `Jingle`, `TOH`, `SPOT`, `ILM`). |

---

## Clearing Stale Cache & Disabling Broken Last.fm Keys

### 1. Clear stale `album_art.*` Redis entries

AzuraCast caches album art lookups (including previous misses) for up to 14 days. After installing this plugin, clear existing `album_art.*` keys so tracks are re-fetched via iTunes and Deezer immediately:

```bash
cd /var/azuracast
docker compose exec web bash -lc 'redis-cli --scan --pattern "album_art.*" | xargs -r redis-cli del'
```

*(AzuraCast's all-in-one Docker image runs Redis locally on `127.0.0.1:6379` inside `web`. If your deployment uses an external Redis service or password, pass `-h <host>` / `-a <password>` accordingly, or wait for cached entries to expire naturally.)*

### 2. Disable a broken Last.fm API key

If your AzuraCast instance previously had a Last.fm API key configured and it now returns `403 Pro Required` errors:

1. Open **Administration → System Settings → Services**.
2. Clear the **Last.fm API Key** field.
3. Click **Save Changes**.

Removing the broken key prevents unnecessary failed requests and noisy error logs whenever neither iTunes nor Deezer has a match for a niche track.

---

## Local Development & Testing

The repository includes a standalone, zero-dependency PHP test suite that stubs AzuraCast's runtime classes and mocks HTTP responses — no AzuraCast installation or `vendor/` directory is needed.

### Syntax check

```bash
find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l
```

### Run tests

```bash
php tests/run_tests.php
```

### Updating the plugin

```bash
cd /var/azuracast/plugins/albumart-itunes-deezer
git pull
cd /var/azuracast
docker compose restart web
```

---

## Requirements

- **AzuraCast:** `0.24.x` (uses `App\Event\Media\GetAlbumArt` and `App\Media\AlbumArtHandler\AbstractAlbumArtHandler`)
- **PHP:** `>= 8.3` (tested on PHP `8.3` and `8.4` in CI)
- **Extensions:** `json` (standard in AzuraCast)

---

## License

Released under the [MIT License](LICENSE). Copyright (c) 2026 Andoru Ray (`h20ray`).
