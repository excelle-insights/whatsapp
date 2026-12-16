<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Repositories;

use PDO;

/**
 * Connected business phone numbers (one row per Meta phone_number_id).
 */
class PhoneNumberRepository
{
    private const COLUMNS = [
        'phone_number_id', 'waba_id', 'profile_id', 'display_phone_number', 'verified_name',
        'status', 'meta_status', 'platform_type', 'is_coexistence', 'registration_status',
        'registration_error', 'pin_encrypted', 'contacts_sync_status', 'history_sync_status',
        'history_sync_progress', 'is_default_sender', 'connected_at',
    ];

    private string $table;

    public function __construct(private PDO $pdo)
    {
        $this->table = ($_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp') . '_phone_numbers';
    }

    public function find(string $phoneNumberId): ?object
    {
        if ($phoneNumberId === '') {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table} WHERE phone_number_id = ?");
        $stmt->execute([$phoneNumberId]);
        return $stmt->fetch(PDO::FETCH_OBJ) ?: null;
    }

    /**
     * Match a number by its display form (digits only), e.g. the `from` of a
     * coexistence echo or history message.
     */
    public function findByDisplayNumber(string $number): ?object
    {
        $digits = preg_replace('/\D/', '', $number);
        if ($digits === '') {
            return null;
        }
        foreach ($this->all() as $row) {
            if (preg_replace('/\D/', '', (string) $row->display_phone_number) === $digits) {
                return $row;
            }
        }
        return null;
    }

    /** @return list<object> */
    public function all(): array
    {
        return $this->pdo->query("SELECT * FROM {$this->table} ORDER BY id ASC")->fetchAll(PDO::FETCH_OBJ);
    }

    /** @return list<object> Numbers that can send and receive right now. */
    public function active(): array
    {
        $stmt = $this->pdo->query("
            SELECT * FROM {$this->table}
            WHERE status = 'active'
            ORDER BY is_default_sender DESC, id ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    /** @return list<object> */
    public function byWaba(string $wabaId): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table} WHERE waba_id = ? ORDER BY id ASC");
        $stmt->execute([$wabaId]);
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public function defaultSender(): ?object
    {
        $stmt = $this->pdo->query("
            SELECT * FROM {$this->table}
            WHERE status = 'active'
            ORDER BY is_default_sender DESC, id ASC
            LIMIT 1
        ");
        return $stmt->fetch(PDO::FETCH_OBJ) ?: null;
    }

    public function hasDefaultSender(): bool
    {
        return (bool) $this->pdo
            ->query("SELECT COUNT(*) FROM {$this->table} WHERE is_default_sender = 1 AND status = 'active'")
            ->fetchColumn();
    }

    public function setDefaultSender(string $phoneNumberId): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec("UPDATE {$this->table} SET is_default_sender = 0");
            $stmt = $this->pdo->prepare("UPDATE {$this->table} SET is_default_sender = 1 WHERE phone_number_id = ?");
            $stmt->execute([$phoneNumberId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Insert or update a number. Only the keys present in $data are written
     * on update, so callers can refresh Meta fields without touching sync or
     * registration state.
     */
    public function upsert(string $phoneNumberId, array $data): object
    {
        $data = array_intersect_key($data, array_flip(self::COLUMNS));
        $now = date('Y-m-d H:i:s');
        $existing = $this->find($phoneNumberId);

        if ($existing) {
            unset($data['phone_number_id']);
            if ($data) {
                $sets = [];
                $params = [':pnid' => $phoneNumberId, ':updated_at' => $now];
                foreach ($data as $column => $value) {
                    $sets[] = "{$column} = :{$column}";
                    $params[':' . $column] = $value;
                }
                $sets[] = 'updated_at = :updated_at';
                $stmt = $this->pdo->prepare(
                    "UPDATE {$this->table} SET " . implode(', ', $sets) . " WHERE phone_number_id = :pnid"
                );
                $stmt->execute($params);
            }
        } else {
            if (empty($data['waba_id'])) {
                throw new \InvalidArgumentException('waba_id is required to add a phone number');
            }
            $data['phone_number_id'] = $phoneNumberId;
            $data['connected_at'] = $data['connected_at'] ?? $now;
            $data['created_at'] = $now;
            $data['updated_at'] = $now;
            $columns = array_keys($data);
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$this->table} (" . implode(', ', $columns) . ")
                 VALUES (" . implode(', ', array_map(static fn($c) => ':' . $c, $columns)) . ")"
            );
            $params = [];
            foreach ($data as $column => $value) {
                $params[':' . $column] = $value;
            }
            $stmt->execute($params);
        }

        return $this->find($phoneNumberId);
    }

    public function update(string $phoneNumberId, array $data): void
    {
        if ($this->find($phoneNumberId)) {
            $this->upsert($phoneNumberId, $data);
        }
    }

    public function setStatusForWaba(string $wabaId, string $status): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE {$this->table} SET status = ?, updated_at = ? WHERE waba_id = ?
        ");
        $stmt->execute([$status, date('Y-m-d H:i:s'), $wabaId]);
    }

    public function count(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$this->table}")->fetchColumn();
    }
}
