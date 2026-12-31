<?php

namespace App\Support;

use App\Models\Listing;
use App\Models\ListingUser;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// A few random photos of an album, straight from Immich on Matteo's NAS (nas/album-photos in this
// repo): the site asks for them by title and gets temporary links, which the browser opens. No
// photo is stored here. Three of them also go in the emails (MailPhotos). Only for the albums posted
// by an admin: the others' photos aren't on the NAS. When the NAS is off, or it has no such album,
// the page is simply without the slideshow
class AlbumPhotos
{
    public const SLIDESHOW = 12;
    private const OFFLINE = 'nas-photos-offline';

    // Settings in .env: without them everything works as before. NAS_PHOTOS_ALBUMS (album numbers)
    // limits it to those albums, to try it
    public static function enabledFor(Listing $listing): bool
    {
        if (! config('services.nas_photos.url') || ! config('services.nas_photos.secret')) {
            return false;
        }
        $only = self::triedOn();

        return (! $only || in_array((int) $listing->id, $only, true)) && $listing->user?->isAdmin == 1;
    }

    // The album numbers in NAS_PHOTOS_ALBUMS; none = every album posted by an admin
    public static function triedOn(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) config('services.nas_photos.albums')))));
    }

    // Not for who has their own photos link: the random photos could include some left out for them.
    // Admins get them anyway, they see the whole album. Not for the demo account either
    public static function visibleTo(Listing $listing, User $viewer): bool
    {
        if ($viewer->is_demo || ! self::enabledFor($listing)) {
            return false;
        }

        return $viewer->isAdmin == 1
            || ! ListingUser::hasPersonalVersions()
            || ! $listing->listingUser()->where('user_id', $viewer->id)->whereNotNull('custom_album_link')->where('custom_album_link', '!=', '')->exists();
    }

    // ['status' => 'ok', 'photos' => [['preview' => url, 'thumbnail' => url, 'width', 'height'], …]]
    // status without photos: no_album, several_albums (same title), no_photos, offline, error
    // $pause: after a missed answer the NAS counts as off for a minute. Right for the pages, not for
    // the emails: one slow answer would leave all the albums after it without photos
    public static function random(Listing $listing, int $count = self::SLIDESHOW, bool $pause = true): array
    {
        // The NAS was off a moment ago: don't make every visitor wait for it
        if ($pause && Cache::has(self::OFFLINE)) {
            return self::none('offline');
        }

        $base = rtrim(config('services.nas_photos.url'), '/');
        try {
            $response = Http::withToken(config('services.nas_photos.secret'))->acceptJson()
                ->connectTimeout(4)->timeout(12)
                ->post($base . '/album', [
                    'title' => $listing->title,
                    'from' => $listing->dateFrom,
                    'to' => $listing->dateTo,
                    'count' => $count,
                ]);
        } catch (ConnectionException) {
            if ($pause) {
                Cache::put(self::OFFLINE, true, 60);
            }

            return self::none('offline');
        }
        if (! $response->successful()) {
            return self::none($response->status() === 401 ? 'error' : 'offline');
        }

        $photos = collect($response->json('photos'))
            ->filter(fn ($photo) => self::isPhotoPath($photo['preview'] ?? null) && self::isPhotoPath($photo['thumbnail'] ?? null))
            ->map(fn ($photo) => [
                'preview' => $base . $photo['preview'],
                'thumbnail' => $base . $photo['thumbnail'],
                'width' => (int) ($photo['width'] ?? 0) ?: null,
                'height' => (int) ($photo['height'] ?? 0) ?: null,
            ])->values()->all();
        $status = $response->json('status');

        return $photos ? ['status' => 'ok', 'photos' => $photos] : self::none(in_array($status, ['no_album', 'several_albums', 'no_photos'], true) ? $status : 'error');
    }

    private static function none(string $status): array
    {
        return ['status' => $status, 'photos' => []];
    }

    private static function isPhotoPath(mixed $path): bool
    {
        return is_string($path) && preg_match('#^/photo/[\w/-]+$#', $path) === 1;
    }
}
