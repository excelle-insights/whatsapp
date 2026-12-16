<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Tests\Support;

use PDO;

/**
 * In-memory SQLite copy of the tables the services touch, shaped like the
 * phinx migrations (including the multi-number columns).
 */
final class TestDatabase
{
    public static function create(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);

        $pdo->exec("CREATE TABLE whatsapp_business_profiles (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, waba_id TEXT UNIQUE, business_id TEXT,
            phone_number_id TEXT, phone_number TEXT, currency TEXT, timezone_id TEXT,
            status TEXT DEFAULT 'active', created_at TEXT, updated_at TEXT)");

        $pdo->exec("CREATE TABLE whatsapp_access_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, waba_id TEXT, profile_id INTEGER,
            access_token TEXT, expires_at TEXT NULL, created_at TEXT, updated_at TEXT)");

        $pdo->exec("CREATE TABLE whatsapp_phone_numbers (
            id INTEGER PRIMARY KEY AUTOINCREMENT, phone_number_id TEXT UNIQUE, waba_id TEXT, profile_id INTEGER,
            display_phone_number TEXT, verified_name TEXT, status TEXT DEFAULT 'active', meta_status TEXT,
            platform_type TEXT, is_coexistence INTEGER DEFAULT 0, registration_status TEXT DEFAULT 'pending',
            registration_error TEXT, pin_encrypted TEXT, contacts_sync_status TEXT, history_sync_status TEXT,
            history_sync_progress INTEGER, is_default_sender INTEGER DEFAULT 0, connected_at TEXT,
            created_at TEXT, updated_at TEXT)");

        $pdo->exec("CREATE TABLE whatsapp_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT, contact_phone TEXT, contact_user_id TEXT, wa_username TEXT,
            is_username_only INTEGER DEFAULT 0, contact_name TEXT, lead_id INTEGER, last_message_at TEXT,
            session_expires_at TEXT, status TEXT DEFAULT 'active', unread_count INTEGER DEFAULT 0,
            created_at TEXT, business_phone_number_id TEXT)");

        $pdo->exec("CREATE TABLE whatsapp_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER DEFAULT 0, direction TEXT,
            message_body TEXT, message_type TEXT, media_type TEXT, media_url TEXT, media_mime_type TEXT,
            media_file_size INTEGER, caption TEXT, wa_media_id TEXT, template_id INTEGER, wa_message_id TEXT,
            delivery_status TEXT, sent_at TEXT, author_id INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT,
            business_phone_number_id TEXT)");

        $pdo->exec("CREATE TABLE whatsapp_contacts (
            id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT, user_id TEXT, wa_username TEXT, lead_id INTEGER,
            client_id INTEGER, contact_name TEXT, is_opted_in INTEGER DEFAULT 1, created_at TEXT)");

        return $pdo;
    }
}
