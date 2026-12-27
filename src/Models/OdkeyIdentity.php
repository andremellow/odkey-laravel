<?php

namespace Odkey\Laravel\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * This app's identity when it was installed with a code from the ODKey Control Center.
 *
 * @property string $service_id
 * @property string|null $name
 * @property string|null $private_key as ODKEY_SERVICE_KEY; null when the app has it in the environment
 * @property string|null $subject_secret
 * @property bool $current
 */
class OdkeyIdentity extends Model
{
    protected $table = 'odkey_identities';

    protected $guarded = [];

    protected $hidden = ['private_key', 'subject_secret'];

    protected function casts(): array
    {
        return ['private_key' => 'encrypted', 'subject_secret' => 'encrypted', 'current' => 'boolean'];
    }
}
