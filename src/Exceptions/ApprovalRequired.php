<?php

namespace Odkey\Laravel\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Odkey\Laravel\Models\OdkeyApproval;
use RuntimeException;

/**
 * The action waits for the person's phone. Rendered as 428 with the approval to watch.
 */
class ApprovalRequired extends RuntimeException
{
    public function __construct(public readonly OdkeyApproval $approval)
    {
        parent::__construct('Approve this on your phone.');
    }

    public function render(Request $request): JsonResponse
    {
        return new JsonResponse([
            'error' => 'odkey_approval_required',
            'approval' => $this->approval->toPublicArray(),
        ], 428);
    }
}
