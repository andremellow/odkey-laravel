<?php

namespace Odkey\Laravel\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What one phone got of an approval asked of several. An approval asked of one phone has none of these:
 * it is its own request.
 *
 * @property string $id
 * @property string $approval_id
 * @property int $device_id
 * @property string|null $sealed_hash never null once stored; null only in the one made from an approval asked in the clear
 * @property Carbon $expires_at
 * @property string|null $decision the phone's valid answer
 * @property int|null $ttl_granted
 * @property Carbon|null $ended_at when it was answered, or could no longer be
 * @property-read OdkeyDevice|null $device
 */
class OdkeyApprovalRequest extends Model
{
    protected $table = 'odkey_approval_requests';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'ttl_granted' => 'integer', 'ended_at' => 'datetime'];
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(OdkeyApproval::class, 'approval_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(OdkeyDevice::class, 'device_id');
    }

    /** A phone can still answer it. */
    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }
}
