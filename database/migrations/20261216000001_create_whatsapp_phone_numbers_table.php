<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * One row per connected WhatsApp business phone number.
 *
 * A WABA can hold several numbers and an install can connect several WABAs,
 * so numbers get their own table instead of the single phone_number_id
 * column on business_profiles. Each row tracks how the number was onboarded
 * (Cloud API registration or WhatsApp Business app coexistence), the
 * encrypted two-step verification PIN used to register it, and the state of
 * the coexistence contact/history syncs.
 */
final class CreateWhatsappPhoneNumbersTable extends AbstractMigration
{
    public function up(): void
    {
        $name = ($_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp') . '_phone_numbers';
        if ($this->hasTable($name)) {
            return;
        }

        $this->table($name)
            ->addColumn('phone_number_id', 'string', ['limit' => 100])
            ->addColumn('waba_id', 'string', ['limit' => 100])
            ->addColumn('profile_id', 'integer', ['null' => true])
            ->addColumn('display_phone_number', 'string', ['limit' => 50, 'null' => true])
            ->addColumn('verified_name', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('status', 'string', ['limit' => 50, 'default' => 'active'])
            ->addColumn('meta_status', 'string', ['limit' => 50, 'null' => true])
            ->addColumn('platform_type', 'string', ['limit' => 50, 'null' => true])
            ->addColumn('is_coexistence', 'integer', ['limit' => 1, 'default' => 0])
            ->addColumn('registration_status', 'string', ['limit' => 30, 'default' => 'pending'])
            ->addColumn('registration_error', 'text', ['null' => true])
            ->addColumn('pin_encrypted', 'text', ['null' => true])
            ->addColumn('contacts_sync_status', 'string', ['limit' => 30, 'null' => true])
            ->addColumn('history_sync_status', 'string', ['limit' => 30, 'null' => true])
            ->addColumn('history_sync_progress', 'integer', ['null' => true])
            ->addColumn('is_default_sender', 'integer', ['limit' => 1, 'default' => 0])
            ->addColumn('connected_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime', ['null' => true])
            ->addColumn('updated_at', 'datetime', ['null' => true])
            ->addIndex(['phone_number_id'], ['unique' => true, 'name' => 'uniq_wa_phone_number_id'])
            ->addIndex(['waba_id'], ['name' => 'idx_wa_phone_waba_id'])
            ->create();
    }

    public function down(): void
    {
        $name = ($_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp') . '_phone_numbers';
        if ($this->hasTable($name)) {
            $this->table($name)->drop()->save();
        }
    }
}
