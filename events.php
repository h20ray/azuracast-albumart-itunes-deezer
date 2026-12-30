<?php

declare(strict_types=1);

use App\CallableEventDispatcherInterface;
use App\Event\Media\GetAlbumArt;
use Plugin\AlbumartItunesDeezer\DeezerAlbumArtHandler;
use Plugin\AlbumartItunesDeezer\ItunesAlbumArtHandler;

// AzuraCast built-in priorities: LastFmAlbumArtHandler (10), MusicBrainzAlbumArtHandler (-10).
return static function (CallableEventDispatcherInterface $dispatcher): void {
    $dispatcher->addCallableListener(
        GetAlbumArt::class,
        ItunesAlbumArtHandler::class,
        priority: 20
    );
    $dispatcher->addCallableListener(
        GetAlbumArt::class,
        DeezerAlbumArtHandler::class,
        priority: 15
    );
};
