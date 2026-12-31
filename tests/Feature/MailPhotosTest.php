<?php

namespace Tests\Feature;

use App\Models\Listing;
use App\Models\ListingUser;
use App\Models\User;
use App\Support\AlbumNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Symfony\Component\Mime\Part\DataPart;
use Tests\TestCase;

// Three small photos from the NAS under the cover, in the "new album" and "on this day" emails.
// Only for the albums posted by an admin; in every other case the emails are the usual ones
class MailPhotosTest extends TestCase
{
    use RefreshDatabase;

    private const NAS = 'https://nas.example.ts.net/album-photos';

    private User $admin;
    private User $anna;
    private Listing $album;
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Storage::fake('public');
        Storage::fake('local');
        Storage::disk('public')->put('logos/cover.jpg', $this->image(800, 600));
        config(['services.nas_photos' => ['url' => self::NAS, 'secret' => 'the-secret', 'albums' => null]]);
        $this->admin = User::factory()->admin()->create();
        $this->anna = User::factory()->create();
        $this->album = $this->albumOf($this->admin, 'Sicilia');
        $this->nas();
    }

    public function test_new_album_email_has_the_cover_and_three_small_photos(): void
    {
        $zecca = User::factory()->create();
        $this->album->users()->attach($zecca);

        AlbumNotices::newAlbum($this->album, [$this->anna, $zecca], $this->admin);

        $this->assertCount(2, $this->sentMessages());
        foreach ($this->sentMessages() as $message) {
            $html = $message->getOriginalMessage()->getHtmlBody();
            $this->assertStringContainsString('/mail/cover/' . $this->album->id, $html);
            $photos = $this->photosIn($message);
            $this->assertCount(3, $photos);
            foreach ($photos as $photo) {
                $this->assertSame('inline', $photo->getDisposition());
                $this->assertEquals([360, 360, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($photo->getBody()), 0, 3));
            }
            // Inside the email, not links that would expire
            $this->assertSame(3, substr_count($html, 'src="cid:'));
            $this->assertStringNotContainsString('nas.example', $html);
        }
        // Asked once, not for each person: the list and its three photos
        $this->assertCount(4, $this->asked);
    }

    public function test_on_this_day_has_them_for_the_admins_albums_only(): void
    {
        $annas = $this->albumOf($this->anna, 'Album di Anna');

        $this->artisan('notifications:anniversaries')->assertSuccessful();

        $message = $this->sentMessages()->first(fn ($message) => $message->getEnvelope()->getRecipients()[0]->getAddress() === $this->anna->email);
        $html = $message->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('/listings/' . $annas->id, $html);
        $this->assertStringContainsString('/mail/cover/' . $this->album->id, $html);
        $this->assertCount(3, $this->photosIn($message));
        $this->assertStringNotContainsString("photo-{$annas->id}-", $html);
        // Two people get the email, the NAS is asked once
        $this->assertCount(2, $this->sentMessages());
        $this->assertCount(4, $this->asked);
    }

    public function test_on_this_day_has_them_for_every_admin_album(): void
    {
        $albums = [$this->album, $this->albumOf($this->admin, 'Praga'), $this->albumOf($this->admin, 'Capodanno'), $this->albumOf($this->admin, 'Roma')];
        $annas = $this->albumOf($this->anna, 'Album di Anna');

        $this->artisan('notifications:anniversaries')->assertSuccessful();

        $this->assertCount(2, $this->sentMessages());
        foreach ($this->sentMessages() as $message) {
            $this->assertPhotosOf($albums, $message);
            $this->assertStringContainsString('/listings/' . $annas->id, $message->getOriginalMessage()->getHtmlBody());
        }
        // Once per album, not per person: the list and its three photos
        $this->assertCount(16, $this->asked);
    }

    // The NAS is on a home connection: one slow answer must not cost the other albums their photos
    public function test_a_slow_moment_of_the_nas_does_not_leave_albums_without_photos(): void
    {
        $albums = [$this->album, $this->albumOf($this->admin, 'Praga'), $this->albumOf($this->admin, 'Roma')];
        $ok = fn () => Http::response(['status' => 'ok', 'photos' => [$this->photo('a'), $this->photo('b'), $this->photo('c')]]);
        $image = fn () => Http::response($this->image(1440, 1080));
        foreach ([
            'album list times out' => fn () => [$this->failingOn(2, $ok, fn () => throw new ConnectionException('timeout')), null],
            'Immich not available' => fn () => [$this->failingOn(2, $ok, fn () => Http::response(['error' => 'x'], 502)), null],
            'a photo times out' => fn () => [null, $this->failingOn(4, $image, fn () => throw new ConnectionException('timeout'))],
            'a photo fails' => fn () => [null, $this->failingOn(5, $image, fn () => Http::response('', 502))],
        ] as $case => $answers) {
            cache()->flush();
            app('mailer')->getSymfonyTransport()->flush();
            $this->nas(...$answers());

            $this->artisan('notifications:anniversaries')->assertSuccessful();

            $this->assertCount(2, $this->sentMessages(), $case);
            foreach ($this->sentMessages() as $message) {
                $this->assertPhotosOf($albums, $message, $case);
            }
        }
    }

    public function test_with_the_nas_off_the_emails_do_not_wait_long(): void
    {
        $this->albumOf($this->admin, 'Praga');
        $this->albumOf($this->admin, 'Roma');
        $this->nas(fn () => throw new ConnectionException('timeout'));

        $this->artisan('notifications:anniversaries')->assertSuccessful();

        $this->assertCount(2, $this->sentMessages());
        foreach ($this->sentMessages() as $message) {
            $this->assertPhotosOf([], $message);
        }
        // Three tries for the first album, one for each of the others
        $this->assertCount(5, $this->asked);
        // The album pages are not affected by what happens in the emails
        $this->assertFalse(cache()->has('nas-photos-offline'));
    }

    // A page opened a moment before, with the NAS slow, must not switch off the email's photos
    public function test_the_pause_of_the_album_pages_does_not_apply_to_the_emails(): void
    {
        cache()->put('nas-photos-offline', true, 60);

        $this->artisan('notifications:anniversaries')->assertSuccessful();

        foreach ($this->sentMessages() as $message) {
            $this->assertPhotosOf([$this->album], $message);
        }
    }

    public function test_an_album_missing_from_immich_does_not_affect_the_others(): void
    {
        $praga = $this->albumOf($this->admin, 'Praga');
        $roma = $this->albumOf($this->admin, 'Roma');
        $titles = [];
        $this->nas(function ($request) use (&$titles) {
            $titles[] = $request['title'];

            return Http::response($request['title'] === 'Praga'
                ? ['status' => 'no_album', 'photos' => []]
                : ['status' => 'ok', 'photos' => [$this->photo('a'), $this->photo('b'), $this->photo('c')]]);
        });

        $this->artisan('notifications:anniversaries')->assertSuccessful();

        foreach ($this->sentMessages() as $message) {
            $this->assertPhotosOf([$this->album, $roma], $message);
            $this->assertStringContainsString('/mail/cover/' . $praga->id, $message->getOriginalMessage()->getHtmlBody());
        }
        // A title Immich doesn't have isn't asked again
        $this->assertSame(['Sicilia', 'Praga', 'Roma'], $titles);
    }

    public function test_emails_for_the_albums_of_others_do_not_ask_the_nas(): void
    {
        $annas = $this->albumOf($this->anna, 'Album di Anna');

        AlbumNotices::newAlbum($annas, [$this->admin], $this->anna);

        $this->assertPlainEmail();
        $this->assertSame([], $this->asked);
    }

    public function test_also_for_who_has_their_own_photos_link(): void
    {
        ListingUser::where('listing_id', $this->album->id)->update(['custom_album_link' => 'https://photos.example/own']);

        $this->artisan('notifications:anniversaries')->assertSuccessful();
        AlbumNotices::newAlbum($this->album, [$this->anna], $this->admin);

        $this->assertCount(3, $this->sentMessages());
        foreach ($this->sentMessages() as $message) {
            $this->assertPhotosOf([$this->album], $message);
        }
    }

    public function test_the_email_leaves_anyway_when_the_photos_do_not_arrive(): void
    {
        foreach ([
            'NAS off' => ['list' => fn () => throw new ConnectionException('timeout')],
            'no such album' => ['list' => fn () => Http::response(['status' => 'no_album', 'photos' => []])],
            'too few photos' => ['list' => fn () => Http::response(['status' => 'ok', 'photos' => [$this->photo('a'), $this->photo('b')]])],
            'one photo fails' => ['photo' => fn (string $url) => str_contains($url, '/b/') ? Http::response('', 502) : Http::response($this->image(1440, 1080))],
            'NAS goes off half way' => ['photo' => fn () => throw new ConnectionException('timeout')],
            'not an image' => ['photo' => fn () => Http::response('<html>')],
        ] as $case => $answers) {
            cache()->flush();
            $this->sentMessages()->isEmpty() || app('mailer')->getSymfonyTransport()->flush();
            $this->nas(...$answers);

            AlbumNotices::newAlbum($this->album, [$this->anna], $this->admin);

            $this->assertPlainEmail($case);
        }
    }

    public function test_the_sample_email_shows_the_album_being_tried(): void
    {
        $this->albumOf($this->admin, 'Newer')->update(['dateFrom' => now()->format('Y-m-d'), 'dateTo' => now()->format('Y-m-d')]);
        config(['services.nas_photos.albums' => (string) $this->album->id]);

        foreach (['new_album', 'anniversary_reminder'] as $i => $template) {
            $this->actingAs($this->admin)->post('/admin/maintenance/test-email', ['template' => $template])->assertSessionHasNoErrors();
            $this->assertCount(3, $this->photosIn($this->sentMessages()[$i]), $template);
        }
    }

    public function test_the_on_this_day_sample_has_the_three_newest_albums(): void
    {
        $albums = [];
        foreach ([1, 2, 3, 4] as $daysAgo) {
            $day = now()->subDays($daysAgo)->format('Y-m-d');
            $albums[$daysAgo] = $this->albumOf($this->admin, "Album {$daysAgo}");
            $albums[$daysAgo]->update(['dateFrom' => $day, 'dateTo' => $day]);
        }

        $this->actingAs($this->admin)->post('/admin/maintenance/test-email', ['template' => 'anniversary_reminder'])->assertSessionHasNoErrors();

        $message = $this->sentMessages()->sole();
        $this->assertPhotosOf([$albums[1], $albums[2], $albums[3]], $message);
        $this->assertStringNotContainsString('/listings/' . $albums[4]->id . '"', $message->getOriginalMessage()->getHtmlBody());
    }

    private function assertPlainEmail(string $case = ''): void
    {
        $this->assertCount(1, $this->sentMessages(), $case);
        $this->assertCount(0, $this->photosIn($this->sentMessages()->first()), $case);
        $this->assertStringNotContainsString('cid:', $this->sentMessages()->first()->getOriginalMessage()->getHtmlBody(), $case);
    }

    // Three photos for each of these albums, each one shown in its place, and no others
    private function assertPhotosOf(array $albums, $message, string $case = ''): void
    {
        $sent = $message->getOriginalMessage();
        $parts = $this->photosIn($message);
        $names = array_map(fn (DataPart $part) => $part->getFilename(), $parts);
        $expected = collect($albums)->flatMap(fn (Listing $album) => array_map(fn ($i) => "photo-{$album->id}-{$i}.jpg", [1, 2, 3]))->all();
        $this->assertEqualsCanonicalizing($expected, $names, $case);
        foreach ($parts as $part) {
            $this->assertStringContainsString('cid:' . $part->getContentId(), $sent->getHtmlBody(), $case);
        }
    }

    // Answers well, except the nth time
    private function failingOn(int $nth, callable $good, callable $bad): callable
    {
        $times = 0;

        return function () use (&$times, $nth, $good, $bad) {
            return ++$times === $nth ? $bad() : $good();
        };
    }

    private function sentMessages(): Collection
    {
        return app('mailer')->getSymfonyTransport()->messages();
    }

    private function photosIn($message): array
    {
        return array_values(array_filter($message->getOriginalMessage()->getAttachments(), fn (DataPart $part) => $part->getMediaType() === 'image'));
    }

    private function albumOf(User $poster, string $title): Listing
    {
        $day = now()->subYears(3)->format('Y-m-d');
        $album = Listing::factory()->create(['user_id' => $poster->id, 'title' => $title, 'dateFrom' => $day, 'dateTo' => $day, 'logo' => 'logos/cover.jpg']);
        $album->users()->attach([$this->admin->id, $this->anna->id]);
        // Active on the site: the daily memories are only for them
        foreach ([$this->admin, $this->anna] as $user) {
            $this->makeActive($user);
        }

        return $album;
    }

    private function nas(?callable $list = null, ?callable $photo = null): void
    {
        $list ??= fn () => Http::response(['status' => 'ok', 'photos' => [$this->photo('a'), $this->photo('b'), $this->photo('c')]]);
        $photo ??= fn (string $url) => Http::response(str_contains($url, '/b/') ? $this->image(1080, 1440) : $this->image(1440, 1080));
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request) use ($list, $photo) {
            $this->asked[] = $request->url();

            return $request->url() === self::NAS . '/album' ? $list($request) : $photo($request->url());
        });
    }

    private function photo(string $id): array
    {
        return ['preview' => "/photo/{$id}/preview/1/sig", 'thumbnail' => "/photo/{$id}/thumbnail/1/sig", 'width' => 1600, 'height' => 1200];
    }

    private function image(int $width, int $height): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor($width, $height));

        return ob_get_clean();
    }
}
