<?php

namespace Odkey\Laravel\Support;

/**
 * The texts that get signed or authenticated, exactly as in the odkey protocol (docs/protocol.md,
 * "Services"). Free text goes in as a hash so line breaks can't make two texts look alike.
 */
final class Wire
{
    public static function http(string $method, string $uri, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", [strtoupper($method), $uri, $timestamp, $nonce, hash('sha256', $body)]);
    }

    public static function linkTicket(string $serviceId, string $subject, string $code, string $expiresAt): string
    {
        return implode("\n", ['odkey-service-link-v1', $serviceId, $subject, $code, $expiresAt]);
    }

    public static function linkConfirmation(string $pairSecret, string $serviceId, string $subject, string $iphoneId, string $identityPublicKey): string
    {
        $text = implode("\n", ['odkey-service-link-confirm-v1', $serviceId, $subject, $iphoneId, $identityPublicKey]);

        return base64_encode(hash_hmac('sha256', $text, $pairSecret, true));
    }

    /** @param  array<string, mixed>  $envelope */
    public static function request(array $envelope): string
    {
        $body = $envelope['body'];

        return implode("\n", [
            'odkey-request-v1', $envelope['id'], $envelope['type'], $envelope['from'], $envelope['to'],
            $envelope['nonce'], $envelope['expires_at'],
            hash('sha256', $body['subject']), hash('sha256', $body['action']), hash('sha256', $body['summary']),
            hash('sha256', $body['account'] ?? ''), $body['payload_hash'], $body['policy'], (string) $body['ttl_requested'],
        ]);
    }

    public static function response(string $requestId, string $decision, ?int $ttlGranted): string
    {
        return implode("\n", [
            'odkey-response-v1', $requestId, $decision, $ttlGranted === null ? '' : (string) $ttlGranted,
            hash('sha256', ''), '', '',
        ]);
    }

    /** The 6 digits both screens show after linking. */
    public static function shortCode(string $servicePublicKey, string $iphonePublicKey): string
    {
        $digest = hash('sha256', implode("\n", ['odkey-sas-v1', $servicePublicKey, $iphonePublicKey]), true);
        $digits = sprintf('%06d', unpack('N', substr($digest, 0, 4))[1] % 1_000_000);

        return substr($digits, 0, 3).' '.substr($digits, 3);
    }

    /**
     * Hash of an action's data: JSON with keys sorted at every level, so the same data always gives
     * the same hash, wherever it comes from.
     */
    public static function payloadHash(mixed $payload): string
    {
        return hash('sha256', json_encode(self::sorted($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }
}
