<?php

namespace Odkey\Laravel\Tests\Support;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Odkey\Laravel\Concerns\HasOdkeyDevices;

class User extends Authenticatable
{
    use HasOdkeyDevices;

    protected $table = 'users';

    protected $guarded = [];
}
