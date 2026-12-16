<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Services;

use ExcelleInsights\WhatsApp\Auth\Authentication;
use ExcelleInsights\WhatsApp\Client\BusinessProfileClient;
use ExcelleInsights\WhatsApp\Client\MessageClient;
use ExcelleInsights\WhatsApp\Contracts\HttpClientInterface;
use ExcelleInsights\WhatsApp\Repositories\BusinessProfileRepository;
use ExcelleInsights\WhatsApp\Repositories\ConversationRepository;
use ExcelleInsights\WhatsApp\Repositories\PhoneNumberRepository;

/**
 * Works out which business number a send should go out from and builds
 * API clients authenticated with that number's WABA token.
 *
 * Every connected number can send and receive at the same time: a reply goes
 * out from the number the conversation belongs to; a brand-new conversation
 * uses the default sender (or the number the caller names).
 */
class SenderResolver
{
    public function __construct(
        private Authentication $auth,
        private PhoneNumberRepository $phones,
        private BusinessProfileRepository $profiles,
        private ConversationRepository $conversations,
        private HttpClientInterface $http,
        private string $graphApi,
        private string $apiVersion,
    ) {}

    public function wabaIdForPhoneNumber(string $phoneNumberId): ?string
    {
        try {
            $row = $this->phones->find($phoneNumberId);
            if ($row && !empty($row->waba_id)) {
                return (string) $row->waba_id;
            }
        } catch (\PDOException $e) {
            // phone_numbers table not migrated yet: fall back to profiles.
        }

        $profile = $this->profiles->findByPhoneNumberId($phoneNumberId);
        return $profile && !empty($profile->waba_id) ? (string) $profile->waba_id : null;
    }

    public function authForPhoneNumber(?string $phoneNumberId): Authentication
    {
        if ($phoneNumberId === null || $phoneNumberId === '') {
            return $this->auth;
        }
        return $this->auth->forWaba($this->wabaIdForPhoneNumber($phoneNumberId));
    }

    public function authForWaba(?string $wabaId): Authentication
    {
        return $this->auth->forWaba($wabaId);
    }

    public function messageClient(?string $phoneNumberId): MessageClient
    {
        return new MessageClient($this->graphApi, $this->apiVersion, $this->authForPhoneNumber($phoneNumberId), $this->http);
    }

    public function businessClientForWaba(?string $wabaId): BusinessProfileClient
    {
        return new BusinessProfileClient($this->graphApi, $this->apiVersion, $this->authForWaba($wabaId), $this->http);
    }

    /**
     * The default sending number: the active number flagged as default, else
     * the first active number, else the legacy single-profile number.
     */
    public function defaultSenderId(): ?string
    {
        try {
            $row = $this->phones->defaultSender();
            if ($row) {
                return (string) $row->phone_number_id;
            }
        } catch (\PDOException $e) {
            // phone_numbers table not migrated yet.
        }

        $profile = $this->profiles->getFirst();
        return $profile && !empty($profile->phone_number_id) ? (string) $profile->phone_number_id : null;
    }

    /**
     * Number a conversation's messages must go out from. Falls back to the
     * default sender for legacy threads with no number assigned.
     */
    public function senderForConversation(?int $conversationId): ?string
    {
        if ($conversationId !== null && $conversationId > 0) {
            $conversation = $this->conversations->findById($conversationId);
            if ($conversation && !empty($conversation->business_phone_number_id)) {
                return (string) $conversation->business_phone_number_id;
            }
        }

        return $this->defaultSenderId();
    }
}
