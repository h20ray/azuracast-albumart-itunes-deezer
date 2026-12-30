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

    $attachLogger = static function (object $handler, ContainerInterface $di): void {
        if (!method_exists($handler, 'setLogger')) {
            return;
        }

        $loggerClass = 'Monolog\\Logger';
        $logger = null;

        if (class_exists($loggerClass) && $di->has($loggerClass)) {
            $logger = $di->get($loggerClass);
        } elseif ($di->has(LoggerInterface::class)) {
            $logger = $di->get(LoggerInterface::class);
        }

        if ($logger === null) {
            return;
        }

        if (class_exists($loggerClass) && !$logger instanceof $loggerClass) {
            return;
        }

        if ($logger instanceof LoggerInterface) {
            $handler->setLogger($logger);
        }
    };

    return [
        Config::class => static fn (): Config => Config::fromEnv(),

        TrackMatcher::class => static fn (ContainerInterface $di): TrackMatcher => new TrackMatcher(
            $di->get(Config::class)
        ),

        ItunesAlbumArtHandler::class => static function (ContainerInterface $di) use ($attachLogger): ItunesAlbumArtHandler {
            $handler = new ItunesAlbumArtHandler(
                $di->get(Client::class),
                $di->get(Config::class),
                $di->get(TrackMatcher::class)
            );
            $attachLogger($handler, $di);

            return $handler;
        },

        DeezerAlbumArtHandler::class => static function (ContainerInterface $di) use ($attachLogger): DeezerAlbumArtHandler {
            $handler = new DeezerAlbumArtHandler(
                $di->get(Client::class),
                $di->get(Config::class),
                $di->get(TrackMatcher::class)
            );
            $attachLogger($handler, $di);

            return $handler;
        },
    ];
