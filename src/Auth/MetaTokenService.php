<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Auth;

use ExcelleInsights\WhatsApp\Config\WhatsAppConfig;

/**
 * Token calls that carry the app secret or a raw access token in the request.
 *
 * These deliberately bypass the logged HTTP client so secrets and tokens are
 * never written to http_request_logs.
 */
class MetaTokenService
{
    /**
     * Exchange an Embedded Signup authorization code for the customer's
     * business token. The popup flow has no redirect_uri, so none is sent.
     *
     * @return array{access_token: string, token_type?: string, expires_in?: int}
     */
    public function exchangeCode(string $code): array
    {
        $data = $this->request('POST', 'oauth/access_token', [
            'client_id'     => WhatsAppConfig::appId(),
            'client_secret' => WhatsAppConfig::appSecret(),
            'code'          => $code,
        ]);

        if (empty($data['access_token'])) {
            throw new \RuntimeException(
                'Failed to exchange authorization code: ' . ($data['error']['message'] ?? 'Unknown error')
            );
        }

        return $data;
    }

    /**
     * WABA ids the token was granted for, read from debug_token's granular
     * scopes. Used when the signup session did not report a WABA id.
     *
     * @return list<string>
     */
    public function grantedWabaIds(string $accessToken): array
    {
        $data = $this->request('GET', 'debug_token', [
            'input_token'  => $accessToken,
            'access_token' => WhatsAppConfig::appId() . '|' . WhatsAppConfig::appSecret(),
        ]);

        $ids = [];
        foreach ($data['data']['granular_scopes'] ?? [] as $scope) {
            if (in_array($scope['scope'] ?? '', ['whatsapp_business_management', 'whatsapp_business_messaging'], true)) {
                foreach ($scope['target_ids'] ?? [] as $id) {
                    $ids[] = (string) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function request(string $method, string $path, array $params): array
    {
        $url = rtrim(WhatsAppConfig::graphApi(), '/') . '/' . WhatsAppConfig::apiVersion() . '/' . $path;

        $ch = curl_init();
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ];
        if ($method === 'POST') {
            $options[CURLOPT_URL] = $url;
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($params);
        } else {
            $options[CURLOPT_URL] = $url . '?' . http_build_query($params);
        }
        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('Meta token request failed: ' . $error);
        }
        curl_close($ch);

        $decoded = json_decode((string) $response, true);
        return is_array($decoded) ? $decoded : [];
    }
}
