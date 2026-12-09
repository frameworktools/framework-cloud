<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Ownership and visibility for things people share and remix: blueprints,
 * facets, and skills. A null owner marks a system row shipped with
 * Framework. Unlisted rows open by link but stay out of listings.
 */
trait Shareable
{
    public const VISIBILITIES = ['private', 'unlisted', 'public'];

    protected static function bootShareable(): void
    {
        // Every row has its link key from the start. Returns nothing, since a
        // value would halt the model's later creating listeners.
        static::creating(function (Model $model): void {
            $model->public_key ??= Str::random(16);
        });
    }

    /**
     * Its link key. A row without one gets one only if the column is still
     * empty, so concurrent requests all return the first key stored.
     */
    public function linkKey(): string
    {
        if (! $this->public_key) {
            static::withoutGlobalScopes()->whereKey($this->getKey())->whereNull('public_key')->update(['public_key' => Str::random(16)]);
            $this->public_key = static::withoutGlobalScopes()->whereKey($this->getKey())->value('public_key');
            $this->syncOriginalAttribute('public_key');
        }

        return $this->public_key;
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isSystem(): bool
    {
        return $this->user_id === null;
    }

    /** Rows the user may open: system, their own, public, or unlisted. */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return $query->where(function (Builder $q) use ($user) {
            $q->whereNull('user_id')->orWhereIn('visibility', ['public', 'unlisted']);

            if ($user) {
                $q->orWhere('user_id', $user->id);
            }
        });
    }

    /** Rows that appear in the user's listings: system, their own, or public. */
    public function scopeListedFor(Builder $query, ?User $user): Builder
    {
        return $query->where(function (Builder $q) use ($user) {
            $q->whereNull('user_id')->orWhere('visibility', 'public');

            if ($user) {
                $q->orWhere('user_id', $user->id);
            }
        });
    }

    /**
     * Whether a handle may name it, as blueprints and the API resolve
     * handles: system, their own, public, or unlisted. Pages that open a
     * row by its id use isOpenTo().
     */
    public function isVisibleTo(?User $user): bool
    {
        return $this->isSystem()
            || in_array($this->visibility, ['public', 'unlisted'], true)
            || ($user && $this->user_id === $user->id);
    }

    /** Whether it appears in the user's listings: system, their own, or public. */
    public function isListedFor(?User $user): bool
    {
        return $this->isSystem()
            || $this->visibility === 'public'
            || ($user && $this->user_id === $user->id);
    }

    /**
     * Whether the user may open it by id: listed for them, or unlisted with
     * its link key. Ids are sequential, so an unlisted row needs the key.
     * Blueprints, skills, and pieces each have a link key.
     */
    public function isOpenTo(?User $user, mixed $key = null): bool
    {
        $own = $this->getAttribute('public_key');

        return $this->isListedFor($user)
            || ($this->visibility === 'unlisted' && is_string($key) && is_string($own) && $own !== '' && hash_equals($own, $key));
    }

    /** Owners edit their own rows; admins edit system rows. */
    public function isEditableBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $this->isSystem() ? (bool) $user->is_admin : $this->user_id === $user->id;
    }

    /**
     * Whether a handle names it for the user. A row whose owner has no
     * handle has its bare key as its handle, which every such owner's row
     * of that key shares, so a bare key names another person's row only
     * when it is public: never their unlisted or private rows.
     */
    public function isNamedBy(string $handle, ?User $user): bool
    {
        if ($handle !== $this->handle) {
            return false;
        }

        return str_starts_with($handle, '@') || $this->isSystem() || $this->visibility === 'public'
            || ($user && $this->user_id === $user->id);
    }

    /** The citable name, such as "framework/restricted-data" or "@erik/irb-data". */
    public function getHandleAttribute(): string
    {
        if ($this->isSystem()) {
            return "framework/{$this->key}";
        }

        $owner = $this->owner?->handle;

        return $owner ? "@{$owner}/{$this->key}" : $this->key;
    }
}
