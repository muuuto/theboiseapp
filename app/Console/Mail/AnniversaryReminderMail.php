<?php

namespace App\Console\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\User;
use App\Support\MailPhotos;
use Illuminate\Support\Collection; 

class AnniversaryReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public $user;
    public $listings;
    public $albumPhotos; // album id => small photos (MailPhotos)

    public function __construct(User $user, Collection $listings, ?MailPhotos $photos = null)
    {
        $this->user = $user;
        $this->listings = $listings;
        $photos ??= new MailPhotos();
        $this->albumPhotos = $listings->mapWithKeys(fn ($listing) => [$listing->id => $photos->for($listing, $user)])->all();
    }

    public function build()
    {
        return $this
            ->subject(__('On this day, many years ago'))
            ->from('info@theboise.it', 'TheBoise')
            ->view('mails.anniversary_reminder');
    }
}
