<?php

namespace Odkey\Laravel;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\CarbonInterface;

/**
 * A link QR waiting to be scanned. The pair_secret inside lives in the QR and in the app's cache only.
 */
final class LinkSession
{
    public function __construct(
        public readonly string $code,
        public readonly string $url,
        public readonly CarbonInterface $expiresAt,
    ) {}

    public function svg(int $size = 240): string
    {
        $renderer = new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd);

        return (new Writer($renderer))->writeString($this->url);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'url' => $this->url,
            'expires_at' => $this->expiresAt->toIso8601ZuluString(),
            'svg' => $this->svg(),
        ];
    }
}
