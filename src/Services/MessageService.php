<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Services;

use ExcelleInsights\WhatsApp\Client\MessageClient;
use ExcelleInsights\WhatsApp\Repositories\MessageRepository;
use ExcelleInsights\WhatsApp\Repositories\BusinessProfileRepository;
use ExcelleInsights\WhatsApp\Validation\MessageValidator;

class MessageService
{
    public function __construct(
        private MessageRepository $messages,
        private BusinessProfileRepository $profiles,
        private SenderResolver $senders,
        private MediaService $media,
    ) {}

    public function sendText(int $conversationId, string $to, string $text, ?string $fromPhoneNumberId = null): object
    {
        MessageValidator::validateText($to, $text);

        return $this->dispatch($conversationId, $fromPhoneNumberId, [
            'message_body' => $text,
            'message_type' => 'text',
        ], fn(MessageClient $client, string $from) => $client->sendText($from, $to, $text));
    }

    public function sendTemplate(
        int $conversationId,
        string $to,
        string $templateName,
        array $params = [],
        ?string $fromPhoneNumberId = null
    ): object {
        MessageValidator::validateTemplate($to, $templateName);

        return $this->dispatch($conversationId, $fromPhoneNumberId, [
            'message_body' => $templateName,
            'message_type' => 'template',
        ], fn(MessageClient $client, string $from) => $client->sendTemplate($from, $to, $templateName, $params));
    }

    public function sendMedia(
        int $conversationId,
        string $to,
        string $type,
        string $mediaId,
        ?string $caption = null,
        ?string $filename = null,
        ?string $fromPhoneNumberId = null
    ): object {
        MessageValidator::validateMedia($to, $type, $mediaId);

        return $this->dispatch($conversationId, $fromPhoneNumberId, [
            'message_body' => $caption,
            'message_type' => $type,
            'wa_media_id'  => $mediaId,
        ], fn(MessageClient $client, string $from) => $client->sendMedia($from, $to, $type, $mediaId, $caption, $filename));
    }

    public function sendMediaByLink(
        int $conversationId,
        string $to,
        string $type,
        string $link,
        ?string $caption = null,
        ?string $filename = null,
        ?string $fromPhoneNumberId = null
    ): object {
        MessageValidator::validateMedia($to, $type, $link);

        return $this->dispatch($conversationId, $fromPhoneNumberId, [
            'message_body' => $caption,
            'message_type' => $type,
            'wa_media_id'  => $link,
        ], fn(MessageClient $client, string $from) => $client->sendMediaByLink($from, $to, $type, $link, $caption, $filename));
    }

    /**
     * Upload media to the number it will be sent from. Accepts a profile id
     * (legacy) or, with $phoneNumberId, any connected number.
     */
    public function uploadMedia(int $profileId, string $filePath, string $mimeType, ?string $phoneNumberId = null): object
    {
        if ($phoneNumberId === null) {
            $profile = $this->profiles->find($profileId);
            $phoneNumberId = $profile->phone_number_id ?? null;
        }

        if (!$phoneNumberId) {
            return (object)[
                'status' => 'failed',
                'error'  => 'Business profile not found or no phone number configured',
            ];
        }

        try {
            $response = $this->senders->messageClient($phoneNumberId)->uploadMedia($phoneNumberId, $filePath, $mimeType);

            return (object)[
                'status'   => 'uploaded',
                'media_id' => $response->id ?? null,
                'data'     => $response,
            ];
        } catch (\Throwable $e) {
            return (object)[
                'status' => 'failed',
                'error'  => $e->getMessage(),
            ];
        }
    }

    /**
     * Store an outbound row, send it from the right number, then record the
     * result. The sending number is, in order: the caller's choice, the
     * conversation's own number, the default sender.
     */
    private function dispatch(int $conversationId, ?string $fromPhoneNumberId, array $row, callable $send): object
    {
        $from = $fromPhoneNumberId ?: $this->senders->senderForConversation($conversationId);

        if (!$from) {
            return (object)[
                'status' => 'failed',
                'error'  => 'No WhatsApp business number is connected',
            ];
        }

        $localId = $this->messages->create($row + [
            'conversation_id'          => $conversationId,
            'direction'                => 'outbound',
            'delivery_status'          => 'pending',
            'author_id'                => 0,
            'business_phone_number_id' => $from,
        ]);

        try {
            $response = $send($this->senders->messageClient($from), $from);

            if (isset($response->messages[0]->id)) {
                $this->messages->updateWaMessageId($localId, $response->messages[0]->id, 'sent');
            }

            return (object)[
                'status'          => 'sent',
                'local_id'        => $localId,
                'wa_message_id'   => $response->messages[0]->id ?? null,
                'phone_number_id' => $from,
                'data'            => $response,
            ];
        } catch (\Throwable $e) {
            $this->messages->updateStatus($localId, 'failed');

            return (object)[
                'status'          => 'failed',
                'local_id'        => $localId,
                'phone_number_id' => $from,
                'error'           => $e->getMessage(),
            ];
        }
    }

