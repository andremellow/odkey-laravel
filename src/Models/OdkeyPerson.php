<?php

namespace Odkey\Laravel\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One person of an app installed from the ODKey Control Center. `state` is what this app enforces, and only this
 * app changes it; the `control_center_*` fields are what the Control Center last said, for the screen.
 *
 * @property int $id
 * @property string $subject
 * @property string $state
 * @property string|null $order_state
 * @property int $revision
 * @property bool $pending the last order hasn't reached the Control Center yet
 * @property Carbon|null $ordered_at
 * @property int $attempts
 * @property string|null $last_error why the Control Center refused the last order
 * @property string|null $control_center_state
 * @property string|null $relay_state
 * @property Carbon|null $link_by link a phone until then, or the seat goes back
 * @property int $link_epoch
 */
class OdkeyPerson extends Model
{
    /** Asked to register, not accepted yet. Protected actions don't run: there is no phone. */
    public const NEW = 'new';

    /** Protected actions run with an approval from this person's phone. */
    public const REGISTERED = 'registered';

    /** Protected actions don't run. */
    public const CANCELLED = 'cancelled';

    /** Protected actions run without asking. An administrator approved that on a phone. */
    public const RELEASED = 'released';

    public const ORDER_REGISTER = 'registered';

    public const ORDER_REMOVE = 'removed';

    protected $table = 'odkey_people';

    protected $guarded = [];

    protected $attributes = [
        'state' => self::NEW, 'revision' => 0, 'pending' => false, 'attempts' => 0, 'link_epoch' => 0,
    ];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'pending' => 'boolean',
            'attempts' => 'integer',
            'link_epoch' => 'integer',
            'ordered_at' => 'datetime',
            'retry_at' => 'datetime',
            'link_by' => 'datetime',
        ];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function isRegistered(): bool
    {
        return $this->state === self::REGISTERED;
    }

    public function isCancelled(): bool
    {
        return $this->state === self::CANCELLED;
    }

    public function isReleased(): bool
    {
        return $this->state === self::RELEASED;
    }
}
