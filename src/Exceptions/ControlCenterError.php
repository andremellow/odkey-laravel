<?php

namespace Odkey\Laravel\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/** The ODKey Control Center refused a call, or didn't answer (`status` 0). */
class ControlCenterError extends RuntimeException
{
    /** @param  array<string, mixed>  $answer */
    public function __construct(
        string $message,
        public readonly string $error,
        public readonly int $status = 0,
        public readonly array $answer = [],
        public readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function from(Response $response): self
    {
        $answer = is_array($json = $response->json()) ? $json : [];
        $error = is_string($answer['error'] ?? null) ? substr($answer['error'], 0, 64) : 'unexpected_answer';
        $wait = $response->header('Retry-After');

        return new self("The ODKey Control Center answered {$response->status()}: $error", $error, $response->status(), $answer,
            ctype_digit($wait) ? min(86_400, (int) $wait) : null);
    }

    /** Worth sending again as it is. Any other refusal needs someone to look at it. */
    public function isTemporary(): bool
    {
        return $this->status < 400 || $this->status === 401 || $this->status === 429 || $this->status >= 500;
    }
}
