<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Repositories;

use PDO;

class TokenRepository
{
    private string $table;

    public function __construct(private PDO $pdo)
    {
        $this->table = ($_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp') . '_access_tokens';
    }

    /** Row key used for a WABA's business token. */
    public static function wabaKey(string $wabaId): string
    {
        return 'waba:' . $wabaId;
    }

    public function getLatest(string $userId): ?object
    {
        $stmt = $this->pdo->prepare("
            SELECT * FROM {$this->table}
            WHERE user_id = ?
            ORDER BY updated_at DESC
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $record = $stmt->fetch(PDO::FETCH_OBJ);
        return $record ?: null;
    }

    public function getForWaba(string $wabaId): ?object
    {
        return $this->getLatest(self::wabaKey($wabaId));
    }

    /**
     * @param string|null $expiresAt NULL for tokens that never expire.
     */
    public function save(string $userId, array $accessToken, ?string $expiresAt, ?string $wabaId = null): void
    {
        $existing = $this->getLatest($userId);
        $now = date('Y-m-d H:i:s');

        if ($existing) {
            $stmt = $this->pdo->prepare("
                UPDATE {$this->table}
                SET access_token = ?, expires_at = ?, updated_at = ?
                WHERE user_id = ?
            ");
            $stmt->execute([json_encode($accessToken), $expiresAt, $now, $userId]);

            if ($wabaId !== null) {
                $stmt = $this->pdo->prepare("UPDATE {$this->table} SET waba_id = ? WHERE user_id = ?");
                $stmt->execute([$wabaId, $userId]);
            }
            return;
        }

        if ($wabaId !== null) {
            $stmt = $this->pdo->prepare("
                INSERT INTO {$this->table} (user_id, waba_id, access_token, expires_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$userId, $wabaId, json_encode($accessToken), $expiresAt, $now, $now]);
            return;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO {$this->table} (user_id, access_token, expires_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$userId, json_encode($accessToken), $expiresAt, $now, $now]);
    }

    public function saveForWaba(string $wabaId, array $accessToken, ?string $expiresAt): void
    {
        $this->save(self::wabaKey($wabaId), $accessToken, $expiresAt, $wabaId);
    }

    public function delete(string $userId): void
    {
        $stmt = $this->pdo->prepare("
            DELETE FROM {$this->table} WHERE user_id = ?
        ");
        $stmt->execute([$userId]);
    }

    public function deleteForWaba(string $wabaId): void
    {
        $this->delete(self::wabaKey($wabaId));
    }
}
