<?php

namespace App\Models;

use App\Models\Comment;
use App\Models\Concerns\HasReactions;
use App\Models\ListingUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use App\Support\AlbumAudio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Listing extends Model
{
    use HasFactory, HasReactions;

    // Admins only: it could give away that an album has another version
    protected $hidden = ['immich_title'];

    protected static function booted(): void
    {
        // The album's audio clip goes with it
        static::deleted(fn (Listing $listing) => Storage::disk(AlbumAudio::DISK)->deleteDirectory("album-audio/{$listing->id}"));
    }

    public function scopeFilter($query, array $filters) {
        if ($filters['tag'] ?? false) {
            $query->where('tags', 'like', '%' . $filters['tag'] . '%');
        }
    
        if ($filters['search'] ?? false) {
            $query->where(function ($q) use ($filters) {
                $q->where('title', 'like', '%' . $filters['search'] . '%')
                ->orWhere('description', 'like', '%' . $filters['search'] . '%')
                ->orWhere('tags', 'like', '%' . $filters['search'] . '%');
            });
        }
    
        return $query; 
    }

    /**
     * The roles that belong to the user.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'listing_user');
    }

    // Relationship To User
    public function user() {
        return $this->belongsTo(User::class, 'user_id');
    }
    
    /**
     * Get the comments for the album post.
    */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->orderBy('created_at', 'desc');
    }

        /**
     * Get the listing user for the album post.
    */
    // Where the album is on the map (none, one or more pins)
    public function places(): HasMany
    {
        return $this->hasMany(ListingPlace::class)->orderBy('position');
    }

    public function listingUser(): HasMany
    {
        return $this->hasMany(ListingUser::class);
    }
}
