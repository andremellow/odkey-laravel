<?php

namespace Odkey\Laravel\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Every seat of this app is taken: cancel someone, or get more seats in the ODKey Control Center. */
class NoSeatAvailable extends RuntimeException
{
    public function __construct(public readonly ?int $limit, public readonly ?int $used)
    {
        parent::__construct($limit === null
            ? 'There is no free odkey seat for this person.'
            : "All $limit odkey seats are taken. Cancel someone, or get more seats in the ODKey Control Center.");
    }

    public function render(Request $request): JsonResponse
    {
        return new JsonResponse([
            'error' => 'odkey_no_seat', 'message' => $this->getMessage(), 'seats' => ['limit' => $this->limit, 'used' => $this->used],
        ], 409);
    }
}
