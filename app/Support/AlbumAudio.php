<?php

namespace App\Support;

use App\Models\Listing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// The album's optional audio clip (a song, a recording made there). Private like the album: the
// file is on the local disk and only plays through /listings/{id}/audio, for the album's people
class AlbumAudio
{
    public const DISK = 'local';

    // The code can reach the server before its migration runs
    public static function ready(): bool
    {
        static $ready;

        return $ready ??= Schema::hasColumn('listings', 'audio_path');
    }

    // From the album form: a new file (replaces the old one), "remove", or just a new title.
    // false when the new file couldn't be saved (e.g. the disk is full): the album keeps its old audio
    public static function apply(Request $request, Listing $listing): bool
    {
        if (! self::ready()) {
            return true;
        }

        $title = trim((string) $request->input('audioTitle'));

        if ($request->hasFile('audio')) {
            $file = $request->file('audio');
            // The new file first: the old one goes only once the new one is safely stored
            $path = $file->store("album-audio/{$listing->id}", self::DISK);
            if (! $path) {
                report(new \RuntimeException("Album {$listing->id}: the audio couldn't be stored"));

                return false;
            }
            self::deleteFile($listing);
            $listing->forceFill([
                'audio_path' => $path,
                'audio_title' => $title ?: Str::limit(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 150, ''),
                'audio_mime' => $file->getMimeType() ?? 'application/octet-stream',
                'audio_size' => $file->getSize(),
            ]);
        } elseif ($listing->audio_path && $request->boolean('removeAudio')) {
            self::deleteFile($listing);
            $listing->forceFill(['audio_path' => null, 'audio_title' => null, 'audio_mime' => null, 'audio_size' => null]);
        } elseif ($listing->audio_path && $title !== '') {
            $listing->forceFill(['audio_title' => $title]);
        }

        if ($listing->isDirty()) {
            $listing->save();
        }

        return true;
    }

    // For the album page and form: null when the album has no audio. Browsers keep the file for an
    // hour, so the address changes with the file (its stored name is new on every upload)
    public static function props(Listing $listing): ?array
    {
        return $listing->audio_path
            ? ['title' => $listing->audio_title, 'url' => "/listings/{$listing->id}/audio?v=" . substr(pathinfo($listing->audio_path, PATHINFO_FILENAME), 0, 8)]
            : null;
    }

    private static function deleteFile(Listing $listing): void
    {
        if ($listing->audio_path) {
            Storage::disk(self::DISK)->delete($listing->audio_path);
        }
    }
}
