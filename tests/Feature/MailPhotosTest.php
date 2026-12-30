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

    public function test_emails_for_the_albums_of_others_do_not_ask_the_nas(): void
    {
        $annas = $this->albumOf($this->anna, 'Album di Anna');

        AlbumNotices::newAlbum($annas, [$this->admin], $this->anna);

        $this->assertPlainEmail();
        $this->assertSame([], $this->asked);
    }

    public function test_not_for_who_has_their_own_photos_link(): void
    {
        ListingUser::where('user_id', $this->anna->id)->update(['custom_album_link' => 'https://photos.example/anna']);

        AlbumNotices::newAlbum($this->album, [$this->anna], $this->admin);

        $this->assertPlainEmail();
        $this->assertSame([], $this->asked);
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

    private function assertPlainEmail(string $case = ''): void
    {
        $this->assertCount(1, $this->sentMessages(), $case);
        $this->assertCount(0, $this->photosIn($this->sentMessages()->first()), $case);
        $this->assertStringNotContainsString('cid:', $this->sentMessages()->first()->getOriginalMessage()->getHtmlBody(), $case);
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

            return $request->url() === self::NAS . '/album' ? $list() : $photo($request->url());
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
