<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Scope conversations, messages and queued sends to the business number they
 * belong to, so an install can send and receive on every connected number at
 * once. A NULL value means a thread created before multi-number support; the
 * first business number that sees the contact again claims it (see
 * ConversationRepository::findBySender).
 */
final class AddBusinessPhoneNumberIdToThreads extends AbstractMigration
{
    public function up(): void
    {
        $prefix = $_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp';

        foreach (['_conversations', '_messages', '_queue'] as $suffix) {
            $name = $prefix . $suffix;
            if (!$this->hasTable($name)) {
                continue;
            }
            $table = $this->table($name);
            if ($table->hasColumn('business_phone_number_id')) {
                continue;
            }
            $table->addColumn('business_phone_number_id', 'string', ['limit' => 100, 'null' => true])
                ->addIndex(['business_phone_number_id'], ['name' => 'idx' . $suffix . '_business_phone'])
                ->update();
        }
    }

    public function down(): void
    {
        $prefix = $_ENV['WHATSAPP_TABLE_PREFIX'] ?? 'whatsapp';

        foreach (['_conversations', '_messages', '_queue'] as $suffix) {
            $name = $prefix . $suffix;
            if (!$this->hasTable($name)) {
                continue;
            }
            $table = $this->table($name);
            if ($table->hasColumn('business_phone_number_id')) {
                $table->removeIndexByName('idx' . $suffix . '_business_phone')
                    ->removeColumn('business_phone_number_id')
                    ->update();
            }
        }
    }
}
