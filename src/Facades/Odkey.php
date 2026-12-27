<?php

namespace Odkey\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Odkey\Laravel\Models\OdkeyApproval authorize(\Illuminate\Database\Eloquent\Model $owner, string $action, mixed $payload, string $summary, ?string $policy = null, ?int $ttl = null)
 * @method static bool granted(\Illuminate\Database\Eloquent\Model $owner, string $action, mixed $payload, ?string $policy = null)
 * @method static \Odkey\Laravel\Models\OdkeyApproval refresh(\Odkey\Laravel\Models\OdkeyApproval $approval)
 * @method static \Odkey\Laravel\Models\OdkeyApproval|null find(\Illuminate\Database\Eloquent\Model $owner, string $id)
 * @method static \Odkey\Laravel\LinkSession startLink(\Illuminate\Database\Eloquent\Model $owner)
 * @method static \Odkey\Laravel\Models\OdkeyDevice|null completeLink(\Illuminate\Database\Eloquent\Model $owner, string $code)
 * @method static void unlink(\Illuminate\Database\Eloquent\Model $owner, \Odkey\Laravel\Models\OdkeyDevice $device)
 * @method static \Illuminate\Database\Eloquent\Collection devices(\Illuminate\Database\Eloquent\Model $owner)
 * @method static bool hasDevice(\Illuminate\Database\Eloquent\Model $owner)
 * @method static array register()
 * @method static bool isConnected()
 * @method static array service()
 * @method static \Odkey\Laravel\Models\OdkeyPerson|null person(\Illuminate\Database\Eloquent\Model $owner)
 * @method static \Odkey\Laravel\Models\OdkeyPerson registerPerson(\Illuminate\Database\Eloquent\Model $owner)
 * @method static \Odkey\Laravel\Models\OdkeyPerson cancelPerson(\Illuminate\Database\Eloquent\Model $owner)
 * @method static \Odkey\Laravel\Models\OdkeyPerson stopRequiring(\Illuminate\Database\Eloquent\Model $owner, \Illuminate\Database\Eloquent\Model $by)
 * @method static void replacePhone(\Illuminate\Database\Eloquent\Model $owner, \Illuminate\Database\Eloquent\Model $by)
 * @method static \Odkey\Laravel\Models\OdkeyPerson|null refreshPerson(\Illuminate\Database\Eloquent\Model $owner)
 *
 * @see \Odkey\Laravel\Odkey
 */
class Odkey extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Odkey\Laravel\Odkey::class;
    }
}
