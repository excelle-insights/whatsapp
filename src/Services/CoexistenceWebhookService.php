<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Services;

use ExcelleInsights\WhatsApp\Repositories\BusinessProfileRepository;
use ExcelleInsights\WhatsApp\Repositories\ContactRepository;
use ExcelleInsights\WhatsApp\Repositories\ConversationRepository;
use ExcelleInsights\WhatsApp\Repositories\MessageRepository;
use ExcelleInsights\WhatsApp\Repositories\PhoneNumberRepository;

/**
 * Webhooks specific to coexistence numbers (numbers also running the
 * WhatsApp Business app) plus account_update:
 *
 *  - smb_message_echoes: messages the business sent from the phone app.
 *    Stored as outbound messages in that number's conversation; photos,
 *    videos, voice notes and documents are downloaded like inbound media.
 *  - history: past chats replayed after onboarding. Stored in each
 *    customer's conversation without touching unread counts or sessions.
 *  - smb_app_state_sync: the phone app's contacts. Upserted into contacts;
 *    the results are returned so the host app can match them to its own
 *    records (e.g. leads).
 *  - account_update: marks a WABA and its numbers disconnected when the
 *    business removes the app, and active again when it is re-added.
 *
 * Every handler returns a list of plain result objects describing what was
 * stored, for the host app to act on.
 */
class CoexistenceWebhookService
{
    private const DISCONNECT_EVENTS = ['PARTNER_REMOVED', 'PARTNER_APP_UNINSTALLED', 'ACCOUNT_OFFBOARDED', 'ACCOUNT_DELETED'];
    private const CONNECT_EVENTS = ['PARTNER_ADDED', 'PARTNER_APP_INSTALLED'];

    public function __construct(
        private ConversationRepository $conversations,
        private MessageRepository $messages,
        private ContactRepository $contacts,
        private PhoneNumberRepository $phones,
        private BusinessProfileRepository $profiles,
        private ?MediaService $media = null,
    ) {}

    public static function handles(string $field): bool
    {
        return in_array($field, ['smb_message_echoes', 'history', 'smb_app_state_sync', 'account_update'], true);
    }

    /**
     * @param string|null $wabaId entry[].id of the original envelope, when known.
     * @return list<object>
     */
    public function handle(string $field, array $value, ?string $wabaId = null): array
    {
        return match ($field) {
            'smb_message_echoes' => $this->handleEchoes($value),
            'history'            => $this->handleHistory($value),
            'smb_app_state_sync' => $this->handleStateSync($value),
            'account_update'     => $this->handleAccountUpdate($value, $wabaId),
            default              => [],
        };
    }

    /** @return list<object> */
    private function handleEchoes(array $value): array
    {
        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        if ($phoneNumberId === '') {
            return [(object) ['type' => 'smb_message_echo', 'status' => 'ignored', 'reason' => 'no_phone_number_id']];
        }

        $results = [];
        foreach ($value['message_echoes'] ?? [] as $msg) {
            $customer = $this->digits((string) ($msg['to'] ?? ''));
            if ($customer === '') {
                $results[] = (object) ['type' => 'smb_message_echo', 'status' => 'ignored', 'reason' => 'no_recipient'];
                continue;
            }
            $results[] = $this->storeMessage('smb_message_echo', $phoneNumberId, $customer, null, $msg, 'outbound', 'sent', true);
        }
        return $results;
    }

