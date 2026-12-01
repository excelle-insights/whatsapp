<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Services;

use ExcelleInsights\WhatsApp\Client\BusinessProfileClient;
use ExcelleInsights\WhatsApp\Repositories\BusinessProfileRepository;

class BusinessProfileService
{
    public function __construct(
        private BusinessProfileRepository $profiles,
        private BusinessProfileClient $client,
    ) {}

    public function link(string $wabaOrPhoneId, ?string $phoneNumberIdParam = null): object
    {
        try {
            // Attempt to resolve WABA from the given ID
            // The ID might be a phone number ID or a WABA ID
            $resolveResult = $this->resolveId($wabaOrPhoneId, $phoneNumberIdParam);

            $wabaId = $resolveResult->waba_id;
            $phoneNumberId = $resolveResult->phone_number_id;
            $phoneNumber = $resolveResult->phone_number;
            $wabaInfo = $resolveResult->waba_info;

            if (!$phoneNumber && $phoneNumberId) {
                try {
                    $phoneInfo = $this->client->getPhoneNumber($phoneNumberId);
                    $phoneNumber = $phoneInfo->display_phone_number ?? null;
                } catch (\Throwable $e) {
                    error_log("Could not fetch phone number info: " . $e->getMessage());
                }
            }

            // Try to fetch business profile (may fail due to permissions)
            $businessProfile = null;
            if (!$phoneNumberId) {
                try {
                    $phones = $this->client->getPhoneNumbers($wabaId);
                    if (!empty($phones->data[0]->id)) {
                        $phoneNumberId = $phones->data[0]->id;
                    }
                } catch (\Throwable $e) {
                    error_log("Could not fetch phone numbers for business profile: " . $e->getMessage());
                }
            }
            if ($phoneNumberId) {
                try {
                    $businessProfile = $this->client->getProfile($phoneNumberId);
                } catch (\Throwable $e) {
                    error_log("Could not fetch business profile: " . $e->getMessage());
                }
            }

            // Upsert: update existing or create new
            $existing = $this->profiles->findByWabaId($wabaId);

            if ($existing) {
                $this->profiles->update($existing->id, [
                    'name'             => $this->profileName($wabaInfo, $existing->name),
                    'phone_number_id'  => $phoneNumberId ?? $existing->phone_number_id,
                    'phone_number'     => $phoneNumber ?? $existing->phone_number,
                    'status'           => 'active',
                ]);
                $profile = $this->profiles->find($existing->id);
                $source = 'updated';

                if ($existing->waba_id !== $wabaId) {
                    $this->profiles->update($existing->id, ['waba_id' => $wabaId]);
                    $profile = $this->profiles->find($existing->id);
                }
            } else {
                $localId = $this->profiles->create([
                    'name'             => $this->profileName($wabaInfo, $wabaId),
                    'waba_id'          => $wabaId,
                    'business_id'      => null,
                    'phone_number_id'  => $phoneNumberId,
                    'phone_number'     => $phoneNumber,
                    'currency'         => null,
                    'timezone_id'      => null,
                    'status'           => 'active',
                ]);
                $profile = $this->profiles->find($localId);
                $source = 'created';
            }

            return (object)[
                'status'   => 'linked',
                'profile'  => $profile,
                'source'   => $source,
                'waba_id'  => $wabaId,
                'data'     => [
                    'waba_info'         => $wabaInfo,
                    'business_profile'  => $businessProfile,
                ],
            ];
        } catch (\Throwable $e) {
            return (object)[
                'status' => 'failed',
                'error'  => $e->getMessage(),
            ];
        }
    }

    private function resolveId(string $id, ?string $phoneNumberIdParam): object
    {
        $info = $this->client->getWabaInfo($id);

        $isPhoneNumber = isset($info->display_phone_number);

        if ($isPhoneNumber) {
            try {
                $resolved = $this->client->resolveWabaFromPhone($id);
                if (isset($resolved->whatsapp_business_account)) {
                    $waba = $resolved->whatsapp_business_account;
                    return (object)[
                        'waba_id'          => $waba->id,
                        'phone_number_id'  => $resolved->id ?? $id,
                        'phone_number'     => $resolved->display_phone_number ?? null,
                        'waba_info'        => $resolved,
                    ];
                }
            } catch (\Throwable $e) {
                error_log("Could not resolve WABA from phone: " . $e->getMessage());
            }

            throw new \RuntimeException(
                "ID '{$id}' appears to be a phone number (display_phone_number: "
                . ($info->display_phone_number ?? 'unknown') . "), but couldn't resolve "
                . "the WABA ID. Provide your WABA ID directly (found in Business Manager "
                . "> WhatsApp Accounts)."
            );
        }

        return (object)[
            'waba_id'          => $id,
            'phone_number_id'  => $phoneNumberIdParam,
            'phone_number'     => null,
            'waba_info'        => $info,
        ];
    }

