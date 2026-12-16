<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Services;

use ExcelleInsights\WhatsApp\Auth\MetaTokenService;
use ExcelleInsights\WhatsApp\Repositories\BusinessProfileRepository;
use ExcelleInsights\WhatsApp\Repositories\PhoneNumberRepository;
use ExcelleInsights\WhatsApp\Repositories\TokenRepository;
use ExcelleInsights\WhatsApp\Support\SecretBox;

/**
 * Finishes WhatsApp Embedded Signup for a customer business.
 *
 * Given the code (and, when the signup session reported them, the WABA and
 * phone number ids), this:
 *  1. exchanges the code for the customer's business token and stores it
 *     against each granted WABA;
 *  2. records the WABA as a business profile and subscribes the app to it,
 *     confirming the subscription took;
 *  3. records every phone number on the WABA;
 *  4. onboards the signed-up number:
 *       - Cloud API numbers are registered with a generated 6-digit PIN
 *         (stored encrypted), or marked pin_required when the number already
 *         has a two-step PIN the customer must supply;
 *       - WhatsApp Business app numbers (coexistence) skip registration and
 *         get the contact and chat-history syncs started;
 *  5. makes the first connected number the default sender.
 */
class EmbeddedSignupService
{
    public const EVENT_COEXISTENCE = 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING';

    public function __construct(
        private MetaTokenService $tokenService,
        private TokenRepository $tokens,
        private PhoneNumberRepository $phones,
        private BusinessProfileRepository $profiles,
        private SenderResolver $senders,
        private SecretBox $secrets,
        private string $appId,
    ) {}

    /**
     * @param array{code: string, waba_id?: ?string, phone_number_id?: ?string,
     *              business_id?: ?string, event?: ?string} $input
     */
    public function complete(array $input): object
    {
        $code = trim((string) ($input['code'] ?? ''));
        if ($code === '') {
            return $this->result('failed', [], [], ['missing_code']);
        }

        $token = $this->tokenService->exchangeCode($code);
        $accessToken = (string) $token['access_token'];
        $expiresAt = !empty($token['expires_in']) && (int) $token['expires_in'] > 0
            ? date('Y-m-d H:i:s', time() + (int) $token['expires_in'])
            : null;

        $wabaIds = !empty($input['waba_id'])
            ? [(string) $input['waba_id']]
            : $this->tokenService->grantedWabaIds($accessToken);

        if (!$wabaIds) {
            return $this->result('failed', [], [], ['no_waba_granted']);
        }

        $targetPhoneId = !empty($input['phone_number_id']) ? (string) $input['phone_number_id'] : null;
        $coexistence = ($input['event'] ?? '') === self::EVENT_COEXISTENCE;
        $businessId = !empty($input['business_id']) ? (string) $input['business_id'] : null;

        $errors = [];
        $wabas = [];
        $onboarded = [];

        foreach ($wabaIds as $wabaId) {
            $this->tokens->saveForWaba($wabaId, [
                'access_token' => $accessToken,
                'token_type'   => $token['token_type'] ?? 'bearer',
            ], $expiresAt);

            $waba = $this->connectWaba($wabaId, $businessId, $errors);
            $wabas[] = $waba;

            foreach ($waba->phone_numbers as $phone) {
                if ($targetPhoneId !== null) {
                    if ($phone->phone_number_id !== $targetPhoneId) {
                        continue;
                    }
                } elseif (in_array($phone->registration_status, ['registered', 'not_required'], true)) {
                    // No number named by the session: only onboard numbers
                    // not already handled by an earlier signup.
                    continue;
                }
                $onboarded[] = $this->onboardNumber(
                    $phone->phone_number_id,
                    $coexistence || !empty($phone->is_coexistence),
                    $errors
                );
            }
        }

        if ($targetPhoneId !== null && !$onboarded) {
            $errors[] = 'phone_number_not_found_on_waba:' . $targetPhoneId;
        }

        $this->ensureDefaultSender();

        $ok = $onboarded && !array_filter($onboarded, static fn($p) => in_array($p->registration_status, ['failed', 'pin_required'], true));
        $status = $ok && !$errors ? 'success' : ($onboarded ? 'partial' : 'failed');

        return $this->result($status, $wabas, $onboarded, $errors);
    }

