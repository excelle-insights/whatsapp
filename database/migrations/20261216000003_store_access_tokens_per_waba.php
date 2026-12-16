<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Finish per-WABA token storage started in 20261201000000.
 *
 * Embedded Signup returns a business token per onboarded customer, so tokens
 * are keyed by WABA (user_id = "waba:<id>", waba_id = <id>). The legacy
 * "default" row stays for installs that connected through the old OAuth flow
 * or WHATSAPP_ACCESS_TOKEN. Business tokens can be non-expiring, so
 * expires_at must allow NULL.
 */
final class StoreAccessTokensPerWaba extends AbstractMigration
{
    public function up(): void
    {
        $name = ($_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp') . '_access_tokens';
        if (!$this->hasTable($name)) {
            return;
        }

        $table = $this->table($name);
        if (!$table->hasColumn('waba_id')) {
            $table->addColumn('waba_id', 'string', ['limit' => 100, 'null' => true, 'after' => 'user_id']);
        }
        $table->changeColumn('expires_at', 'datetime', ['null' => true]);
        $table->update();

        $table = $this->table($name);
        if (!$table->hasIndexByName('idx_wa_token_waba_id')) {
            $table->addIndex(['waba_id'], ['name' => 'idx_wa_token_waba_id'])->update();
        }
    }

    public function down(): void
    {
        $name = ($_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp') . '_access_tokens';
        if (!$this->hasTable($name)) {
            return;
        }
        $table = $this->table($name);
        if ($table->hasIndexByName('idx_wa_token_waba_id')) {
            $table->removeIndexByName('idx_wa_token_waba_id')->update();
        }
    }
}
