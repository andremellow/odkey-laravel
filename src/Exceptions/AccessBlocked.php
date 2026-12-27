<?php

namespace Odkey\Laravel\Exceptions;

use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** This person can't act or link a phone now, and asking a phone wouldn't help. `reason` says why. */
class AccessBlocked extends RuntimeException
{
    /** Cancelled in this app. */
    public const CANCELLED = 'cancelled';

    /** Not registered, or the seat went back because no phone was linked in time. */
    public const NOT_REGISTERED = 'not_registered';

    /** Registered, and the relay doesn't know yet. Try again in a few seconds. */
    public const PENDING = 'pending';

    /** The app itself is suspended in the ODKey Control Center. */
    public const SERVICE_SUSPENDED = 'service_suspended';

    /** The relay doesn't let this person in: removed in the ODKey Control Center. */
    public const PERSON_NOT_ALLOWED = 'person_not_allowed';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::CANCELLED => 'Access to this was cancelled.',
            self::NOT_REGISTERED => 'Ask an administrator to register you for this first.',
            self::PENDING => 'The registration is still on its way. Try again in a moment.',
            self::SERVICE_SUSPENDED => 'Approvals with odkey are suspended for this app.',
            default => 'odkey no longer allows this person in this app.',
        });
    }

    /** What the relay's refusal means here, or null when it is something else. */
    public static function fromRelay(Response $response): ?self
    {
        $error = $response->status() === 403 ? $response->json('error') : null;

        return in_array($error, [self::SERVICE_SUSPENDED, self::PERSON_NOT_ALLOWED], true) ? new self($error) : null;
    }

    public function render(Request $request): JsonResponse
    {
        return new JsonResponse(['error' => 'odkey_access_blocked', 'reason' => $this->reason, 'message' => __($this->getMessage())], 403);
    }
}