    public function processIncoming(array $payload): array
    {
        $results = [];

        $entries = $payload['entry'] ?? [];

        foreach ($entries as $entry) {
            $changes = $entry['changes'] ?? [];

            foreach ($changes as $change) {
                $value = $change['value'] ?? [];

                $messages = $value['messages'] ?? [];
                foreach ($messages as $msg) {
                    $result = $this->handleIncomingMessage($value, $msg, $entry);
                    $results[] = $result;
                }

                $statuses = $value['statuses'] ?? [];
                foreach ($statuses as $status) {
                    $result = $this->handleStatusUpdate($status);
                    $results[] = $result;
                }
            }
        }

        return $results;
    }

    public function handleIncomingMessageFromWebhook(array $entry, array $value, array $msg): object
    {
        return $this->handleIncomingMessage($value, $msg, $entry);
    }

    public function handleStatusUpdatePublic(array $status): object
    {
        return $this->handleStatusUpdate($status);
    }

    private function handleIncomingMessage(array $value, array $msg, ?array $entry = null): object
    {
        $metadata      = $value['metadata'] ?? [];
        $phoneNumberId = (string) ($metadata['phone_number_id'] ?? '');
        $from     = $msg['from'] ?? '';
        $msgId    = $msg['id'] ?? '';
        $type     = $msg['type'] ?? 'unknown';

        $contact      = $value['contacts'][0] ?? [];
        $waId         = $contact['wa_id'] ?? '';
        $senderUserId = $msg['from_user_id'] ?? ($contact['user_id'] ?? '');
        $waUsername   = $contact['profile']['username'] ?? '';
        $senderPhone  = $from !== '' ? $from : $waId;

        $body = null;
        $mediaId = null;
        $mediaType = null;
        $mediaMimeType = null;
        $caption = null;

        switch ($type) {
            case 'text':
                $body = $msg['text']['body'] ?? '';
                break;
            case 'image':
            case 'video':
            case 'document':
            case 'audio':
            case 'sticker':
                $mediaId      = $msg[$type]['id'] ?? null;
                $mediaMimeType = $msg[$type]['mime_type'] ?? null;
                $caption      = $msg[$type]['caption'] ?? null;
                $mediaType    = $type;
                break;
            case 'interactive':
                $interactive = $msg['interactive'] ?? [];
                if (isset($interactive['button_reply'])) {
                    $body = $interactive['button_reply']['title'] ?? '';
                } elseif (isset($interactive['list_reply'])) {
                    $body = $interactive['list_reply']['title'] ?? '';
                }
                break;
        }

        $existing = $this->messages->findByWaMessageId($msgId);
        if ($existing) {
            return (object)[
                'status'  => 'duplicate',
                'wa_message_id' => $msgId,
                'message' => 'Message already processed',
            ];
        }

        $mediaDownload = null;
        if ($mediaId && $phoneNumberId !== '') {
            try {
                $mediaDownload = $this->media->downloadForPhoneNumber(
                    $phoneNumberId,
                    $mediaId,
                    $mediaType ?? $type,
                    $caption,
                );
            } catch (\Throwable $e) {
                error_log("WhatsApp media download failed: " . $e->getMessage());
            }
        }

        $this->messages->create([
            'conversation_id'  => 0,
            'direction'        => 'inbound',
            'message_body'     => $body ?? $caption,
            'message_type'     => $type,
            'media_type'       => $mediaDownload['media_type'] ?? $mediaType,
            'media_url'        => $mediaDownload['media_url'] ?? null,
            'media_mime_type'  => $mediaDownload['media_mime_type'] ?? $mediaMimeType,
            'media_file_size'  => $mediaDownload['media_file_size'] ?? null,
            'caption'          => $caption,
            'wa_media_id'      => $mediaDownload['wa_media_id'] ?? $mediaId,
            'wa_message_id'    => $msgId,
            'delivery_status'  => 'received',
            'author_id'        => 0,
        ] + ($phoneNumberId !== '' ? ['business_phone_number_id' => $phoneNumberId] : []));

        return (object)[
            'status'          => 'received',
            'wa_message_id'   => $msgId,
            'phone_number_id' => $phoneNumberId !== '' ? $phoneNumberId : null,
            'from'            => $senderPhone,
            'sender_phone'    => $senderPhone !== '' ? $senderPhone : null,
            'sender_user_id'  => $senderUserId !== '' ? $senderUserId : null,
            'wa_username'     => $waUsername !== '' ? $waUsername : null,
            'is_username_only' => ($senderPhone === '' && $senderUserId !== ''),
            'type'            => $type,
            'body'            => $body,
            'media_type'      => $mediaDownload['media_type'] ?? $mediaType,
            'media_url'       => $mediaDownload['media_url'] ?? null,
            'media_mime_type' => $mediaDownload['media_mime_type'] ?? $mediaMimeType,
            'caption'         => $caption,
        ];
    }

    private function handleStatusUpdate(array $status): object
    {
        $waMessageId = $status['id'] ?? '';
        $statusStr   = $status['status'] ?? '';
        $conversation = $status['conversation'] ?? null;

        if (!$waMessageId || !$statusStr) {
            return (object)[
                'status' => 'ignored',
            ];
        }

        $local = $this->messages->findByWaMessageId($waMessageId);
        if ($local) {
            $this->messages->updateStatus($local->id, $statusStr);
        }

        return (object)[
            'status'     => 'updated',
            'wa_message_id' => $waMessageId,
            'new_status' => $statusStr,
            'conversation' => $conversation,
        ];
    }
}