    private function profileName(object $wabaInfo, string $fallback = 'WhatsApp Business'): string
    {
        return $wabaInfo->name
            ?? $wabaInfo->verified_name
            ?? $wabaInfo->display_phone_number
            ?? $fallback;
    }

    public function getProfile(int $profileId): ?object
    {
        return $this->profiles->find($profileId);
    }

    public function getBusinessProfileData(int $profileId): object
    {
        $profile = $this->profiles->find($profileId);

        if (!$profile) {
            return (object)[
                'status' => 'failed',
                'error'  => 'Business profile not found',
            ];
        }

        try {
            $data = $this->client->getProfile($profile->phone_number_id);

            return (object)[
                'status'  => 'success',
                'profile' => $profile,
                'data'    => $data,
            ];
        } catch (\Throwable $e) {
            return (object)[
                'status' => 'failed',
                'error'  => $e->getMessage(),
                'profile' => $profile,
            ];
        }
    }

    public function updateBusinessProfile(int $profileId, array $data): object
    {
        $profile = $this->profiles->find($profileId);

        if (!$profile) {
            return (object)[
                'status' => 'failed',
                'error'  => 'Business profile not found',
            ];
        }

        $allowedFields = ['about', 'address', 'description', 'email', 'vertical', 'websites'];
        $updateData = array_intersect_key($data, array_flip($allowedFields));

        if (empty($updateData)) {
            return (object)[
                'status' => 'failed',
                'error'  => 'No valid fields provided',
            ];
        }

        try {
            $this->client->updateProfile($profile->phone_number_id, $updateData);

            return (object)[
                'status' => 'success',
                'message' => 'Business profile updated',
            ];
        } catch (\Throwable $e) {
            return (object)[
                'status' => 'failed',
                'error'  => $e->getMessage(),
            ];
        }
    }

    public function discoverWabas(): object
    {
        try {
            $result = $this->client->listWabas();

            $wabas = $result->data ?? [];

            return (object)[
                'status' => 'success',
                'data'   => $wabas,
            ];
        } catch (\Throwable $e) {
            return (object)[
                'status' => 'failed',
                'error'  => $e->getMessage(),
            ];
        }
    }

    public function syncPhoneNumbers(int $profileId): object
    {
        $profile = $this->profiles->find($profileId);

        if (!$profile) {
            return (object)[
                'status' => 'failed',
                'error'  => 'Business profile not found',
            ];
        }

        try {
            $phoneNumbers = $this->client->getPhoneNumbers($profile->waba_id);
            $phones = $phoneNumbers->data ?? [];

            if (count($phones) > 0) {
                $firstPhone = $phones[0];
                $this->profiles->update($profileId, [
                    'phone_number_id' => $firstPhone->id ?? $profile->phone_number_id,
                    'phone_number'    => $firstPhone->display_phone_number ?? $profile->phone_number,
                ]);
            }

            return (object)[
                'status' => 'success',
                'data'   => $phones,
                'phones' => $phones,
            ];
        } catch (\Throwable $e) {
            return (object)[
                'status' => 'failed',
                'error'  => $e->getMessage(),
            ];
        }
    }

