<?php

namespace Odkey\Laravel\Exceptions;

use Odkey\Laravel\Models\OdkeyApproval;
use RuntimeException;

class ApprovalDenied extends RuntimeException
{
    public function __construct(public readonly OdkeyApproval $approval)
    {
        parent::__construct($approval->status === OdkeyApproval::DENIED
            ? 'Denied on the iPhone.' : 'The approval expired. Ask again.');
    }
}
