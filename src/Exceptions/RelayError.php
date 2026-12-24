<?php

namespace Odkey\Laravel\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

class RelayError extends RuntimeException
{
    public static function from(Response $response): self
    {
        return new self(sprintf('odkey relay answered %d%s', $response->status(),
            is_string($code = $response->json('error')) ? ': '.$code : ''), $response->status());
    }
}
