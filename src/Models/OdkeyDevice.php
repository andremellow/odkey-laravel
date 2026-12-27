<?php

namespace Odkey\Laravel\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * An iPhone one person linked. `public_key` checks that iPhone's answers; it opens nothing.
 *
 * @property int $id
 * @property string $link_id
 * @property string $iphone_id
 * @property string|null $name
 * @property string $public_key
 * @property string|null $box_public_key
 * @property string $short_code
 * @property Carbon $linked_at
 * @property Carbon|null $revoked_at
 */
class OdkeyDevice extends Model
{
    protected $table = 'odkey_devices';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['linked_at' => 'datetime', 'revoked_at' => 'datetime', 'unlink_pending' => 'boolean'];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }
}
