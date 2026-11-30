<?php

namespace Tests\Feature;

use App\Models\AlbumEvent;
use App\Models\Listing;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\PushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

// The "new album" notice sent by hand from the maintenance page, for people added to an album
// after it was posted. Reads what the "array" mailer really sent (Mail::send with a view)
class AlbumNoticeTest extends TestCase
{
    use RefreshDatabase;

    private array $pushed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $pushed = &$this->pushed;
        $this->app->instance(PushSender::class, new class($pushed) extends PushSender {
            public function __construct(private array &$pushed) {}

            public function send(Collection $subscriptions, array $payload): array
            {
                foreach ($subscriptions as $subscription) {
                    $this->pushed[$subscription->user_id][] = $payload['title'];
                }

                return [];
            }
        });
    }

    public function test_the_people_picked_get_the_new_album_email_and_notification(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Muto']);
        $zecca = User::factory()->create(['name' => 'Zecca']);
        $anna = User::factory()->create(['name' => 'Anna']);
        $sara = User::factory()->create(['name' => 'Sara', 'notification_settings' => ['album' => ['email' => false, 'push' => true]]]);
        $outsider = User::factory()->create();
        $album = Listing::factory()->create(['title' => 'Sicilia 2026', 'user_id' => $zecca->id]);
        $album->users()->attach([$zecca->id => ['seen' => true], $anna->id => ['seen' => false], $sara->id => ['seen' => false]]);
        PushSubscription::create(['user_id' => $sara->id, 'endpoint' => 'https://fcm.googleapis.com/sara', 'endpoint_hash' => hash('sha256', 'sara'), 'public_key' => 'k', 'auth_token' => 'a']);

        // The page lists the album with who's in it and who hasn't opened it yet
        $this->actingAs($admin)->get('/admin/maintenance')->assertInertia(fn ($page) => $page
            ->where('albumNotice.albums.0.title', 'Sicilia 2026')
            ->where('albumNotice.albums.0.people', fn ($people) => collect($people)->firstWhere('id', $anna->id)['seen'] === false
                && collect($people)->firstWhere('id', $zecca->id)['seen'] === true));

        // Someone not in the album is skipped
        $this->actingAs($admin)->post('/admin/maintenance/album-notice', ['listingId' => $album->id, 'people' => [$anna->id, $sara->id, $outsider->id]])
            ->assertSessionHas('message', 'New album notice sent to 2 people');

        // Anna by email ("Zecca posted", like when it was posted), Sara only on the phone (her choice)
        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertSame([$anna->email], $sent->map(fn ($message) => $message->getEnvelope()->getRecipients()[0]->getAddress())->all());
        $this->assertStringContainsString('Zecca posted a new album', $sent->first()->getOriginalMessage()->getHtmlBody());
        $this->assertSame(['New album: Sicilia 2026'], $this->pushed[$sara->id]);

        // In the album history
        $event = AlbumEvent::where('action', 'notified')->sole();
        $this->assertSame(['Anna', 'Sara'], $event->details['people']);
        $this->assertSame($admin->id, $event->user_id);
    }

    public function test_only_admins_and_only_people_in_the_album(): void
    {
        $member = User::factory()->create();
        $album = Listing::factory()->create();
        $album->users()->attach($member->id);

        $this->actingAs($member)->post('/admin/maintenance/album-notice', ['listingId' => $album->id, 'people' => [$member->id]])->assertForbidden();

        $admin = User::factory()->admin()->create();
        $outsider = User::factory()->create();
        $this->actingAs($admin)->post('/admin/maintenance/album-notice', ['listingId' => $album->id, 'people' => [$outsider->id]])->assertSessionHasErrors('people');
        $this->assertSame(0, app('mailer')->getSymfonyTransport()->messages()->count());
    }
}
