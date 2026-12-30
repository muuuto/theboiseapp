<?php

namespace App\Support;

use App\Models\Listing;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

// "New album" for the people in it: phone notification and email, as each one prefers. Sent when
// the album is posted, and by hand from the maintenance page for who was added later
class AlbumNotices
{
    public static function newAlbum(Listing $listing, iterable $recipients, User $poster): void
    {
        Notify::push($recipients, 'album', fn () => [
            'title' => __('New album: :title', ['title' => $listing->title]),
            'body' => __(':name posted it. Have a look!', ['name' => $poster->name]),
            'url' => '/listings/' . $listing->id,
            'tag' => 'album-' . $listing->id,
            'image' => Media::url($listing->logo),
        ]);
        $photos = new MailPhotos();
        foreach ($recipients as $user) {
            if (! Notify::wants($user, 'album', 'email')) {
                continue;
            }
            $email_data = array(
                'name' => $user['name'],
                'email' => $user['email'],
                'albumTitle' => $listing->title,
                'listing' => $listing,
                'postedBy' => $poster->name,
                'photos' => $photos->for($listing, $user),
            );
            Locale::for($user, fn () => Mail::send('/mails/new_album', $email_data, function ($message) use ($email_data) {
                $message->to($email_data['email'], $email_data['name'])
                    ->subject(__('New album :title added to theboise.it', ['title' => $email_data['albumTitle']]))
                    ->from('info@theboise.it', 'TheBoise');
            }));
        }
    }
}
