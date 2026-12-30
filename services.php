<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Plugin\AlbumartItunesDeezer\Config;
use Plugin\AlbumartItunesDeezer\DeezerAlbumArtHandler;
use Plugin\AlbumartItunesDeezer\ItunesAlbumArtHandler;
use Plugin\AlbumartItunesDeezer\TrackMatcher;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

// Support COMPOSER_PLUGIN_MODE=false (default in AzuraCast 0.24.x) without rebuilding vendor/autoload.php.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Plugin\\AlbumartItunesDeezer\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

return [
    Config::class => static fn (): Config => Config::fromEnv(),

    TrackMatcher::class => static fn (ContainerInterface $di): TrackMatcher => new TrackMatcher(
        $di->get(Config::class)
    ),

    ItunesAlbumArtHandler::class => static function (ContainerInterface $di): ItunesAlbumArtHandler {
        $handler = new ItunesAlbumArtHandler(
            $di->get(Client::class),
            $di->get(Config::class),
            $di->get(TrackMatcher::class)
        );

        if ($di->has(LoggerInterface::class)) {
            $logger = $di->get(LoggerInterface::class);
            if ($logger instanceof LoggerInterface) {
                $handler->setLogger($logger);
            }
        }

        return $handler;
    },

    DeezerAlbumArtHandler::class => static function (ContainerInterface $di): DeezerAlbumArtHandler {
        $handler = new DeezerAlbumArtHandler(
            $di->get(Client::class),
            $di->get(Config::class),
            $di->get(TrackMatcher::class)
        );

        if ($di->has(LoggerInterface::class)) {
            $logger = $di->get(LoggerInterface::class);
            if ($logger instanceof LoggerInterface) {
                $handler->setLogger($logger);
            }
        }

        return $handler;
    },
];