    /** @return list<object> */
    private function handleHistory(array $value): array
    {
        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        $businessNumber = $this->digits((string) ($value['metadata']['display_phone_number'] ?? ''));
        if ($phoneNumberId === '') {
            return [(object) ['type' => 'history', 'status' => 'ignored', 'reason' => 'no_phone_number_id']];
        }

        $results = [];
        foreach ($value['history'] ?? [] as $chunk) {
            if (!empty($chunk['errors'])) {
                // e.g. 2593109: the business chose not to share chat history.
                $this->phones->update($phoneNumberId, ['history_sync_status' => 'declined']);
                $results[] = (object) ['type' => 'history', 'status' => 'declined', 'errors' => $chunk['errors']];
                continue;
            }

            $meta = $chunk['metadata'] ?? [];
            $progress = isset($meta['progress']) ? (int) $meta['progress'] : null;
            $this->phones->update($phoneNumberId, [
                'history_sync_status'   => $progress !== null && $progress >= 100 ? 'completed' : 'in_progress',
                'history_sync_progress' => $progress,
            ]);

            foreach ($chunk['threads'] ?? [] as $thread) {
                $customer = $this->digits((string) ($thread['id'] ?? ''));
                if ($customer === '') {
                    continue;
                }
                foreach ($thread['messages'] ?? [] as $msg) {
                    $from = $this->digits((string) ($msg['from'] ?? ''));
                    $outbound = $from !== '' && $from !== $customer
                        && ($businessNumber === '' || $from === $businessNumber);
                    $status = strtolower((string) ($msg['history_context']['status'] ?? ($outbound ? 'sent' : 'received')));
                    $results[] = $this->storeMessage(
                        'history',
                        $phoneNumberId,
                        $customer,
                        null,
                        $msg,
                        $outbound ? 'outbound' : 'inbound',
                        $status
                    );
                }
            }
        }
        return $results;
    }

    /** @return list<object> */
    private function handleStateSync(array $value): array
    {
        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        if ($phoneNumberId !== '') {
            $this->phones->update($phoneNumberId, ['contacts_sync_status' => 'received']);
        }

        $results = [];
        foreach ($value['state_sync'] ?? [] as $item) {
            if (($item['type'] ?? '') !== 'contact') {
                continue;
            }
            $contact = $item['contact'] ?? [];
            $phone = $this->digits((string) ($contact['phone_number'] ?? ''));
            $name = trim((string) ($contact['full_name'] ?? ($contact['first_name'] ?? '')));
            $action = (string) ($item['action'] ?? 'add');
            if ($phone === '') {
                continue;
            }

            $row = $this->contacts->findByPhone($phone);
            if ($action !== 'remove') {
                if ($row) {
                    if ($name !== '' && empty($row->contact_name)) {
                        $this->contacts->updateName((int) $row->id, $name);
                    }
                    $contactId = (int) $row->id;
                } else {
                    $contactId = $this->contacts->create([
                        'phone'        => $phone,
                        'contact_name' => $name !== '' ? $name : null,
                        'is_opted_in'  => 1,
                    ]);
                }
            } else {
                $contactId = $row ? (int) $row->id : null;
            }

            $results[] = (object) [
                'type'            => 'contact',
                'action'          => $action,
                'phone'           => $phone,
                'name'            => $name !== '' ? $name : null,
                'contact_id'      => $contactId,
                'phone_number_id' => $phoneNumberId !== '' ? $phoneNumberId : null,
            ];
        }
        return $results;
    }

    /** @return list<object> */
    private function handleAccountUpdate(array $value, ?string $wabaId): array
    {
        $event = strtoupper((string) ($value['event'] ?? ''));
        $wabaId = (string) ($value['waba_info']['waba_id'] ?? $wabaId ?? '');

        $status = null;
        if (in_array($event, self::DISCONNECT_EVENTS, true)) {
            $status = 'disconnected';
        } elseif (in_array($event, self::CONNECT_EVENTS, true)) {
            $status = 'active';
        }

        if ($status !== null && $wabaId !== '') {
            $this->phones->setStatusForWaba($wabaId, $status);
            $profile = $this->profiles->findByWabaId($wabaId);
            if ($profile) {
                $this->profiles->update((int) $profile->id, ['status' => $status]);
            }
        }

        return [(object) [
            'type'    => 'account_update',
            'event'   => $event,
            'waba_id' => $wabaId !== '' ? $wabaId : null,
            'status'  => $status ?? 'recorded',
        ]];
    }

