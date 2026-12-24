<?php

namespace Odkey\Laravel\Concerns;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;

/**
 * For the model that signs in (usually User): its linked iPhones and its approvals.
 * Tenancy scopes of the app apply as usual: the SDK only follows this relation.
 */
trait HasOdkeyDevices
{
    public function odkeyDevices(): MorphMany
    {
        return $this->morphMany(OdkeyDevice::class, 'owner');
    }

    public function odkeyApprovals(): MorphMany
    {
        return $this->morphMany(OdkeyApproval::class, 'owner');
    }

    /** Shown on the iPhone next to the app's name, so the person knows which account. */
    public function odkeyAccountLabel(): ?string
    {
        return $this->email ?? $this->name ?? null;
    }
}
