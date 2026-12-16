<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Facade;

use PDO;
use ExcelleInsights\WhatsApp\Support\EnvLoader;
use ExcelleInsights\WhatsApp\Auth\Authentication;
use ExcelleInsights\WhatsApp\Config\WhatsAppConfig;

use ExcelleInsights\WhatsApp\Client\BusinessProfileClient;
use ExcelleInsights\WhatsApp\Client\TemplateClient;
use ExcelleInsights\WhatsApp\Client\MessageClient;

use ExcelleInsights\WhatsApp\Contracts\HttpClientInterface;
use ExcelleInsights\WhatsApp\Repositories\TokenRepository;
use ExcelleInsights\WhatsApp\Repositories\BusinessProfileRepository;
use ExcelleInsights\WhatsApp\Repositories\TemplateRepository;
use ExcelleInsights\WhatsApp\Repositories\TemplateComponentRepository;
use ExcelleInsights\WhatsApp\Repositories\MessageRepository;
use ExcelleInsights\WhatsApp\Repositories\ConversationRepository;
use ExcelleInsights\WhatsApp\Repositories\QueueRepository;
use ExcelleInsights\WhatsApp\Repositories\SettingsRepository;
use ExcelleInsights\WhatsApp\Repositories\CredentialsRepository;
use ExcelleInsights\WhatsApp\Repositories\ContactRepository;
use ExcelleInsights\WhatsApp\Repositories\PhoneNumberRepository;

use ExcelleInsights\WhatsApp\Services\BusinessProfileService;
use ExcelleInsights\WhatsApp\Services\TemplateService;
use ExcelleInsights\WhatsApp\Services\MessageService;
use ExcelleInsights\WhatsApp\Services\MediaService;
use ExcelleInsights\WhatsApp\Services\SenderResolver;
use ExcelleInsights\WhatsApp\Services\EmbeddedSignupService;
use ExcelleInsights\WhatsApp\Services\CoexistenceWebhookService;
use ExcelleInsights\WhatsApp\Auth\MetaTokenService;
use ExcelleInsights\WhatsApp\Support\SecretBox;

class WhatsAppManager
{
    private Authentication $auth;
    private PDO $pdo;
    private string $graphApi;
    private string $apiVersion;
    private HttpClientInterface $http;

    private ?BusinessProfileRepository $profileRepo = null;
    private ?TemplateRepository $templateRepo = null;
    private ?TemplateComponentRepository $componentRepo = null;
    private ?MessageRepository $messageRepo = null;
    private ?ConversationRepository $conversationRepo = null;
    private ?QueueRepository $queueRepo = null;
    private ?SettingsRepository $settingsRepo = null;
    private ?CredentialsRepository $credentialsRepo = null;
    private ?ContactRepository $contactRepo = null;
    private ?PhoneNumberRepository $phoneNumberRepo = null;
    private ?MetaTokenService $metaTokenService = null;
    private ?SecretBox $secretBox = null;
    private ?MediaService $mediaService = null;

