<?php

namespace App\Support;

use App\Models\Listing;
use App\Models\User;
use GdImage;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

// Three small random photos under the album cover, in the "new album" and "on this day" emails.
// The links to the NAS stop working after a few hours, while an email is read days later: so the
// photos go inside the email itself, as small squares. Nothing is stored on the site, and without
// the NAS (or for the albums of who isn't an admin) the emails are the same as always
class MailPhotos
{
    public const COUNT = 3;
    private const SIZE = 360; // shown at about 180px: double, for sharp phone screens
    private const MAX_BYTES = 10_000_000;

    // Photos already asked for, by album: the same three for everyone who gets this email
    private array $albums = [];
    // The NAS never answered for an album: the next ones try once, not to wait for a NAS that's off
    private bool $silent = false;

    public function __construct(private int $tries = 2)
    {
    }

    // JPEG squares for this person's email: all three, or none
    public function for(Listing $listing, User $reader): array
    {
        if (! AlbumPhotos::visibleTo($listing, $reader)) {
            return [];
        }

        return $this->albums[$listing->id] ??= rescue(fn () => $this->load($listing), []);
    }

    // Each album is asked on its own, and again if the NAS was slow or a photo didn't arrive
    private function load(Listing $listing): array
    {
        $tries = $this->silent ? 1 : $this->tries;
        for ($try = 1; $try <= $tries; $try++) {
            if ($try > 1) {
                Sleep::for(2)->seconds();
            }
            ['status' => $status, 'photos' => $photos] = AlbumPhotos::random($listing, self::COUNT, pause: false);
            $this->silent = $status === 'offline' && ($this->silent || $try === $tries);
            if ($status === 'offline') {
                continue;
            }
            if (count($photos) < self::COUNT) {
                $status = $status === 'ok' ? 'too_few_photos' : $status;
                break; // asking again wouldn't change it
            }
            if ($squares = self::squares($photos)) {
                return $squares;
            }
            $status = 'photos_not_loaded';
        }
        Log::warning("Email without the NAS photos for album {$listing->id}: {$status}");

        return [];
    }

    private static function squares(array $photos): array
    {

        $answers = Http::pool(fn (Pool $pool) => array_map(
            fn ($photo) => $pool->connectTimeout(4)->timeout(10)->withoutRedirecting()->get($photo['preview']),
            array_slice($photos, 0, self::COUNT),
        ));
        $squares = array_filter(array_map(
            fn ($answer) => $answer instanceof Response && $answer->successful() ? self::square($answer->body()) : null,
            $answers,
        ));

        return count($squares) === self::COUNT ? array_values($squares) : [];
    }

    // The middle of the photo (a bit higher in vertical ones, where the faces are), as a JPEG
    private static function square(string $data): ?string
    {
        if ($data === '' || strlen($data) > self::MAX_BYTES) {
            return null;
        }
        $image = @imagecreatefromstring($data);
        if (! $image instanceof GdImage) {
            return null;
        }

        [$width, $height] = [imagesx($image), imagesy($image)];
        $side = min($width, $height);
        $square = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($square, 0, 0, imagecolorallocate($square, 255, 255, 255));
        imagecopyresampled($square, $image, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 3), self::SIZE, self::SIZE, $side, $side);
        ob_start();
        imagejpeg($square, null, 80);

        return ob_get_clean();
    }
}
