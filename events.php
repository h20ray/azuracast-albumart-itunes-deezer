<?php

declare(strict_types=1);

use App\CallableEventDispatcherInterface;
use App\Event\Media\GetAlbumArt;
use Plugin\AlbumartItunesDeezer\DeezerAlbumArtHandler;
use Plugin\AlbumartItunesDeezer\ItunesAlbumArtHandler;

// AzuraCast built-in priorities: LastFmAlbumArtHandler (10), MusicBrainzAlbumArtHandler (-10).
return static function (CallableEventDispatcherInterface $dispatcher): void {
    $dispatcher->addServiceListener(GetAlbumArt::class, ItunesAlbumArtHandler::class, 20);
    $dispatcher->addServiceListener(GetAlbumArt::class, DeezerAlbumArtHandler::class, 15);
};