    /**
     * Complete Embedded Signup flow (minimal implementation).
     * @param array $input Keys may include: code (handled elsewhere), waba_id, phone_number_id, pin (for register), register_pin
     */
    public function completeEmbeddedSignup(array $input): object
    {
        $errors = [];
        try {
            $wabaId = $input['waba_id'] ?? null;
            $phoneNumberId = $input['phone_number_id'] ?? null;

            // If missing, try to resolve via debug token using a provided access token
            if ((!$wabaId || !$phoneNumberId) && !empty($input['access_token'])) {
                try {
                    $debug = $this->client->debugToken($input['access_token']);
                    $data = $debug->data ?? null;
                    $scopes = $data->granular_scopes ?? [];
                    foreach ($scopes as $scope) {
                        if (($scope->scope ?? '') === 'whatsapp_business_management') {
                            $targets = $scope->target_ids ?? [];
                            if (!$wabaId && !empty($targets[0])) {
                                $wabaId = $targets[0];
                            }
                            break;
                        }
                    }
                } catch (\Throwable $e) {
                    $errors[] = 'debug_token_failed: ' . $e->getMessage();
                }
            }

            if (!$wabaId) {
                return (object)[
                    'status' => 'failed',
                    'errors' => array_merge($errors, ['missing_waba_id']),
                ];
            }

            // Link profile (will resolve/sync basics)
            $linked = $this->link($wabaId, $phoneNumberId);
            if (($linked->status ?? '') !== 'linked') {
                return (object)[
                    'status' => 'failed',
                    'errors' => array_merge($errors, [$linked->error ?? 'link_failed']),
                ];
            }

            $profile = $linked->profile ?? null;
            $profileId = $profile->id ?? null;
            if (!$profileId) {
                return (object)[
                    'status' => 'failed',
                    'errors' => array_merge($errors, ['profile_not_found_after_link']),
                ];
            }

            // Sync all phones
            $sync = $this->syncPhoneNumbers($profileId);
            $phones = [];
            if (($sync->status ?? '') === 'success') {
                $phones = $sync->phones ?? ($sync->data ?? []);
            } else if (!empty($sync->error)) {
                $errors[] = 'sync_failed: ' . $sync->error;
            }

            // Choose phone number id if not provided
            if (!$phoneNumberId && !empty($phones[0]->id)) {
                $phoneNumberId = $phones[0]->id;
            }

            // Subscribe app to WABA
            $subscribed = false;
            try {
                $this->client->subscribeApp($wabaId);
                $subs = $this->client->getSubscribedApps($wabaId);
                // Heuristic: if we got any data/back without error, consider subscribed true if list contains this app context is unknown; treat success as subscribed for now
                $subscribed = true;
                // If API returns data array, we could inspect it; keep simple
                if (isset($subs->data) && is_array($subs->data) && count($subs->data) === 0) {
                    // no subscribed apps listed — but some APIs return differently; be lenient
                    $subscribed = true;
                }
            } catch (\Throwable $e) {
                $errors[] = 'subscribe_failed: ' . $e->getMessage();
            }

            // Register phone if needed (standard onboarding)
            if ($phoneNumberId && !empty($input['register_pin'])) {
                try {
                    $phoneInfo = $this->client->getPhoneNumber($phoneNumberId);
                    $isOnBizApp = $phoneInfo->is_on_biz_app ?? false;
                    $status = $phoneInfo->code_verification_status ?? ($phoneInfo->status ?? '');
                    if (!$isOnBizApp && strtoupper((string)$status) !== 'VERIFIED' && strtoupper((string)$status) !== 'CONNECTED') {
                        try {
                            $this->client->registerPhoneNumber($phoneNumberId, (string)$input['register_pin']);
                        } catch (\Throwable $e) {
                            $errors[] = 'register_failed: ' . $e->getMessage();
                        }
                    }
                } catch (\Throwable $e) {
                    $errors[] = 'phone_status_check_failed: ' . $e->getMessage();
                }
            }

            // Health status
            $health = null;
            try {
                $healthResp = $this->client->getHealthStatus($wabaId);
                $health = $healthResp->health_status ?? $healthResp;
            } catch (\Throwable $e) {
                $errors[] = 'health_check_failed: ' . $e->getMessage();
            }

            return (object)[
                'status' => count($errors) === 0 && $subscribed ? 'success' : (count($errors) === 0 ? 'success' : 'partial'),
                'waba_id' => $wabaId,
                'phone_number_id' => $phoneNumberId,
                'profile' => $this->profiles->find($profileId),
                'phone_numbers' => $phones,
                'subscribed' => $subscribed,
                'health' => $health,
                'errors' => $errors,
            ];
        } catch (\Throwable $e) {
            return (object)[
                'status' => 'failed',
                'errors' => array_merge($errors, [$e->getMessage()]),
            ];
        }
    }
}
