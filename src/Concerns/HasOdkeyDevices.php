<?php

namespace Odkey\Laravel\Concerns;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Models\OdkeyPerson;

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

    /** Registered, cancelled or released, in an app installed from the ODKey Control Center. */
    public function odkeyPerson(): MorphOne
    {
        return $this->morphOne(OdkeyPerson::class, 'owner');
    }

    /**
     * Shown on the iPhone next to the app's name, so the person knows which account. It goes in
     * the link QR and inside encrypted requests, so the relay never sees it.
     */
    public function odkeyAccountLabel(): ?string
    {
        return $this->email ?? $this->name ?? null;
    }
}
