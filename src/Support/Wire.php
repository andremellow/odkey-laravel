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

    /** A call to the ODKey Control Center: it names the server called, so a copy is no use at another one. */
    public static function call(string $audience, string $method, string $uri, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", ['odkey-call-v2', $audience, strtoupper($method), $uri, $timestamp, $nonce, hash('sha256', $body)]);
    }

    /** The name a server goes by in `call`: its host in lower case, with the port unless it is 443. */
    public static function audience(string $url): string
    {
        $parts = parse_url($url);
        $port = $parts['port'] ?? (($parts['scheme'] ?? 'https') === 'http' ? 80 : 443);

        return strtolower($parts['host'] ?? '').($port === 443 ? '' : ":$port");
    }

    /** What proves to the relay that this app has the private half of the key it registers. */
    public static function registration(string $relayAudience, string $serviceId, string $identityPublicKey): string
    {
        return implode("\n", ['odkey-service-register-v1', $relayAudience, $serviceId, $identityPublicKey]);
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

    /** The phone's box key, vouched for by its identity key. */
    public static function box(string $iphoneId, string $boxPublicKey): string
    {
        return implode("\n", ['odkey-box-v1', $iphoneId, $boxPublicKey]);
    }

    /** The phone's checking key, vouched for by its identity key. It proves a denial, never an approval. */
    public static function callKey(string $iphoneId, string $callPublicKey, int $issuedAt): string
    {
        return implode("\n", ['odkey-call-key-v1', $iphoneId, $callPublicKey, (string) $issuedAt]);
    }

    /**
     * What the phone shows, as sealed in `sealed_details`. Padded with spaces to a multiple of 1 KiB, so
     * the size says little about the text.
     *
     * @param  array<string, string|null>  $details
     */
    public static function actionDetails(array $details): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
        $size = strlen(json_encode($details + ['pad' => ''], $flags));

        return json_encode($details + ['pad' => str_repeat(' ', (1024 - $size % 1024) % 1024)], $flags);
    }

    /**
     * The second text, of a request in the clear, is here only for the examples shared with the phones:
     * this package sends none.
     *
     * @param  array<string, mixed>  $envelope
     */
    public static function request(array $envelope): string
    {
        $body = $envelope['body'];

        if (isset($body['action_format'])) {
            return implode("\n", [
                'odkey-request-v1', $envelope['id'], $envelope['type'], $envelope['from'], $envelope['to'],
                $envelope['nonce'], $envelope['expires_at'],
                hash('sha256', $body['subject']), (string) $body['action_format'], $body['policy'],
                (string) $body['ttl_requested'], hash('sha256', $body['sealed_details']),
            ]);
        }

        return implode("\n", [
            'odkey-request-v1', $envelope['id'], $envelope['type'], $envelope['from'], $envelope['to'],
            $envelope['nonce'], $envelope['expires_at'],
            hash('sha256', $body['subject']), hash('sha256', $body['action']), hash('sha256', $body['summary']),
            hash('sha256', $body['account'] ?? ''), $body['payload_hash'], $body['policy'], (string) $body['ttl_requested'],
        ]);
    }

    /** The older answer, which names no app. This package doesn't accept it; see `actionAnswer`. */
    public static function response(string $requestId, string $decision, ?int $ttlGranted): string
    {
        return implode("\n", [
            'odkey-response-v1', $requestId, $decision, $ttlGranted === null ? '' : (string) $ttlGranted,
            hash('sha256', ''), '', '',
        ]);
    }

    /**
     * What the phone signs to answer a sealed request. It names this app and the exact request, so an
     * answer the person gave to another app can't pass for one given to this app.
     */
    public static function actionAnswer(string $requestId, string $serviceId, string $sealedDetailsHash, string $decision, ?int $ttlGranted): string
    {
        return implode("\n", ['odkey-action-answer-v1', $requestId, $serviceId, $sealedDetailsHash, $decision, (string) $ttlGranted]);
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
