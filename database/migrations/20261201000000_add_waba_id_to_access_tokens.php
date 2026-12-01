<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddWabaIdToAccessTokens extends AbstractMigration
{
    public function change(): void
    {
        $tableName = ($_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp') . '_access_tokens';
        $table = $this->table($tableName);
        if (!$table->exists()) {
            return;
        }

        if (!$table->hasColumn('waba_id')) {
            $table->addColumn('waba_id', 'string', ['limit' => 100, 'null' => true, 'after' => 'user_id']);
        }
        // Note: unique index changes depend on existing data; handle carefully in real deploy
        try {
            $table->removeIndex(['user_id'], ['name' => null]);
        } catch (\Throwable $e) {
            // ignore if different name
        }
        $table->update();
    }
}