    public function __construct(
        ?HttpClientInterface $http = null,
        ?PDO $pdo = null,
        ?string $envRoot = null
    ) {
        EnvLoader::load($envRoot);

        $this->graphApi   = WhatsAppConfig::graphApi();
        $this->apiVersion = WhatsAppConfig::apiVersion();

        if (!$pdo) {
            $dsn  = $_ENV['DB_DSN'] ?? null;
            $user = $_ENV['DB_USER'] ?? null;
            $pass = $_ENV['DB_PASSWORD'] ?? null;

            if (!$dsn) {
                throw new \RuntimeException(
                    'DB_DSN is not set. Ensure your project .env exists.'
                );
            }

            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        }

        $this->pdo = $pdo;

        if ($http === null) {
            $http = new \ExcelleInsights\WhatsApp\Support\DefaultHttpClient($this->pdo);
        }

        $this->http = $http;

        $tokenRepo = new TokenRepository($pdo);
        $this->auth = new Authentication($tokenRepo, 'default');

        // Allow direct token via env var (System User token — no OAuth needed)
        $directToken = $_ENV['WHATSAPP_ACCESS_TOKEN'] ?? null;
        if ($directToken) {
            $this->auth->setDirectToken($directToken);
        }
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    // ---------------------------------------------------------------
    // Core Repositories
    // ---------------------------------------------------------------

    public function conversations(): ConversationRepository
    {
        return $this->getConversationRepo();
    }

    public function queue(): QueueRepository
    {
        return $this->getQueueRepo();
    }

    public function settings(): SettingsRepository
    {
        return $this->getSettingsRepo();
    }

    public function credentials(): CredentialsRepository
    {
        return $this->getCredentialsRepo();
    }

    public function contacts(): ContactRepository
    {
        return $this->getContactRepo();
    }

    public function messages(): MessageRepository
    {
        return $this->getMessageRepo();
    }

    public function templates(): TemplateRepository
    {
        return $this->getTemplateRepo();
    }

    public function profiles(): BusinessProfileRepository
    {
        return $this->getProfileRepo();
    }

    /** Every connected business phone number. */
    public function phoneNumbers(): PhoneNumberRepository
    {
        if (!$this->phoneNumberRepo) {
            $this->phoneNumberRepo = new PhoneNumberRepository($this->pdo);
        }
        return $this->phoneNumberRepo;
    }

    // ---------------------------------------------------------------
    // Multi-number sending
    // ---------------------------------------------------------------

    /** Resolves sending numbers and builds per-number API clients. */
    public function senders(): SenderResolver
    {
        return new SenderResolver(
            $this->auth,
            $this->phoneNumbers(),
            $this->getProfileRepo(),
            $this->getConversationRepo(),
            $this->http,
            $this->graphApi,
            $this->apiVersion
        );
    }

    /** API client that sends from the given number with its WABA's token. */
    public function messageClientFor(string $phoneNumberId): MessageClient
    {
        return $this->senders()->messageClient($phoneNumberId);
    }

    /** Access token to use for calls about the given business number. */
    public function accessTokenForPhoneNumber(string $phoneNumberId): string
    {
        return $this->senders()->authForPhoneNumber($phoneNumberId)->getAccessToken();
    }

    /** Access token to use for calls about the given WABA (e.g. templates). */
    public function accessTokenForWaba(string $wabaId): string
    {
        return $this->senders()->authForWaba($wabaId)->getAccessToken();
    }

    /** Number a conversation replies from (its own number, else the default). */
    public function senderForConversation(?int $conversationId): ?string
    {
        return $this->senders()->senderForConversation($conversationId);
    }

    public function defaultSenderId(): ?string
    {
        return $this->senders()->defaultSenderId();
    }

    public function setDefaultSender(string $phoneNumberId): void
    {
        $this->phoneNumbers()->setDefaultSender($phoneNumberId);
    }

    /**
     * Refresh the phone_numbers table from Meta for one WABA, or for every
     * linked business profile. Used to bring numbers connected before
     * multi-number support into the table.
     *
     * @return list<object>
     */
    public function refreshPhoneNumbers(?string $wabaId = null): array
    {
        $profiles = $wabaId !== null
            ? array_filter([$this->getProfileRepo()->findByWabaId($wabaId)])
            : $this->getProfileRepo()->getAll();

        $rows = [];
        foreach ($profiles as $profile) {
            $client = $this->senders()->businessClientForWaba((string) $profile->waba_id);
            try {
                $phones = $client->getPhoneNumbers((string) $profile->waba_id)->data ?? [];
            } catch (\Throwable $e) {
                error_log('WhatsApp refreshPhoneNumbers failed for WABA ' . $profile->waba_id . ': ' . $e->getMessage());
                continue;
            }
            foreach ($phones as $phone) {
                $existing = $this->phoneNumbers()->find((string) $phone->id);
                $data = [
                    'waba_id'              => (string) $profile->waba_id,
                    'profile_id'           => (int) $profile->id,
                    'display_phone_number' => $phone->display_phone_number ?? null,
                    'verified_name'        => $phone->verified_name ?? null,
                    'meta_status'          => $phone->status ?? null,
                    'platform_type'        => $phone->platform_type ?? null,
                    'is_coexistence'       => !empty($phone->is_on_biz_app) ? 1 : 0,
                ];
                if (!$existing) {
                    // Numbers that were already live before this table existed.
                    $data['registration_status'] = !empty($phone->is_on_biz_app) ? 'not_required' : 'registered';
                    $data['status'] = ($profile->status ?? 'active') === 'active' ? 'active' : (string) $profile->status;
                }
                $rows[] = $this->phoneNumbers()->upsert((string) $phone->id, $data);
            }
        }

        if (!$this->phoneNumbers()->hasDefaultSender()) {
            $legacy = $this->getProfileRepo()->getFirst();
            $preferred = $legacy && $legacy->phone_number_id ? $this->phoneNumbers()->find((string) $legacy->phone_number_id) : null;
            $first = $preferred ?: $this->phoneNumbers()->defaultSender();
            if ($first) {
                $this->phoneNumbers()->setDefaultSender((string) $first->phone_number_id);
            }
        }

        return $rows;
    }

    public function dashboardStats(): array
    {
        $todayStart    = date('Y-m-d 00:00:00');
        $tomorrowStart = date('Y-m-d 00:00:00', strtotime('+1 day'));
        $weekStart     = date('Y-m-d 00:00:00', strtotime('monday this week'));

        return [
            'inbox_today'          => $this->getMessageRepo()->countByDirection('inbound', $todayStart, $tomorrowStart),
            'inbox_week'           => $this->getMessageRepo()->countByDirection('inbound', $weekStart),
            'queue_pending'        => $this->getQueueRepo()->countPending(),
            'templates_total'      => $this->getTemplateRepo()->count(),
            'templates_pending'    => $this->getTemplateRepo()->countByStatus('Pending'),
            'templates_approved'   => $this->getTemplateRepo()->countByStatus('Approved'),
            'conversations_total'  => $this->getConversationRepo()->count(),
            'conversations_unread' => $this->getConversationRepo()->totalUnread(),
            'contacts_total'       => $this->getContactRepo()->count(),
            'contacts_opted_in'    => $this->getContactRepo()->countOptedIn(),
        ];
    }

    // ---------------------------------------------------------------
    // Auth
    // ---------------------------------------------------------------

    public function setDirectToken(string $token): void
    {
        $this->auth->setDirectToken($token);
    }

    public function getAuthUrl(string $state = ''): string
    {
        return $this->auth->getAuthUrl($state);
    }

    public function getEmbeddedSignupConfig(bool $coexistence = false): array
    {
        return $this->auth->getEmbeddedSignupConfig($coexistence);
    }

    public function authenticate(string $code, bool $popup = false): void
    {
        $this->auth->exchangeAuthorizationCode($code, $popup);
    }

    public function getAccessToken(): string
    {
        return $this->auth->getAccessToken();
    }

    // ---------------------------------------------------------------
    // Business Profile
    // ---------------------------------------------------------------

    private function getProfileRepo(): BusinessProfileRepository
    {
        if (!$this->profileRepo) {
            $this->profileRepo = new BusinessProfileRepository($this->pdo);
        }
        return $this->profileRepo;
    }

    private function getTemplateRepo(): TemplateRepository
    {
        if (!$this->templateRepo) {
            $this->templateRepo = new TemplateRepository($this->pdo);
        }
        return $this->templateRepo;
    }

    private function getComponentRepo(): TemplateComponentRepository
    {
        if (!$this->componentRepo) {
            $this->componentRepo = new TemplateComponentRepository($this->pdo);
        }
        return $this->componentRepo;
    }

    private function getMessageRepo(): MessageRepository
    {
        if (!$this->messageRepo) {
            $this->messageRepo = new MessageRepository($this->pdo);
        }
        return $this->messageRepo;
    }

    private function getConversationRepo(): ConversationRepository
    {
        if (!$this->conversationRepo) {
            $this->conversationRepo = new ConversationRepository($this->pdo);
        }
        return $this->conversationRepo;
    }

    private function getQueueRepo(): QueueRepository
    {
        if (!$this->queueRepo) {
            $this->queueRepo = new QueueRepository($this->pdo);
        }
        return $this->queueRepo;
    }

    private function getSettingsRepo(): SettingsRepository
    {
        if (!$this->settingsRepo) {
            $this->settingsRepo = new SettingsRepository($this->pdo);
        }
        return $this->settingsRepo;
    }

    private function getCredentialsRepo(): CredentialsRepository
    {
        if (!$this->credentialsRepo) {
            $this->credentialsRepo = new CredentialsRepository($this->pdo);
        }
        return $this->credentialsRepo;
    }

    private function getContactRepo(): ContactRepository
    {
        if (!$this->contactRepo) {
            $this->contactRepo = new ContactRepository($this->pdo);
        }
        return $this->contactRepo;
    }

    private function getBusinessProfileService(): BusinessProfileService
    {
        $client = new BusinessProfileClient(
            $this->graphApi,
            $this->apiVersion,
            $this->auth,
            $this->http
        );

        return new BusinessProfileService(
            $this->getProfileRepo(),
            $client
        );
    }

    private function getTemplateService(): TemplateService
    {
        $client = new TemplateClient(
            $this->graphApi,
            $this->apiVersion,
            $this->auth,
            $this->http
        );

        return new TemplateService(
            $this->getTemplateRepo(),
            $this->getComponentRepo(),
            $this->getProfileRepo(),
            $client
        );
    }

    private function getMediaService(): MediaService
    {
        if ($this->mediaService !== null) {
            return $this->mediaService;
        }
        $client = new MessageClient(
            $this->graphApi,
            $this->apiVersion,
            $this->auth,
            $this->http
        );

        return new MediaService(
            $this->getProfileRepo(),
            $client,
            $this->senders()
        );
    }

    private function getMessageService(): MessageService
    {
        return new MessageService(
            $this->getMessageRepo(),
            $this->getProfileRepo(),
            $this->senders(),
            $this->getMediaService()
        );
    }

    /** For tests: swap the unlogged token-exchange service. */
    public function setMetaTokenService(MetaTokenService $service): void
    {
        $this->metaTokenService = $service;
    }

    /** For tests or custom storage: swap the media download service. */
    public function setMediaService(MediaService $service): void
    {
        $this->mediaService = $service;
    }

    /** For tests or custom key handling: swap the secret encryption box. */
    public function setSecretBox(SecretBox $box): void
    {
        $this->secretBox = $box;
    }

    private function getEmbeddedSignupService(): EmbeddedSignupService
    {
        return new EmbeddedSignupService(
            $this->metaTokenService ?? new MetaTokenService(),
            $this->auth->tokens(),
            $this->phoneNumbers(),
            $this->getProfileRepo(),
            $this->senders(),
            $this->secretBox ?? new SecretBox(),
            WhatsAppConfig::appId()
        );
    }

    private function getCoexistenceWebhookService(): CoexistenceWebhookService
    {
        return new CoexistenceWebhookService(
            $this->getConversationRepo(),
            $this->getMessageRepo(),
            $this->getContactRepo(),
            $this->phoneNumbers(),
            $this->getProfileRepo(),
            $this->getMediaService()
        );
    }

    public function discoverWabas(): object
    {
        return $this->getBusinessProfileService()->discoverWabas();
    }

    public function linkBusinessProfile(string $wabaId, ?string $phoneNumberId = null): object
    {
        return $this->getBusinessProfileService()->link($wabaId, $phoneNumberId);
    }

    /**
     * Finish Embedded Signup. With a `code` (the normal case) this runs the
     * full onboarding: token exchange, per-WABA token storage, app
     * subscription, number registration or coexistence sync. Input keys:
     * code, waba_id, phone_number_id, business_id, event (the
     * WA_EMBEDDED_SIGNUP session event, e.g. FINISH or
     * FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING).
     *
     * Without a code it falls back to linking an already-authorised WABA.
     */
    public function completeEmbeddedSignup(array $input): object
    {
        if (!empty($input['code'])) {
            return $this->getEmbeddedSignupService()->complete($input);
        }
        return $this->getBusinessProfileService()->completeEmbeddedSignup($input);
    }

    /**
     * Register (or re-register) a Cloud API number. Pass the business's own
     * two-step PIN when an earlier attempt came back pin_required.
     */
    public function registerPhoneNumber(string $phoneNumberId, ?string $pin = null): object
    {
        $row = $this->getEmbeddedSignupService()->registerNumber($phoneNumberId, $pin);
        unset($row->pin_encrypted);
        return $row;
    }

    /**
     * Disconnect one number: deregister it on Meta (Cloud API numbers only),
     * unsubscribe the app and drop the token when it was the WABA's last
     * connected number, and mark it disconnected. Chats are kept.
     *
     * @return object{phone_number: object, waba_unsubscribed: bool, errors: list<string>}
     */
    public function disconnectPhoneNumber(string $phoneNumberId): object
    {
        return $this->getEmbeddedSignupService()->disconnectNumber($phoneNumberId);
    }

    /** Retry the coexistence contact and chat-history syncs for a number. */
    public function requestCoexistenceSync(string $phoneNumberId): object
    {
        $row = $this->getEmbeddedSignupService()->requestCoexistenceSync($phoneNumberId);
        unset($row->pin_encrypted);
        return $row;
    }

    /**
     * Handle smb_message_echoes, history, smb_app_state_sync and
     * account_update changes. Hosts that run their own webhook loop call
     * this for those fields.
     *
     * @return list<object>
     */
    public function processCoexistenceWebhook(string $field, array $value, ?string $wabaId = null): array
    {
        return $this->getCoexistenceWebhookService()->handle($field, $value, $wabaId);
    }

    public function getBusinessProfile(int $profileId): ?object
    {
        return $this->getBusinessProfileService()->getProfile($profileId);
    }

    public function getBusinessProfileData(int $profileId): object
    {
        return $this->getBusinessProfileService()->getBusinessProfileData($profileId);
    }

    public function updateBusinessProfile(int $profileId, array $data): object
    {
        return $this->getBusinessProfileService()->updateBusinessProfile($profileId, $data);
    }

    public function syncPhoneNumbers(int $profileId): object
    {
        return $this->getBusinessProfileService()->syncPhoneNumbers($profileId);
    }

    public function getFirstProfile(): ?object
    {
        return $this->getProfileRepo()->getFirst();
    }

    public function listProfiles(): array
    {
        return $this->getProfileRepo()->getAll();
    }

    // ---------------------------------------------------------------
    // Templates
    // ---------------------------------------------------------------

    public function createTemplate(array $data): object
    {
        return $this->getTemplateService()->create($data);
    }

    public function getAllTemplates(int $authorId = 0): object
    {
        return $this->getTemplateService()->getAll($authorId);
    }

    public function getTemplatesFromMeta(): object
    {
        return $this->getTemplateService()->getFromMeta();
    }

    public function deleteTemplate(int $templateId): object
    {
        return $this->getTemplateService()->delete($templateId);
    }

    // ---------------------------------------------------------------
    // Messages
    // ---------------------------------------------------------------

    /**
     * Messages go out from the conversation's own number unless
     * $fromPhoneNumberId names another; new threads use the default sender.
     */
    public function sendText(int $conversationId, string $to, string $text, ?string $fromPhoneNumberId = null): object
    {
        return $this->getMessageService()->sendText($conversationId, $to, $text, $fromPhoneNumberId);
    }

    public function sendTemplate(
        int $conversationId,
        string $to,
        string $templateName,
        array $params = [],
        ?string $fromPhoneNumberId = null
    ): object {
        return $this->getMessageService()->sendTemplate($conversationId, $to, $templateName, $params, $fromPhoneNumberId);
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
        return $this->getMessageService()->sendMedia(
            $conversationId, $to, $type, $mediaId, $caption, $filename, $fromPhoneNumberId
        );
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
        return $this->getMessageService()->sendMediaByLink(
            $conversationId, $to, $type, $link, $caption, $filename, $fromPhoneNumberId
        );
    }

    public function uploadMedia(int $profileId, string $filePath, string $mimeType, ?string $phoneNumberId = null): object
    {
        return $this->getMessageService()->uploadMedia($profileId, $filePath, $mimeType, $phoneNumberId);
    }

    public function downloadMedia(int $profileId, string $mediaId, string $type, ?string $caption = null): array
    {
        return $this->getMediaService()->downloadAndStore($profileId, $mediaId, $type, $caption);
    }

    /** Download media received on a given business number with its token. */
    public function downloadMediaForPhoneNumber(string $phoneNumberId, string $mediaId, string $type, ?string $caption = null): array
    {
        return $this->getMediaService()->downloadForPhoneNumber($phoneNumberId, $mediaId, $type, $caption);
    }

    // ---------------------------------------------------------------
    // Webhooks
    // ---------------------------------------------------------------

    public function processWebhook(array $payload): array
    {
        $templateService = $this->getTemplateService();
        $messageService = $this->getMessageService();
        $results = [];

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $field = $change['field'] ?? '';
                $value = $change['value'] ?? [];

                try {
                    if ($field === 'messages') {
                        $msgs = $value['messages'] ?? [];
                        foreach ($msgs as $msg) {
                            $results[] = $messageService->handleIncomingMessageFromWebhook($entry, $value, $msg);
                        }
                        $statuses = $value['statuses'] ?? [];
                        foreach ($statuses as $st) {
                            $results[] = $messageService->handleStatusUpdatePublic($st);
                        }
                    } elseif ($field === 'message_template_status_update' || ($value['event'] ?? '') === 'MESSAGE_TEMPLATE_STATUS_UPDATE') {
                        $templateService->handleStatusUpdate($payload);
                        $results[] = (object)['type' => 'template_status_update', 'status' => 'processed'];
                    } elseif (CoexistenceWebhookService::handles($field)) {
                        array_push(
                            $results,
                            ...$this->processCoexistenceWebhook($field, $value, isset($entry['id']) ? (string) $entry['id'] : null)
                        );
                    } else {
                        if ($field !== '') {
                            error_log('WhatsApp webhook unknown field: ' . $field);
                        }
                        $results[] = (object)['type' => 'unknown', 'field' => $field];
                    }
                } catch (\Throwable $e) {
                    error_log('WhatsApp webhook change processing error: ' . $e->getMessage());
                    $results[] = (object)['type' => 'error', 'field' => $field, 'error' => $e->getMessage()];
                }
            }
        }

        return $results;
    }

    public function verifyWebhook(string $mode, string $token, string $challenge): string
    {
        $verifyToken = $_ENV['WHATSAPP_WEBHOOK_VERIFY_TOKEN'] ?? '';

        if ($mode === 'subscribe' && $token === $verifyToken) {
            http_response_code(200);
            return $challenge;
        }

        http_response_code(403);
        return 'Verification failed';
    }
}
