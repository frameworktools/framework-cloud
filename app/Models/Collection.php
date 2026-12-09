<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Collection extends Model
{
    protected $guarded = [];

    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    // A shared link can stop working at a set time; the owner can still open it
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CollectionItem::class)->orderBy('position')->orderBy('id');
    }

    public function shareUrl(): string
    {
        return route('collections.show', ['key' => $this->key]);
    }

    /**
     * Why the collection can't take this visibility, naming the artifacts
     * in the way, or null when it can: public collections hold only public
     * artifacts, and unlisted ones no private artifacts.
     */
    public function visibilityProblem(string $visibility): ?string
    {
        $blocked = match ($visibility) {
            'public' => ['private', 'unlisted'],
            'unlisted' => ['private'],
            default => [],
        };
        if (! $blocked) {
            return null;
        }
        $names = $this->items()->with('document:id,title,slug')->whereHas('document', fn ($q) => $q->whereIn('visibility', $blocked))->get()
            ->map(fn ($item) => '“'.($item->document->title ?? $item->document->slug).'”');
        if ($names->isEmpty()) {
            return null;
        }

        return ($visibility === 'public'
            ? 'Public collections can contain only public artifacts. Make these public or remove them: '
            : 'Unlisted collections cannot contain private artifacts. Share these or remove them: ').$names->join(', ', ' and ').'.';
    }

    /** A slug from a title, within the column, with a random suffix. */
    public static function slugFor(string $title): string
    {
        return substr(Str::slug($title) ?: 'collection', 0, 111).'-'.Str::lower(Str::random(8));
    }

    public function accessStamp(): string
    {
        return hash_hmac('sha256', $this->key.'|'.$this->visibility.'|'.$this->password_hash, config('app.key'));
    }
}
