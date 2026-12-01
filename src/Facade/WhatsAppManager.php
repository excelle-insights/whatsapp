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

use ExcelleInsights\WhatsApp\Services\BusinessProfileService;
use ExcelleInsights\WhatsApp\Services\TemplateService;
use ExcelleInsights\WhatsApp\Services\MessageService;
use ExcelleInsights\WhatsApp\Services\MediaService;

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

    private function getMessageService(): MessageService
    {
        $client = new MessageClient(
            $this->graphApi,
            $this->apiVersion,
            $this->auth,
            $this->http
        );

        $media = new MediaService(
            $this->getProfileRepo(),
            $client
        );

        return new MessageService(
            $this->getMessageRepo(),
            $this->getProfileRepo(),
            $client,
            $media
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

    public function completeEmbeddedSignup(array $input): object
    {
        return $this->getBusinessProfileService()->completeEmbeddedSignup($input);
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

    public function sendText(int $conversationId, string $to, string $text): object
    {
        return $this->getMessageService()->sendText($conversationId, $to, $text);
    }

    public function sendTemplate(int $conversationId, string $to, string $templateName, array $params = []): object
    {
        return $this->getMessageService()->sendTemplate($conversationId, $to, $templateName, $params);
    }

    public function sendMedia(
        int $conversationId,
        string $to,
        string $type,
        string $mediaId,
        ?string $caption = null,
        ?string $filename = null
    ): object {
        return $this->getMessageService()->sendMedia(
            $conversationId, $to, $type, $mediaId, $caption, $filename
        );
    }

    public function sendMediaByLink(
        int $conversationId,
        string $to,
        string $type,
        string $link,
        ?string $caption = null,
        ?string $filename = null
    ): object {
        return $this->getMessageService()->sendMediaByLink(
            $conversationId, $to, $type, $link, $caption, $filename
        );
    }

    public function uploadMedia(int $profileId, string $filePath, string $mimeType): object
    {
        return $this->getMessageService()->uploadMedia($profileId, $filePath, $mimeType);
    }

    public function downloadMedia(int $profileId, string $mediaId, string $type, ?string $caption = null): array
    {
        $client = new MessageClient(
            $this->graphApi,
            $this->apiVersion,
            $this->auth,
            $this->http
        );

        $media = new MediaService(
            $this->getProfileRepo(),
            $client
        );

        return $media->downloadAndStore($profileId, $mediaId, $type, $caption);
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
                    } elseif ($field === 'account_update') {
                        error_log('WhatsApp webhook account_update: ' . json_encode(['entry_id' => $entry['id'] ?? null, 'value' => $value]));
                        $results[] = (object)['type' => 'account_update', 'entry_id' => $entry['id'] ?? null, 'value' => $value];
                    } elseif (in_array($field, ['smb_message_echoes', 'history', 'smb_app_state_sync'], true)) {
                        error_log('WhatsApp webhook ' . $field . ': ' . json_encode(['entry_id' => $entry['id'] ?? null]));
                        $results[] = (object)['type' => $field, 'entry_id' => $entry['id'] ?? null];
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
