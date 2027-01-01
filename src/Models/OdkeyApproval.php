<?php

namespace Odkey\Laravel\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One approval asked of the person's phone. The app keeps the state and spends `once` approvals
 * here, so an answer replayed from the relay does nothing.
 *
 * @property string $id
 * @property string $action
 * @property string $payload_hash
 * @property string|null $sealed_hash
 * @property string $summary
 * @property string $policy
 * @property int $ttl_requested
 * @property string $status
 * @property Carbon $expires_at
 * @property Carbon|null $approved_until
 * @property Carbon|null $decided_at
 * @property Carbon|null $consumed_at
 * @property int $device_id the phone that answered; until then, the first one asked
 */
class OdkeyApproval extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    public const EXPIRED = 'expired';

    public const CONSUMED = 'consumed';

    /** Never stored: what authorize() returns for a person who no longer needs a phone. */
    public const NOT_REQUIRED = 'not_required';

    public const ONCE = 'once';

    public const WINDOW = 'window';

    protected $table = 'odkey_approvals';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ttl_requested' => 'integer',
            'expires_at' => 'datetime',
            'approved_until' => 'datetime',
            'decided_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(OdkeyDevice::class, 'device_id');
    }

    /** What each phone got, when more than one was asked. With one phone, none: the approval is its own request. */
    public function requests(): HasMany
    {
        return $this->hasMany(OdkeyApprovalRequest::class, 'approval_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING && $this->expires_at->isFuture();
    }

    /** Approved and still usable (not spent, not past its window). */
    public function isUsable(): bool
    {
        return $this->status === self::APPROVED && $this->approved_until?->isFuture();
    }

    public function isFinal(): bool
    {
        return ! $this->isPending() && ! $this->isUsable();
    }

    /** @return array<string, mixed> */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'summary' => $this->summary,
            'policy' => $this->policy,
            'status' => $this->status === self::PENDING && ! $this->expires_at->isFuture() ? self::EXPIRED : $this->status,
            'expires_at' => $this->expires_at->toIso8601ZuluString(),
            'approved_until' => $this->approved_until?->toIso8601ZuluString(),
            'device' => $this->answeredBy()?->name,
        ];
    }

    /** The phone that answered. Before that, the one asked, or null when several were. */
    private function answeredBy(): ?OdkeyDevice
    {
        $this->loadMissing(['device', 'requests']);
        $unanswered = $this->status === self::PENDING || $this->requests->whereNotNull('decision')->isEmpty();

        return $this->requests->isNotEmpty() && $unanswered ? null : $this->device;
    }
}
