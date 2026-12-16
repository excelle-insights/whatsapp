<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Controller;

use ExcelleInsights\WhatsApp\Facade\WhatsAppManager;

/**
 * Receives an Embedded Signup completion forwarded by meta-router.
 *
 * meta-router hosts the signup popup for every tenant. When the popup
 * finishes it POSTs, server to server, a JSON body
 *   {"code","waba_id","phone_number_id","business_id","event","state","tenant_id"}
 * signed with the tenant secret in the X-Router-Signature header
 * (sha256=<hex hmac of the raw body>), the same scheme as webhooks.
 *
 * The code is single-use and short-lived, so this must run the exchange
 * immediately rather than queue it.
 */
class EmbeddedSignupController
{
    public function __construct(private WhatsAppManager $whatsapp)
    {
    }

    /**
     * @return array{http_status: int, body: array} Response for the router.
     */
    public function handleRouterCallback(string $rawBody, string $signatureHeader, string $tenantSecret): array
    {
        if ($tenantSecret === '') {
            return ['http_status' => 500, 'body' => ['status' => 'failed', 'errors' => ['tenant_secret_not_configured']]];
        }

        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $tenantSecret);
        if ($signatureHeader === '' || !hash_equals($expected, $signatureHeader)) {
            return ['http_status' => 403, 'body' => ['status' => 'failed', 'errors' => ['invalid_signature']]];
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || empty($payload['code'])) {
            return ['http_status' => 400, 'body' => ['status' => 'failed', 'errors' => ['missing_code']]];
        }

        try {
            $result = $this->whatsapp->completeEmbeddedSignup([
                'code'            => (string) $payload['code'],
                'waba_id'         => $payload['waba_id'] ?? null,
                'phone_number_id' => $payload['phone_number_id'] ?? null,
                'business_id'     => $payload['business_id'] ?? null,
                'event'           => $payload['event'] ?? null,
            ]);
        } catch (\Throwable $e) {
            return ['http_status' => 502, 'body' => ['status' => 'failed', 'errors' => [$e->getMessage()]]];
        }

        $failed = ($result->status ?? '') === 'failed';

        return [
            'http_status' => $failed ? 422 : 200,
            'body' => [
                'status'        => $result->status ?? 'failed',
                'errors'        => $result->errors ?? [],
                'phone_numbers' => array_map(static fn($p) => [
                    'phone_number_id'      => $p->phone_number_id ?? null,
                    'waba_id'              => $p->waba_id ?? null,
                    'display_phone_number' => $p->display_phone_number ?? null,
                    'is_coexistence'       => (int) ($p->is_coexistence ?? 0),
                    'registration_status'  => $p->registration_status ?? null,
                ], $result->phone_numbers ?? []),
            ],
        ];
    }
}
