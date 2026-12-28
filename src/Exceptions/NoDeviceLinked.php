<?php

namespace Odkey\Laravel\Exceptions;

use RuntimeException;

/** The person has no iPhone linked, so nothing can approve the action. */
class NoDeviceLinked extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Link your iPhone on your account page in this app first.');
    }
}
