<?php

namespace Tests\Feature;

use App\Models\Listing;
use App\Models\ListingUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// The slideshow of random photos from the NAS: only on the albums posted by an admin, only for who
// can open the album, and nothing changes when the NAS is off or not set up
class AlbumPhotosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $anna;
    private Listing $album;
    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.nas_photos' => ['url' => 'https://nas.example.ts.net/album-photos/', 'secret' => 'the-secret', 'albums' => null]]);
        $this->admin = User::factory()->admin()->create();
        $this->anna = User::factory()->create();
        $this->album = Listing::factory()->create(['user_id' => $this->admin->id, 'title' => 'Sicilia 2026', 'dateFrom' => '2026-08-01', 'dateTo' => '2026-08-08']);
        $this->album->users()->attach([$this->admin->id, $this->anna->id]);
        $this->nasAnswers(['status' => 'ok', 'photos' => [$this->photo('a'), $this->photo('b')]]);
    }

    public function test_people_in_the_album_get_random_photos(): void
    {
        $this->assertSlideshow(true, $this->anna);
        // Opening the page doesn't wait for the NAS: the photos are asked afterwards
        $this->assertSame(0, $this->calls);

        $this->actingAs($this->anna)->getJson($this->url())->assertOk()
            ->assertExactJson(['photos' => [
                ['preview' => 'https://nas.example.ts.net/album-photos/photo/a/preview/1/sig', 'thumbnail' => 'https://nas.example.ts.net/album-photos/photo/a/thumbnail/1/sig', 'width' => 1600, 'height' => 1200],
                ['preview' => 'https://nas.example.ts.net/album-photos/photo/b/preview/1/sig', 'thumbnail' => 'https://nas.example.ts.net/album-photos/photo/b/thumbnail/1/sig', 'width' => 1600, 'height' => 1200],
            ]])
            ->assertHeader('Cache-Control', 'no-store, private');

        Http::assertSent(fn ($request) => $request->url() === 'https://nas.example.ts.net/album-photos/album'
            && $request->hasHeader('Authorization', 'Bearer the-secret')
            && $request->data() === ['title' => 'Sicilia 2026', 'from' => '2026-08-01', 'to' => '2026-08-08', 'count' => 12]);
    }

    public function test_only_who_can_open_the_album(): void
    {
        $this->getJson($this->url())->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($this->url())->assertForbidden();
        $this->assertSame(0, $this->calls);

        // Admins can look at any album
        $this->actingAs(User::factory()->admin()->create())->getJson($this->url())->assertOk();
    }

    public function test_albums_of_other_members_stay_as_they_are(): void
    {
        $this->album->update(['user_id' => $this->anna->id]);

        foreach ([$this->anna, $this->admin] as $user) {
            $this->assertSlideshow(false, $user);
            $this->actingAs($user)->getJson($this->url())->assertNotFound();
        }
        $this->assertSame(0, $this->calls);
    }

    public function test_off_until_it_is_set_up(): void
    {
        config(['services.nas_photos.secret' => null]);
        $this->assertSlideshow(false, $this->anna);
        $this->actingAs($this->anna)->getJson($this->url())->assertNotFound();
        $this->assertSame(0, $this->calls);
    }

    public function test_can_be_tried_on_some_albums_only(): void
    {
        config(['services.nas_photos.albums' => '999, ' . ($this->album->id + 1)]);
        $this->assertSlideshow(false, $this->anna);

        config(['services.nas_photos.albums' => "999, {$this->album->id}"]);
        $this->assertSlideshow(true, $this->anna);
    }

    public function test_not_for_who_has_their_own_photos_link(): void
    {
        $zecca = User::factory()->create();
        $this->album->users()->attach($zecca);
        ListingUser::where('user_id', $zecca->id)->update(['custom_album_link' => 'https://photos.example/zecca']);
        ListingUser::where('user_id', $this->anna->id)->update(['custom_description' => '<p>Just another text</p>']);

        $this->assertSlideshow(false, $zecca);
        $this->actingAs($zecca)->getJson($this->url())->assertNotFound();
        $this->assertSlideshow(true, $this->anna);
    }

    // Admins see the whole album anyway: their own link hides nothing from them
    public function test_admins_have_it_even_with_their_own_photos_link(): void
    {
        ListingUser::where('listing_id', $this->album->id)->update(['custom_album_link' => 'https://photos.example/own']);

        $this->assertSlideshow(true, $this->admin);
        $this->actingAs($this->admin)->getJson($this->url())->assertOk();
        $this->assertSlideshow(false, $this->anna);
        $this->actingAs($this->anna)->getJson($this->url())->assertNotFound();
    }

    public function test_not_for_the_demo_account(): void
    {
        $demo = User::factory()->create(['is_demo' => true]);
        $this->album->users()->attach($demo);

        $this->assertSlideshow(false, $demo);
        $this->actingAs($demo)->getJson($this->url())->assertNotFound();
    }

    public function test_only_admins_read_why_there_are_no_photos(): void
    {
        $this->nasAnswers(['status' => 'no_album', 'photos' => []]);

        $this->actingAs($this->anna)->getJson($this->url())->assertOk()->assertExactJson(['photos' => []]);
        $this->actingAs($this->admin)->getJson($this->url())->assertOk()->assertExactJson(['photos' => [], 'status' => 'no_album']);
    }

    public function test_when_the_nas_is_off_the_next_visitors_do_not_wait(): void
    {
        $this->nasAnswers(fn () => throw new ConnectionException('timeout'));

        $this->actingAs($this->admin)->getJson($this->url())->assertOk()->assertExactJson(['photos' => [], 'status' => 'offline']);
        $this->actingAs($this->admin)->getJson($this->url())->assertExactJson(['photos' => [], 'status' => 'offline']);
        $this->assertSame(1, $this->calls);

        // Tried again after a minute
        $this->nasAnswers(['status' => 'ok', 'photos' => [$this->photo('a')]]);
        $this->travel(61)->seconds();
        $this->actingAs($this->admin)->getJson($this->url())->assertJsonCount(1, 'photos');
    }

    public function test_wrong_secret_and_strange_answers_show_nothing(): void
    {
        $this->nasAnswers(['error' => 'Wrong secret'], 401);
        $this->actingAs($this->admin)->getJson($this->url())->assertExactJson(['photos' => [], 'status' => 'error']);

        $this->nasAnswers(['error' => 'Immich is not available'], 502);
        $this->actingAs($this->admin)->getJson($this->url())->assertExactJson(['photos' => [], 'status' => 'offline']);

        // Only addresses of photos on the NAS reach the page
        $this->nasAnswers(['status' => 'ok', 'photos' => [['preview' => '.evil.example/x', 'thumbnail' => '/photo/a/thumbnail/1/sig'], ['preview' => null], 'x']]);
        $this->actingAs($this->admin)->getJson($this->url())->assertExactJson(['photos' => [], 'status' => 'error']);

        $this->nasAnswers('<html>Bad gateway</html>');
        $this->actingAs($this->admin)->getJson($this->url())->assertExactJson(['photos' => [], 'status' => 'error']);
    }

    private function assertSlideshow(bool $shown, User $user): void
    {
        $this->actingAs($user)->get("/listings/{$this->album->id}")->assertInertia(fn ($page) => $page->where('album.slideshow', $shown));
    }

    private function url(): string
    {
        return "/listings/{$this->album->id}/photos";
    }

    private function photo(string $id): array
    {
        return ['preview' => "/photo/{$id}/preview/1/sig", 'thumbnail' => "/photo/{$id}/thumbnail/1/sig", 'width' => 1600, 'height' => 1200];
    }

    private function nasAnswers(array|string|callable $answer, int $status = 200): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function () use ($answer, $status) {
            $this->calls++;

            return is_callable($answer) ? $answer() : Http::response($answer, $status);
        });
    }
}
