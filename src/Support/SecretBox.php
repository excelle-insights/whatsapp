<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Support;

/**
 * Small authenticated-encryption helper (AES-256-GCM) for secrets stored in
 * the database, such as phone number registration PINs.
 *
 * Key: WHATSAPP_ENCRYPTION_KEY when set, otherwise derived from
 * WHATSAPP_APP_SECRET. Rotating either makes previously stored values
 * unreadable, so set WHATSAPP_ENCRYPTION_KEY once and keep it.
 */
final class SecretBox
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'v1:';

    public function __construct(private ?string $key = null)
    {
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, self::CIPHER, $this->key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public function decrypt(string $encoded): string
    {
        if (!str_starts_with($encoded, self::PREFIX)) {
            throw new \RuntimeException('Unknown secret format');
        }
        $raw = base64_decode(substr($encoded, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new \RuntimeException('Malformed secret');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, self::CIPHER, $this->key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new \RuntimeException('Decryption failed (wrong key?)');
        }
        return $plain;
    }

    private function key(): string
    {
        $material = $this->key
            ?? ($_ENV['WHATSAPP_ENCRYPTION_KEY'] ?? getenv('WHATSAPP_ENCRYPTION_KEY') ?: null)
            ?? ($_ENV['WHATSAPP_APP_SECRET'] ?? getenv('WHATSAPP_APP_SECRET') ?: null);

        if ($material === null || $material === '') {
            throw new \RuntimeException('Set WHATSAPP_ENCRYPTION_KEY (or WHATSAPP_APP_SECRET) to store secrets');
        }

        return hash('sha256', 'excelle-whatsapp-secretbox|' . $material, true);
    }
}
