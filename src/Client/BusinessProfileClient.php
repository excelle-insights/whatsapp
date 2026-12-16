<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Client;

class BusinessProfileClient extends BaseClient
{
    public function getProfile(string $phoneNumberId): object
    {
        return $this->sendRequest(
            'GET',
            "{$phoneNumberId}/whatsapp_business_profile"
        );
    }

    public function updateProfile(string $phoneNumberId, array $data): object
    {
        $payload = array_filter([
            'messaging_product' => 'whatsapp',
            'about'             => $data['about'] ?? null,
            'address'           => $data['address'] ?? null,
            'description'       => $data['description'] ?? null,
            'email'             => $data['email'] ?? null,
            'vertical'          => $data['vertical'] ?? null,
            'websites'          => !empty($data['websites']) ? $data['websites'] : null,
        ], fn($v) => $v !== null);

        return $this->sendRequest(
            'POST',
            "{$phoneNumberId}/whatsapp_business_profile",
            $payload
        );
    }

    public function getPhoneNumbers(string $wabaId): object
    {
        return $this->sendRequest(
            'GET',
            "{$wabaId}/phone_numbers?fields=id,display_phone_number,verified_name,status,platform_type,name_status,code_verification_status,is_on_biz_app"
        );
    }

    public function getPhoneNumber(string $phoneNumberId): object
    {
        return $this->sendRequest(
            'GET',
            "{$phoneNumberId}?fields=id,display_phone_number,verified_name,status,platform_type,name_status,code_verification_status,is_on_biz_app"
        );
    }

    public function registerPhoneNumber(string $phoneNumberId, string $pin): object
    {
        return $this->sendRequest(
            'POST',
            "{$phoneNumberId}/register",
            [
                'messaging_product' => 'whatsapp',
                'pin'               => $pin,
            ]
        );
    }

    public function getWabaInfo(string $wabaId): object
    {
        return $this->sendRequest(
            'GET',
            "{$wabaId}"
        );
    }

    public function resolveWabaFromPhone(string $phoneNumberId): object
    {
        return $this->sendRequest(
            'GET',
            "{$phoneNumberId}?fields=id,verified_name,display_phone_number,whatsapp_business_account{id,name}"
        );
    }

    public function listWabas(): object
    {
        $businesses = $this->sendRequest('GET', 'me/businesses?fields=id,name');
        $allWabas = ['data' => []];

        foreach ($businesses->data ?? [] as $business) {
            try {
                $result = $this->sendRequest(
                    'GET',
                    "{$business->id}/owned_whatsapp_business_accounts?fields=id,name,currency,timezone_id,message_template_namespace"
                );
                if (!empty($result->data)) {
                    array_push($allWabas['data'], ...$result->data);
                }
            } catch (\Throwable $e) {
                error_log("Skipping business {$business->id}: " . $e->getMessage());
            }
        }

        return (object) $allWabas;
    }

    public function verifyWaba(string $wabaId): object
    {
        return $this->sendRequest(
            'GET',
            "{$wabaId}"
        );
    }

    public function subscribeApp(string $id, ?string $overrideUri = null, ?string $verifyToken = null): object
    {
        $payload = [
            'messaging_product' => 'whatsapp',
        ];
        if ($overrideUri !== null) {
            $payload['override_callback_uri'] = $overrideUri;
        }
        if ($verifyToken !== null) {
            $payload['verify_token'] = $verifyToken;
        }

        return $this->sendRequest(
            'POST',
            "{$id}/subscribed_apps",
            $payload
        );
    }

    public function getSubscribedApps(string $id): object
    {
        return $this->sendRequest(
            'GET',
            "{$id}/subscribed_apps"
        );
    }

    public function debugToken(string $token): object
    {
        $appId = \ExcelleInsights\WhatsApp\Config\WhatsAppConfig::appId();
        $appSecret = \ExcelleInsights\WhatsApp\Config\WhatsAppConfig::appSecret();
        $appToken = $appId . '|' . $appSecret;

        return $this->sendRequest(
            'GET',
            "debug_token?input_token=" . urlencode($token) . "&access_token=" . urlencode($appToken)
        );
    }

    /**
     * Ask Meta to replay a coexistence number's WhatsApp Business app data:
     * sync_type "smb_app_state_sync" (contacts) or "history" (past chats).
     * Results arrive later as webhooks. Only allowed within 24 hours of
     * onboarding.
     */
    public function requestSmbAppDataSync(string $phoneNumberId, string $syncType): object
    {
        return $this->sendRequest(
            'POST',
            "{$phoneNumberId}/smb_app_data",
            [
                'messaging_product' => 'whatsapp',
                'sync_type'         => $syncType,
            ]
        );
    }

    /**
     * Take a Cloud API number off the platform. It stops sending and
     * receiving until it is registered again.
     */
    public function deregisterPhoneNumber(string $phoneNumberId): object
    {
        return $this->sendRequest('POST', "{$phoneNumberId}/deregister");
    }

    /** Stop this app receiving webhooks for a WABA. */
    public function unsubscribeApp(string $wabaId): object
    {
        return $this->sendRequest('DELETE', "{$wabaId}/subscribed_apps");
    }

    public function getHealthStatus(string $wabaId): object
    {
        return $this->sendRequest(
            'GET',
            "{$wabaId}?fields=health_status"
        );
    }
}
