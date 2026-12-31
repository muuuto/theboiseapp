<?php

namespace App\Support;

use App\Console\Mail\AnniversaryReminderMail;
use App\Console\Mail\BirthdayReminderMail;
use App\Console\Mail\ListingReminderMail;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

// Every email with sample data, to see how it looks: from the maintenance page (to the admin)
// or with "php artisan mails:preview". Nothing is saved and nobody else receives anything
class MailSamples
{
    public const TEMPLATES = [
        'new_album' => 'New album',
        'album_posted' => 'Album posted by a member (to the admins)',
        'new_comment' => 'New comment on an album',
        'anniversary_reminder' => 'On this day (memories)',
        'listing_reminder' => 'Albums not opened yet',
        'birthday_reminder' => 'Happy birthday',
        'new_comment_post' => 'New comment on a forum post',
        'notify_post' => 'Forum post shared with everyone',
        'new_post' => 'New forum post (to the admin)',
        'expense_added' => 'Shared expenses: new expense',
        'expense_payment' => 'Shared expenses: payment recorded',
        'wrapped' => 'Your yearly Wrapped',
        'trip_notice' => 'Trips: invitation, dates, reminders',
        'welcome_email' => 'Welcome',
        'user_registered' => 'New user (to the admin)',
        'reset_password' => 'Password reset',
        'backup' => 'Database backup (without the file)',
    ];

    // $user is who the email pretends to be for: their name and their albums
    public static function send(string $template, string $to, User $user): void
    {
        $listings = self::albums($user, $template === 'anniversary_reminder' ? 3 : 2);
        $album = $listings->first();
        $comment = '<p>What a trip! 😄<br>Who has the photos of the last evening?</p>';

        $mailable = match ($template) {
            'anniversary_reminder' => new AnniversaryReminderMail($user, $listings),
            'listing_reminder' => new ListingReminderMail($user, $listings),
            'birthday_reminder' => new BirthdayReminderMail($user, 'italian', 'Tanti auguri di buon compleanno', 30),
            default => null,
        };
        if ($mailable) {
            Mail::to($to)->send($mailable);

            return;
        }

        [$subject, $data] = match ($template) {
            'new_album' => ['New album ' . $album->title . ' added to theboise.it', ['name' => $user->name, 'albumTitle' => $album->title, 'listing' => $album, 'postedBy' => 'Zecca', 'photos' => (new MailPhotos())->for($album, $user)]],
            'album_posted' => ['Zecca posted the album ' . $album->title . ' - theboise.it', ['name' => $user->name, 'postedBy' => 'Zecca', 'listing' => $album, 'peopleCount' => 6]],
            'new_comment' => ['New comment added to album ' . $album->title . ' inside theboise.it', ['name' => $user->name, 'commentOfUser' => 'Zecca', 'comment' => $comment, 'albumTitle' => $album->title, 'albumLink' => url('/listings/' . $album->id)]],
            'new_comment_post' => ['New comment added to post Pizza night - theboise.it', ['name' => $user->name, 'commentOfUser' => 'Zecca', 'comment' => "I'm in!\nBringing the beer", 'postTitle' => 'Pizza night', 'postLink' => url('/forum')]],
            'notify_post' => ['Check out this new post inside forum: Pizza night - theboise.it', ['name' => $user->name, 'postTitle' => 'Pizza night', 'postLink' => url('/forum')]],
            'new_post' => ['New post - theboise.it', ['name' => 'Pizza night', 'postLink' => url('/forum')]],
            'expense_added' => ['New expense in Sicilia 2026: Dinner at the beach - theboise.it', ['name' => $user->name, 'addedBy' => 'Zecca', 'description' => 'Dinner at the beach', 'total' => '€84.00', 'paidBy' => 'Zecca', 'yourShare' => '€21.00', 'date' => now()->format('j F Y'), 'groupName' => 'Sicilia 2026', 'link' => url('/expenses')]],
            'expense_payment' => ['Payment recorded in Sicilia 2026 - theboise.it', ['name' => $user->name, 'recordedBy' => 'Zecca', 'sentence' => 'Zecca paid you', 'amount' => '€20.00', 'date' => now()->format('j F Y'), 'groupName' => 'Sicilia 2026', 'link' => url('/expenses')]],
            'wrapped' => ['Your ' . now()->year . ' on TheBoise 🎁', ['name' => $user->name, 'link' => url('/wrapped'), 'wrapped' => [
                'year' => now()->year, 'albumCount' => 12, 'daysAway' => 38, 'km' => 8420,
                'countries' => collect([['flag' => '🇮🇹'], ['flag' => '🇪🇸'], ['flag' => '🇦🇱']]),
            ]]],
            'trip_notice' => ['Zecca invited you to Sicilia 2027 - theboise.it', ['name' => $user->name, 'heading' => 'Zecca invited you to Sicilia 2027',
                'text' => 'Vote the dates that work for you and see what to bring.', 'dates' => null, 'link' => url('/trips'), 'button' => 'Open the trip',
                'trip' => new \App\Models\Trip(['title' => 'Sicilia 2027', 'destination' => 'Palermo'])]],
            'welcome_email' => ['Welcome to theboise.it', ['name' => $user->name]],
            'user_registered' => ['New user - theboise.it', ['name' => 'Anna', 'email' => 'anna@example.com', 'note' => 'For Anna']],
            'reset_password' => ['Reset your theboise.it password', ['name' => $user->name, 'link' => url('/forgot-password'), 'minutes' => 60]],
            'backup' => ['TheBoise database backup ' . now()->format('Y-m-d'), ['file' => 'theboise-' . now()->format('Y-m-d') . '.sql.gz']],
        };

        Mail::send('mails.' . $template, $data, fn ($message) => $message->to($to)->subject('[Test] ' . $subject)->from('info@theboise.it', 'TheBoise'));
    }

    // The newest albums with a preview, the user's own if possible; a made-up one on an empty site
    private static function albums(User $user, int $count)
    {
        // While the NAS photos are tried on some albums, those come first: the samples show the photos
        $tried = AlbumPhotos::triedOn();
        $pick = fn ($query) => $query->whereNotNull('logo')
            ->when($tried, fn ($query) => $query->orderByRaw('listings.id in (' . implode(',', $tried) . ') desc'))
            ->latest('dateFrom')->take($count)->get();
        $own = $user->exists ? $pick($user->listing()) : collect();
        $listings = $own->isNotEmpty() ? $own : $pick(Listing::query());
        if ($listings->isEmpty()) {
            $listings = collect([new Listing(['id' => 0, 'title' => 'Sicilia 2026', 'location' => 'Palermo', 'dateFrom' => '2026-08-01', 'dateTo' => '2026-08-08'])]);
        }

        return $listings->values()->each(fn ($listing, $i) => $listing['diffInYears'] = $i + 1);
    }
}
