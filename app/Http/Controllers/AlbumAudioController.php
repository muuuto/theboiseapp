<?php

namespace App\Http\Controllers;

use App\Models\Listing;
use App\Support\AlbumAudio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// The album's audio clip, only for the people in the album (and admins, like the album page).
// A file response: the browser can ask for a part of it, so the player can jump ahead
class AlbumAudioController extends Controller
{
    public function show(Request $request, Listing $listing)
    {
        $user = $request->user();
        $member = $listing->listingUser()->where('user_id', $user->id)->exists();
        abort_if(! $member && $user->isAdmin != 1, 403, 'Unauthorized Action');
        abort_unless($listing->audio_path, 404);

        $extension = pathinfo($listing->audio_path, PATHINFO_EXTENSION);

        // A file response is public unless told otherwise: private, only the listener's browser keeps it
        return response()->file(Storage::disk(AlbumAudio::DISK)->path($listing->audio_path), [
            'Content-Type' => $listing->audio_mime,
            'Content-Disposition' => 'inline; filename="' . (Str::slug($listing->audio_title) ?: 'audio') . ($extension ? ".{$extension}" : '') . '"',
        ])->setPrivate()->setMaxAge(3600);
    }
}
