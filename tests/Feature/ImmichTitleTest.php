<?php

namespace Tests\Feature;

use App\Models\AlbumEvent;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// "Immich title" of an album: the name to look for in Immich when it isn't the album's title.
// Only admins set and see it, on the albums posted by an admin (the others have no NAS photos)
class ImmichTitleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $anna;
    private array $asked = [];
    private string $status = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        config(['services.nas_photos' => ['url' => 'https://nas.example.ts.net/album-photos', 'secret' => 'the-secret', 'albums' => null]]);
        $this->admin = User::factory()->admin()->create();
        $this->anna = User::factory()->create();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request) {
            if (! str_ends_with($request->url(), '/album-photos/album')) {
                return Http::response($this->image());
            }
            $this->asked[] = $request['title'];

            return Http::response(['status' => $this->status, 'photos' => $this->status === 'ok' ? array_map(fn ($id) => [
                'preview' => "/photo/{$id}/preview/1/sig", 'thumbnail' => "/photo/{$id}/thumbnail/1/sig",
            ], ['a', 'b', 'c']) : []]);
        });
    }

    public function test_a_new_album_uses_it_right_away_also_in_the_new_album_email(): void
    {
        $this->actingAs($this->admin)->post('/listings', $this->form(['immichTitle' => '  Sicilia ridotto ']))->assertSessionHasNoErrors();

        $album = Listing::sole();
        $this->assertSame(['Sicilia 2026', 'Sicilia ridotto'], [$album->title, $album->immich_title]);
        $this->assertSame(['Sicilia ridotto'], $this->asked);

        $this->actingAs($this->anna)->getJson("/listings/{$album->id}/photos")->assertOk()->assertJsonCount(3, 'photos');
        $this->assertSame(['Sicilia ridotto', 'Sicilia ridotto'], $this->asked);
    }

    public function test_empty_means_the_album_title(): void
    {
        foreach ([['immichTitle' => ''], ['immichTitle' => '   '], []] as $fields) {
            $this->asked = [];
            $this->actingAs($this->admin)->post('/listings', $this->form($fields))->assertSessionHasNoErrors();

            $this->assertNull(Listing::latest('id')->first()->immich_title);
            $this->assertSame(['Sicilia 2026'], $this->asked);
        }
    }

    public function test_it_can_be_changed_and_emptied_and_the_history_says_so(): void
    {
        $album = $this->albumOf($this->admin, 'Sicilia ridotto');

        $this->actingAs($this->admin)->put("/listings/{$album->id}", $this->form(['immichTitle' => 'Sicilia (amici)']))->assertSessionHasNoErrors();
        $this->assertSame('Sicilia (amici)', $album->fresh()->immich_title);
        $this->assertContainsEquals(
            ['field' => 'Immich title', 'from' => 'Sicilia ridotto', 'to' => 'Sicilia (amici)'],
            AlbumEvent::where('action', 'updated')->sole()->details['changes'],
        );

        // A form opened before the field existed doesn't delete it
        $this->put("/listings/{$album->id}", $this->form())->assertSessionHasNoErrors();
        $this->assertSame('Sicilia (amici)', $album->fresh()->immich_title);

        $this->put("/listings/{$album->id}", $this->form(['immichTitle' => '']))->assertSessionHasNoErrors();
        $this->assertNull($album->fresh()->immich_title);

        $this->put("/listings/{$album->id}", $this->form(['immichTitle' => str_repeat('a', 256)]))->assertSessionHasErrors('immichTitle');
    }

    public function test_on_this_day_uses_it(): void
    {
        $this->albumOf($this->admin, 'Sicilia ridotto', now()->subYears(2)->format('Y-m-d'));
        $this->makeActive($this->anna);

        $this->artisan('notifications:anniversaries')->assertSuccessful();

        $this->assertSame(['Sicilia ridotto'], $this->asked);
        $this->assertNotEmpty(app('mailer')->getSymfonyTransport()->messages());
    }

    // The title could belong to the version of the album that isn't for everyone
    public function test_when_immich_does_not_have_it_the_album_title_is_not_tried(): void
    {
        $album = $this->albumOf($this->admin, 'Scritto male');
        $this->status = 'no_album';

        $this->actingAs($this->admin)->getJson("/listings/{$album->id}/photos")->assertExactJson(['photos' => [], 'status' => 'no_album']);
        $this->actingAs($this->anna)->getJson("/listings/{$album->id}/photos")->assertExactJson(['photos' => []]);
        $this->assertSame(['Scritto male', 'Scritto male'], $this->asked);
    }

    public function test_only_admins_see_and_set_it(): void
    {
        $album = $this->albumOf($this->admin, 'Sicilia ridotto');
        $annas = $this->albumOf($this->anna, null);
        $this->anna->forceFill(['can_post_albums' => true])->save();
        \App\Support\Settings::set(\App\Support\Settings::MEMBERS_CAN_POST_ALBUMS, true);

        $this->actingAs($this->admin)->get("/listings/{$album->id}/edit")
            ->assertInertia(fn (Assert $page) => $page->where('hasImmichTitle', true)->where('album.immichTitle', 'Sicilia ridotto'));
        $this->get('/listings/create')->assertInertia(fn (Assert $page) => $page->where('hasImmichTitle', true));
        // Someone else's album has no NAS photos: no field, and nothing is saved
        $this->get("/listings/{$annas->id}/edit")->assertInertia(fn (Assert $page) => $page->where('hasImmichTitle', false));
        $this->put("/listings/{$annas->id}", $this->form(['immichTitle' => 'X']))->assertSessionHasNoErrors();
        $this->assertNull($annas->fresh()->immich_title);

        // It could give away that another version exists: it never reaches the others' pages
        $this->actingAs($this->anna)->get("/listings/{$album->id}")->assertOk()->assertDontSee('Sicilia ridotto');
        $this->get('/')->assertOk()->assertDontSee('Sicilia ridotto');
        $this->assertArrayNotHasKey('immich_title', $album->fresh()->toArray());
        $this->get("/listings/{$annas->id}/edit")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('hasImmichTitle', false)->where('album.immichTitle', ''));
        $this->put("/listings/{$annas->id}", $this->form(['immichTitle' => 'X']))->assertSessionHasNoErrors();
        $this->assertNull($annas->fresh()->immich_title);
    }

    // Between the deploy and the migration the albums must keep working
    public function test_before_the_migration_everything_works_as_before(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('immich_title'));
        try {
            $this->actingAs($this->admin)->get('/listings/create')->assertInertia(fn (Assert $page) => $page->where('hasImmichTitle', false));
            $this->post('/listings', $this->form(['immichTitle' => 'X']))->assertSessionHasNoErrors();
            $album = Listing::sole();
            $this->get("/listings/{$album->id}/edit")->assertOk();
            $this->put("/listings/{$album->id}", $this->form(['immichTitle' => 'X']))->assertSessionHasNoErrors();
            $this->getJson("/listings/{$album->id}/photos")->assertOk();
            $this->assertSame(['Sicilia 2026', 'Sicilia 2026'], $this->asked);
        } finally {
            // MySQL can't undo it with the test's transaction
            Schema::table('listings', fn (Blueprint $table) => $table->string('immich_title')->nullable());
            \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
        }
    }

    private function albumOf(User $poster, ?string $immichTitle, string $day = '2026-08-01'): Listing
    {
        $album = Listing::factory()->create(['user_id' => $poster->id, 'title' => 'Sicilia 2026', 'immich_title' => $immichTitle, 'dateFrom' => $day, 'dateTo' => $day]);
        $album->users()->attach([$this->admin->id, $this->anna->id]);

        return $album;
    }

    private function form(array $fields = []): array
    {
        return array_merge([
            'title' => 'Sicilia 2026',
            'dateFrom' => '2026-08-01',
            'dateTo' => '2026-08-08',
            'location' => 'Palermo',
            'albumLink' => 'https://www.amazon.it/photos/share/abc',
            'tags' => ['beach', 'anna'],
            'newTags' => ['beach', 'anna'],
            'description' => '<p>Holidays</p>',
            'people' => [$this->anna->id],
            'cover' => $this->fakeCover(),
        ], $fields);
    }

    private function image(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(800, 600));

        return ob_get_clean();
    }
}