    /**
     * Register a Cloud API number. Without a PIN, reuses the stored one or
     * generates a new one. Call again with the customer's PIN when the
     * number came back as pin_required.
     */
    public function registerNumber(string $phoneNumberId, ?string $pin = null): object
    {
        $row = $this->phones->find($phoneNumberId);
        if (!$row) {
            throw new \InvalidArgumentException("Unknown phone number {$phoneNumberId}");
        }

        if ($pin === null && !empty($row->pin_encrypted)) {
            try {
                $pin = $this->secrets->decrypt((string) $row->pin_encrypted);
            } catch (\Throwable $e) {
                $pin = null;
            }
        }
        $pin ??= str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        if (!preg_match('/^\d{6}$/', $pin)) {
            throw new \InvalidArgumentException('PIN must be 6 digits');
        }

        $client = $this->senders->businessClientForWaba((string) $row->waba_id);

        try {
            $client->registerPhoneNumber($phoneNumberId, $pin);
            $this->phones->update($phoneNumberId, [
                'registration_status' => 'registered',
                'registration_error'  => null,
                'pin_encrypted'       => $this->secrets->encrypt($pin),
                'status'              => 'active',
            ]);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            // 133005: the number already has a two-step verification PIN
            // that does not match; the business has to give us theirs.
            $status = str_contains($message, '133005') ? 'pin_required' : 'failed';
            $this->phones->update($phoneNumberId, [
                'registration_status' => $status,
                'registration_error'  => $message,
            ]);
        }

        return $this->phones->find($phoneNumberId);
    }

    /**
     * Start (or retry) the coexistence contact and chat-history syncs.
     */
    public function requestCoexistenceSync(string $phoneNumberId): object
    {
        $row = $this->phones->find($phoneNumberId);
        if (!$row) {
            throw new \InvalidArgumentException("Unknown phone number {$phoneNumberId}");
        }

        $client = $this->senders->businessClientForWaba((string) $row->waba_id);
        $update = [];

        foreach (['contacts_sync_status' => 'smb_app_state_sync', 'history_sync_status' => 'history'] as $column => $syncType) {
            try {
                $client->requestSmbAppDataSync($phoneNumberId, $syncType);
                $update[$column] = 'requested';
            } catch (\Throwable $e) {
                $update[$column] = 'failed';
                $update['registration_error'] = $e->getMessage();
            }
        }

        $this->phones->update($phoneNumberId, $update);
        return $this->phones->find($phoneNumberId);
    }

    /**
     * Disconnect one number from this install and from Meta.
     *
     *  - Cloud API numbers are deregistered, so they stop sending and
     *    receiving. WhatsApp Business app (coexistence) numbers are not:
     *    the business keeps using the app, and finishes offboarding there
     *    (Settings > Account > Business Platform).
     *  - When no other connected number is left on the WABA, the app is
     *    unsubscribed from it, its token is deleted and the business
     *    profile is marked disconnected.
     *  - The number is marked disconnected and loses the default-sender
     *    flag, even when a Meta call failed (for example because the
     *    business already removed the app); those failures are returned
     *    in `errors`. Conversations and messages are never touched.
     *
     * @return object{phone_number: object, waba_unsubscribed: bool, errors: list<string>}
     */
    public function disconnectNumber(string $phoneNumberId): object
    {
        $row = $this->phones->find($phoneNumberId);
        if (!$row) {
            throw new \InvalidArgumentException("Unknown phone number {$phoneNumberId}");
        }

        $wabaId = (string) $row->waba_id;
        $client = $this->senders->businessClientForWaba($wabaId);
        $errors = [];
        $update = ['status' => 'disconnected', 'is_default_sender' => 0];

        if (empty($row->is_coexistence)) {
            try {
                $client->deregisterPhoneNumber($phoneNumberId);
                $update['registration_status'] = 'deregistered';
                $update['registration_error'] = null;
            } catch (\Throwable $e) {
                $errors[] = 'deregister_failed:' . $e->getMessage();
            }
        }

        $this->phones->update($phoneNumberId, $update);

        $othersConnected = array_filter(
            $wabaId !== '' ? $this->phones->byWaba($wabaId) : [],
            static fn($p) => (string) $p->phone_number_id !== $phoneNumberId && $p->status !== 'disconnected'
        );

        $unsubscribed = false;
        if ($wabaId !== '' && !$othersConnected) {
            try {
                $client->unsubscribeApp($wabaId);
                $unsubscribed = true;
            } catch (\Throwable $e) {
                $errors[] = 'unsubscribe_failed:' . $e->getMessage();
            }
            $this->tokens->deleteForWaba($wabaId);
            $profile = $this->profiles->findByWabaId($wabaId);
            if ($profile) {
                $this->profiles->update((int) $profile->id, ['status' => 'disconnected']);
            }
        }

        $this->ensureDefaultSender();

        $phone = $this->phones->find($phoneNumberId);
        unset($phone->pin_encrypted);

        return (object) [
            'phone_number'      => $phone,
            'waba_unsubscribed' => $unsubscribed,
            'errors'            => $errors,
        ];
    }