    private function storeMessage(
        string $type,
        string $phoneNumberId,
        string $customer,
        ?string $name,
        array $msg,
        string $direction,
        string $deliveryStatus,
        bool $downloadMedia = false
    ): object {
        $waMessageId = (string) ($msg['id'] ?? '');
        if ($waMessageId !== '' && $this->messages->findByWaMessageId($waMessageId)) {
            return (object) ['type' => $type, 'status' => 'duplicate', 'wa_message_id' => $waMessageId];
        }

        $sentAt = !empty($msg['timestamp'])
            ? date('Y-m-d H:i:s', (int) $msg['timestamp'])
            : date('Y-m-d H:i:s');

        $conversation = $this->conversations->findByPhone($customer, $phoneNumberId);
        if ($conversation) {
            $conversationId = (int) $conversation->id;
            if (empty($conversation->business_phone_number_id)) {
                $this->conversations->claimBusinessNumber($conversationId, $phoneNumberId);
            }
            if ((string) $conversation->last_message_at < $sentAt) {
                $this->conversations->touchLastMessage($conversationId, $sentAt);
            }
        } else {
            $contact = $this->contacts->findByPhone($customer);
            $conversationId = $this->conversations->create([
                'contact_phone'            => $customer,
                'contact_name'             => $name ?? ($contact->contact_name ?? null),
                'last_message_at'          => $sentAt,
                'status'                   => 'active',
                'unread_count'             => 0,
                'business_phone_number_id' => $phoneNumberId,
            ]);
        }

        [$body, $mediaType, $mediaId, $caption] = $this->content($msg);

        // Echoes arrive as they are sent, while Meta still serves the file.
        // History is not downloaded here: it can replay many old files in
        // one burst; its media ids are kept for the host to fetch later.
        $download = ['media_url' => null, 'media_mime_type' => null, 'media_file_size' => null];
        $mediaError = null;
        if ($downloadMedia && $mediaId && $this->media) {
            try {
                $download = $this->media->downloadForPhoneNumber($phoneNumberId, (string) $mediaId, (string) $mediaType, $caption);
            } catch (\Throwable $e) {
                $mediaError = $e->getMessage();
            }
        }

        $localId = $this->messages->create([
            'conversation_id'          => $conversationId,
            'direction'                => $direction,
            'message_body'             => $body,
            'message_type'             => (string) ($msg['type'] ?? 'text'),
            'media_type'               => $mediaType,
            'caption'                  => $caption,
            'wa_media_id'              => $mediaId,
            'media_url'                => $download['media_url'] ?? null,
            'media_mime_type'          => $download['media_mime_type'] ?? null,
            'media_file_size'          => $download['media_file_size'] ?? null,
            'wa_message_id'            => $waMessageId !== '' ? $waMessageId : null,
            'delivery_status'          => $deliveryStatus,
            'sent_at'                  => $sentAt,
            'author_id'                => 0,
            'business_phone_number_id' => $phoneNumberId,
        ]);

        return (object) [
            'type'            => $type,
            'status'          => 'stored',
            'direction'       => $direction,
            'message_id'      => $localId,
            'wa_message_id'   => $waMessageId !== '' ? $waMessageId : null,
            'conversation_id' => $conversationId,
            'contact_phone'   => $customer,
            'phone_number_id' => $phoneNumberId,
            'body'            => $body,
            'media_type'      => $mediaType,
            'media_url'       => $download['media_url'] ?? null,
            'media_error'     => $mediaError,
        ];
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string} body, media type, media id, caption */
    private function content(array $msg): array
    {
        $type = (string) ($msg['type'] ?? 'text');

        if ($type === 'text') {
            return [(string) ($msg['text']['body'] ?? ''), null, null, null];
        }
        if (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
            $caption = $msg[$type]['caption'] ?? null;
            return [$caption, $type, $msg[$type]['id'] ?? null, $caption];
        }
        if ($type === 'interactive') {
            $i = $msg['interactive'] ?? [];
            return [$i['button_reply']['title'] ?? ($i['list_reply']['title'] ?? null), null, null, null];
        }
        if ($type === 'button') {
            return [$msg['button']['text'] ?? null, null, null, null];
        }
        if ($type === 'location') {
            $loc = $msg['location'] ?? [];
            return [trim(($loc['name'] ?? '') . ' ' . ($loc['latitude'] ?? '') . ',' . ($loc['longitude'] ?? '')), null, null, null];
        }
        return [null, null, null, null];
    }

    private function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }
}
