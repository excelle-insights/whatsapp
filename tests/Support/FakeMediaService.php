<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Tests\Support;

use ExcelleInsights\WhatsApp\Services\MediaService;

/**
 * Records media downloads instead of fetching from Meta. Media ids listed
 * in $failing throw, as an expired or unreadable file would.
 */
final class FakeMediaService extends MediaService
{
    /** @var list<array{phone_number_id: string, media_id: string, type: string}> */
    public array $downloads = [];

    /** @param list<string> $failing */
    public function __construct(private array $failing = [])
    {
        // No parent setup: nothing here talks to Meta or the disk.
    }

    public function downloadForPhoneNumber(string $phoneNumberId, string $mediaId, string $type, ?string $caption = null): array
    {
        $this->downloads[] = ['phone_number_id' => $phoneNumberId, 'media_id' => $mediaId, 'type' => $type];
        if (in_array($mediaId, $this->failing, true)) {
            throw new \RuntimeException('Media download failed with HTTP 404');
        }
        return [
            'media_url'       => "2026/12/16/{$mediaId}.mp4",
            'media_mime_type' => 'video/mp4',
            'media_file_size' => 1234,
            'wa_media_id'     => $mediaId,
        ];
    }
}