    private function connectWaba(string $wabaId, ?string $businessId, array &$errors): object
    {
        $client = $this->senders->businessClientForWaba($wabaId);

        $name = $wabaId;
        try {
            $info = $client->getWabaInfo($wabaId);
            $name = $info->name ?? $wabaId;
        } catch (\Throwable $e) {
            $errors[] = 'waba_info_failed:' . $e->getMessage();
        }

        $profile = $this->profiles->findByWabaId($wabaId);
        if ($profile) {
            $this->profiles->update((int) $profile->id, array_filter([
                'name'        => $name,
                'business_id' => $businessId,
                'status'      => 'active',
            ], static fn($v) => $v !== null));
            $profileId = (int) $profile->id;
        } else {
            $profileId = $this->profiles->create([
                'name'        => $name,
                'waba_id'     => $wabaId,
                'business_id' => $businessId,
                'status'      => 'active',
            ]);
        }

        $subscribed = false;
        try {
            $client->subscribeApp($wabaId);
            $subs = $client->getSubscribedApps($wabaId);
            foreach ($subs->data ?? [] as $app) {
                $id = $app->whatsapp_business_api_data->id ?? ($app->id ?? null);
                if ((string) $id === $this->appId) {
                    $subscribed = true;
                    break;
                }
            }
            if (!$subscribed) {
                $errors[] = 'subscription_not_confirmed:' . $wabaId;
            }
        } catch (\Throwable $e) {
            $errors[] = 'subscribe_failed:' . $e->getMessage();
        }

        $phones = [];
        try {
            foreach ($client->getPhoneNumbers($wabaId)->data ?? [] as $phone) {
                $phones[] = $this->phones->upsert((string) $phone->id, [
                    'waba_id'              => $wabaId,
                    'profile_id'           => $profileId,
                    'display_phone_number' => $phone->display_phone_number ?? null,
                    'verified_name'        => $phone->verified_name ?? null,
                    'meta_status'          => $phone->status ?? null,
                    'platform_type'        => $phone->platform_type ?? null,
                    'is_coexistence'       => !empty($phone->is_on_biz_app) ? 1 : 0,
                    'status'               => 'active',
                ]);
            }
        } catch (\Throwable $e) {
            $errors[] = 'phone_numbers_failed:' . $e->getMessage();
        }

        // Keep the legacy single-number column filled for older callers.
        if ($phones && $profile === null) {
            $this->profiles->update($profileId, [
                'phone_number_id' => $phones[0]->phone_number_id,
                'phone_number'    => $phones[0]->display_phone_number,
            ]);
        }

        return (object) [
            'waba_id'       => $wabaId,
            'name'          => $name,
            'profile_id'    => $profileId,
            'subscribed'    => $subscribed,
            'phone_numbers' => $phones,
        ];
    }

    private function onboardNumber(string $phoneNumberId, bool $coexistence, array &$errors): object
    {
        if ($coexistence) {
            $this->phones->update($phoneNumberId, [
                'is_coexistence'      => 1,
                'registration_status' => 'not_required',
            ]);
            $row = $this->requestCoexistenceSync($phoneNumberId);
            if ($row->contacts_sync_status === 'failed' || $row->history_sync_status === 'failed') {
                $errors[] = 'coexistence_sync_failed:' . $phoneNumberId;
            }
            return $row;
        }

        $row = $this->phones->find($phoneNumberId);
        $alreadyOnCloudApi = $row
            && strtoupper((string) $row->platform_type) === 'CLOUD_API'
            && strtoupper((string) $row->meta_status) === 'CONNECTED';

        if ($alreadyOnCloudApi) {
            $this->phones->update($phoneNumberId, ['registration_status' => 'registered']);
            return $this->phones->find($phoneNumberId);
        }

        $row = $this->registerNumber($phoneNumberId);
        if ($row->registration_status !== 'registered') {
            $errors[] = 'register_' . $row->registration_status . ':' . $phoneNumberId;
        }
        return $row;
    }

    private function ensureDefaultSender(): void
    {
        if ($this->phones->hasDefaultSender()) {
            return;
        }
        $first = $this->phones->defaultSender();
        if ($first) {
            $this->phones->setDefaultSender((string) $first->phone_number_id);
        }
    }

    private function result(string $status, array $wabas, array $phones, array $errors): object
    {
        // Never hand the encrypted PIN back to callers.
        $phones = array_map(static function ($p) {
            $p = clone $p;
            unset($p->pin_encrypted);
            return $p;
        }, $phones);
        foreach ($wabas as $waba) {
            $waba->phone_numbers = array_map(static function ($p) {
                $p = clone $p;
                unset($p->pin_encrypted);
                return $p;
            }, $waba->phone_numbers);
        }

        return (object) [
            'status'        => $status,
            'wabas'         => $wabas,
            'phone_numbers' => $phones,
            'errors'        => array_values(array_unique($errors)),
        ];
    }
}
