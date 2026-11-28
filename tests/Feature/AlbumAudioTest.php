<?php

namespace Tests\Feature;

use App\Models\AlbumEvent;
use App\Models\Listing;
use App\Models\User;
use App\Support\AlbumAudio;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// One optional audio clip per album (a song, a recording made there): private like the album,
// max 5 MB, played only when someone presses play
class AlbumAudioTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(AlbumAudio::DISK);
        Storage::fake('public');
        $this->admin = User::factory()->admin()->create();
        $this->anna = User::factory()->create(['name' => 'Anna']);
    }

    public function test_audio_is_stored_privately_with_its_title(): void
    {
        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id], [
            'audio' => $this->m4a(),
            'audioTitle' => 'Campfire, second night',
        ]))->assertSessionHasNoErrors();

        $album = Listing::sole();
        $this->assertStringStartsWith("album-audio/{$album->id}/", $album->audio_path);
        Storage::disk(AlbumAudio::DISK)->assertExists($album->audio_path);
        Storage::disk('public')->assertMissing($album->audio_path);
        $this->assertSame(['Campfire, second night', 'audio/mp4', 1200 * 1024], [$album->audio_title, $album->audio_mime, (int) $album->audio_size]);
    }

    public function test_title_falls_back_to_the_file_name(): void
    {
        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id], [
            'audio' => UploadedFile::fake()->create('Vento a Palermo.mp3', 800, 'audio/mpeg'),
        ]))->assertSessionHasNoErrors();

        $this->assertSame('Vento a Palermo', Listing::sole()->audio_title);
    }

    public function test_phone_recordings_are_accepted(): void
    {
        // iPhone voice memos are often detected as video/mp4, WhatsApp voice notes as audio/ogg
        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id], [
            'title' => 'Memo',
            'audio' => UploadedFile::fake()->create('memo.m4a', 300, 'video/mp4'),
        ]))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id], [
            'title' => 'Nota',
            'audio' => UploadedFile::fake()->create('nota.opus', 100, 'audio/ogg'),
        ]))->assertSessionHasNoErrors();

        foreach (Listing::all() as $album) {
            Storage::disk(AlbumAudio::DISK)->assertExists($album->audio_path);
        }
        $this->assertSame(2, Listing::whereNotNull('audio_path')->count());
    }

    public function test_too_big_or_not_audio_is_refused(): void
    {
        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id], [
            'audio' => UploadedFile::fake()->create('song.mp3', 5121, 'audio/mpeg'),
        ]))->assertSessionHasErrors('audio');
        $this->assertStringContainsString('5 MB', session('errors')->first('audio'));

        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id], [
            'audio' => UploadedFile::fake()->create('notes.pdf', 100, 'application/pdf'),
        ]))->assertSessionHasErrors('audio');

        $this->assertSame([], Storage::disk(AlbumAudio::DISK)->allFiles());
        $this->assertSame(0, Listing::count());
    }

    public function test_nothing_is_stored_when_the_rest_of_the_form_is_wrong(): void
    {
        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id], [
            'audio' => $this->m4a(),
            'tags' => [],
        ]))->assertSessionHasErrors('tags');

        $this->assertSame([], Storage::disk(AlbumAudio::DISK)->allFiles());
        $this->assertSame(0, Listing::count());
    }

    public function test_replace_rename_and_remove(): void
    {
        $album = $this->albumWithAudio();
        $first = $album->audio_path;

        // Replaced: the old file goes, the history says the audio changed
        $this->actingAs($this->admin)->put("/listings/{$album->id}", $this->album([$this->anna->id], [
            'audio' => UploadedFile::fake()->create('other.mp3', 500, 'audio/mpeg'),
            'audioTitle' => 'Other song',
        ]))->assertSessionHasNoErrors();
        $album->refresh();
        Storage::disk(AlbumAudio::DISK)->assertMissing($first);
        Storage::disk(AlbumAudio::DISK)->assertExists($album->audio_path);
        $this->assertSame('Other song', $album->audio_title);
        $changes = AlbumEvent::where('action', 'updated')->sole()->details['changes'];
        // MySQL's JSON column reorders the keys: compare the values, not the order
        $this->assertTrue(collect($changes)->contains(fn ($change) => $change['field'] === 'audio' && is_null($change['from']) && is_null($change['to'])));

        // Renamed only
        $path = $album->audio_path;
        $this->actingAs($this->admin)->put("/listings/{$album->id}", $this->album([$this->anna->id], ['audioTitle' => 'New name']))
            ->assertSessionHasNoErrors();
        $album->refresh();
        $this->assertSame(['New name', $path], [$album->audio_title, $album->audio_path]);

        // Removed
        $this->actingAs($this->admin)->put("/listings/{$album->id}", $this->album([$this->anna->id], ['removeAudio' => true]))
            ->assertSessionHasNoErrors();
        $album->refresh();
        Storage::disk(AlbumAudio::DISK)->assertMissing($path);
        $this->assertSame([null, null, null, null], [$album->audio_path, $album->audio_title, $album->audio_mime, $album->audio_size]);
    }

    public function test_editing_other_fields_keeps_the_audio(): void
    {
        Settings::set(Settings::MEMBERS_CAN_POST_ALBUMS, true);
        $zecca = User::factory()->create(['name' => 'Zecca', 'can_post_albums' => true]);
        $this->actingAs($zecca)->post('/listings', $this->album([$zecca->id], [
            'audio' => $this->m4a(),
            'audioTitle' => 'Campfire, second night',
        ]))->assertSessionHasNoErrors();
        $album = Listing::sole();
        $path = $album->audio_path;

        $this->actingAs($zecca)->put("/listings/{$album->id}", $this->album([$zecca->id], ['title' => 'Sicilia 2026 (bis)']))
            ->assertSessionHasNoErrors();

        $album->refresh();
        $this->assertSame(['Sicilia 2026 (bis)', $path, 'Campfire, second night'], [$album->title, $album->audio_path, $album->audio_title]);
        Storage::disk(AlbumAudio::DISK)->assertExists($path);
    }

    public function test_deleting_the_album_deletes_its_audio(): void
    {
        $album = $this->albumWithAudio();

        $this->actingAs($this->admin)->delete("/listings/{$album->id}")->assertRedirect('/');

        Storage::disk(AlbumAudio::DISK)->assertMissing($album->audio_path);
    }

    public function test_people_in_the_album_play_it(): void
    {
        $album = $this->albumWithAudio();

        $response = $this->actingAs($this->anna)->get("/listings/{$album->id}/audio")
            ->assertOk()
            ->assertHeader('Content-Type', 'audio/mp4');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));

        $this->actingAs($this->anna)->get("/listings/{$album->id}")->assertInertia(fn ($page) => $page
            ->where('album.audio.title', 'Campfire, second night')
            ->where('album.audio.url', fn ($url) => str_starts_with($url, "/listings/{$album->id}/audio?v=")));
        $this->actingAs($this->anna)->get('/')->assertInertia(fn ($page) => $page->where('albums.data.0.hasAudio', true));
        $this->actingAs($this->admin)->get("/listings/{$album->id}/edit")->assertInertia(fn ($page) => $page
            ->where('album.audio.title', 'Campfire, second night'));
    }

    public function test_replacing_changes_the_audio_url(): void
    {
        // Browsers keep the audio for an hour: a new file needs a new address, or they'd play the old one
        $album = $this->albumWithAudio();
        $before = AlbumAudio::props($album)['url'];

        $this->actingAs($this->admin)->put("/listings/{$album->id}", $this->album([$this->anna->id], [
            'audio' => UploadedFile::fake()->create('other.mp3', 500, 'audio/mpeg'),
        ]))->assertSessionHasNoErrors();

        $after = AlbumAudio::props($album->fresh())['url'];
        $this->assertNotSame($before, $after);
        $this->assertStringStartsWith("/listings/{$album->id}/audio?v=", $after);
        $this->actingAs($this->anna)->get($after)->assertOk();
    }

    public function test_a_failed_upload_keeps_the_old_audio(): void
    {
        // E.g. the hosting's disk is full: the album keeps the audio it had, and the editor is told
        $album = $this->albumWithAudio();
        $old = $album->audio_path;
        $folder = Storage::disk(AlbumAudio::DISK)->path("album-audio/{$album->id}");
        chmod($folder, 0555);
        try {
            $this->actingAs($this->admin)->put("/listings/{$album->id}", $this->album([$this->anna->id], [
                'audio' => UploadedFile::fake()->create('other.mp3', 500, 'audio/mpeg'),
            ]))->assertRedirect("/listings/{$album->id}")
                ->assertSessionHas('message', "Album saved, but the audio couldn't be uploaded: try again.");
        } finally {
            chmod($folder, 0755);
        }

        $album->refresh();
        $this->assertSame([$old, 'Campfire, second night'], [$album->audio_path, $album->audio_title]);
        Storage::disk(AlbumAudio::DISK)->assertExists($old);
    }

    public function test_seeking_gets_part_of_the_file(): void
    {
        $album = $this->albumWithAudio();
        // A fake upload only reports its size: give the stored file real bytes
        Storage::disk(AlbumAudio::DISK)->put($album->audio_path, str_repeat('a', 2048));

        $response = $this->actingAs($this->anna)->get("/listings/{$album->id}/audio", ['Range' => 'bytes=0-99'])->assertStatus(206);
        $this->assertStringStartsWith('bytes 0-99/', $response->headers->get('Content-Range'));
    }

    public function test_outsiders_cannot_play_it_but_admins_can(): void
    {
        $album = $this->albumWithAudio();
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get("/listings/{$album->id}/audio")->assertForbidden();
        // The admin posted it for Anna and isn't in it: admins can still open any album
        $this->actingAs($this->admin)->get("/listings/{$album->id}/audio")->assertOk();
    }

    public function test_album_without_audio(): void
    {
        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id]))->assertSessionHasNoErrors();
        $album = Listing::sole();

        $this->actingAs($this->anna)->get("/listings/{$album->id}/audio")->assertNotFound();
        $this->actingAs($this->anna)->get("/listings/{$album->id}")->assertInertia(fn ($page) => $page->where('album.audio', null));
        $this->actingAs($this->anna)->get('/')->assertInertia(fn ($page) => $page->where('albums.data.0.hasAudio', false));
    }

    private function albumWithAudio(): Listing
    {
        $this->actingAs($this->admin)->post('/listings', $this->album([$this->anna->id], [
            'audio' => $this->m4a(),
            'audioTitle' => 'Campfire, second night',
        ]))->assertSessionHasNoErrors();

        return Listing::sole();
    }

    private function m4a(): UploadedFile
    {
        return UploadedFile::fake()->create('campfire.m4a', 1200, 'audio/mp4');
    }

    private function album(array $people, array $overrides = []): array
    {
        return array_merge([
            'title' => 'Sicilia 2026',
            'dateFrom' => '2026-08-01',
            'dateTo' => '2026-08-08',
            'location' => 'Palermo',
            'albumLink' => 'https://www.amazon.it/photos/share/abc',
            'tags' => ['beach'],
            'description' => '<p>Holidays</p>',
            'people' => $people,
            'cover' => $this->fakeCover(),
        ], $overrides);
    }
}
