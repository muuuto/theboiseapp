<?php

namespace App\Http\Controllers;

use App\Models\Listing;
use App\Support\AlbumPhotos;
use Illuminate\Http\Request;

// The random photos of the album page's slideshow, asked by the page once it's open (so a slow or
// switched-off NAS never slows the page down). For the people in the album and admins, like the page
class AlbumPhotosController extends Controller
{
    public function show(Request $request, Listing $listing)
    {
        $user = $request->user();
        $member = $listing->listingUser()->where('user_id', $user->id)->exists();
        abort_if(! $member && $user->isAdmin != 1, 403, 'Unauthorized Action');
        abort_unless(AlbumPhotos::visibleTo($listing, $user), 404);

        $result = AlbumPhotos::random($listing);

        // Why there are no photos is only for admins, to fix it
        return response()->json(['photos' => $result['photos']] + ($user->isAdmin == 1 ? ['status' => $result['status']] : []))
            ->header('Cache-Control', 'no-store, private');
    }
}
