<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Tests;

use ExcelleInsights\WhatsApp\Controller\EmbeddedSignupController;
use ExcelleInsights\WhatsApp\Facade\WhatsAppManager;
use ExcelleInsights\WhatsApp\Repositories\TokenRepository;
use ExcelleInsights\WhatsApp\Support\SecretBox;
use ExcelleInsights\WhatsApp\Tests\Support\FakeHttpClient;
use ExcelleInsights\WhatsApp\Tests\Support\FakeMediaService;
use ExcelleInsights\WhatsApp\Tests\Support\FakeMetaTokenService;
use ExcelleInsights\WhatsApp\Tests\Support\TestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

final class EmbeddedSignupAndMultiNumberTest extends TestCase
{
    private const APP_ID = '1525985898212099';

    private PDO $pdo;
    private FakeHttpClient $http;
    private WhatsAppManager $wa;
    private SecretBox $box;

    protected function setUp(): void
    {
        $_ENV['WHATSAPP_GRAPH_API'] = 'https://graph.test';
        $_ENV['WHATSAPP_API_VERSION'] = 'v22.0';
        $_ENV['WHATSAPP_APP_ID'] = self::APP_ID;
        $_ENV['WHATSAPP_APP_SECRET'] = 'test-secret';
        $_ENV['WHATSAPP_TABLE_PREFIX'] = 'whatsapp';
        unset($_ENV['WHATSAPP_ACCESS_TOKEN']);

        $this->pdo = TestDatabase::create();
        $this->http = new FakeHttpClient();
        $this->wa = new WhatsAppManager($this->http, $this->pdo);
        $this->box = new SecretBox('unit-test-key');
        $this->wa->setSecretBox($this->box);
    }

    private function fakeWaba(string $wabaId, array $phones): void
    {
        $this->http
            ->on('GET', "/{$wabaId}/phone_numbers", ['data' => $phones])
            ->on('POST', "/{$wabaId}/subscribed_apps", ['success' => true])
            ->on('GET', "/{$wabaId}/subscribed_apps", ['data' => [
                ['whatsapp_business_api_data' => ['id' => self::APP_ID, 'name' => 'ExcellePro']],
            ]])
            ->on('GET', "/{$wabaId}", ['id' => $wabaId, 'name' => "Business {$wabaId}"]);
    }

    public function testSignupOfNewNumberStoresWabaTokenSubscribesAndRegistersWithEncryptedPin(): void
    {
        $this->wa->setMetaTokenService(new FakeMetaTokenService('TOKEN-A'));
        $this->fakeWaba('WABA_A', [[
            'id' => 'PN_A', 'display_phone_number' => '+254 700 000001', 'verified_name' => 'Acme',
            'status' => 'PENDING', 'platform_type' => 'NOT_APPLICABLE', 'is_on_biz_app' => false,
        ]]);
        $this->http->on('POST', '/PN_A/register', ['success' => true]);

        $result = $this->wa->completeEmbeddedSignup([
            'code' => 'CODE', 'waba_id' => 'WABA_A', 'phone_number_id' => 'PN_A',
            'business_id' => 'BIZ_A', 'event' => 'FINISH',
        ]);

        $this->assertSame('success', $result->status, json_encode($result->errors));

        // Token stored against the WABA, not as the install-wide default.
        $token = (new TokenRepository($this->pdo))->getForWaba('WABA_A');
        $this->assertNotNull($token);
        $this->assertSame('TOKEN-A', json_decode($token->access_token, true)['access_token']);
        $this->assertNull($token->expires_at, 'non-expiring business token');

        // Every Graph call for this WABA used its own token.
        foreach ($this->http->requests as $request) {
            $this->assertSame('TOKEN-A', $request['token'], $request['url']);
        }

        $register = $this->http->requestsTo('POST', '/PN_A/register');
        $this->assertCount(1, $register);
        $pin = $register[0]['body']['pin'];
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pin);

        $row = $this->wa->phoneNumbers()->find('PN_A');
        $this->assertSame('registered', $row->registration_status);
        $this->assertNotSame($pin, $row->pin_encrypted, 'PIN must not be stored in clear');
        $this->assertSame($pin, $this->box->decrypt($row->pin_encrypted));
        $this->assertSame(1, (int) $row->is_default_sender);

        $this->assertObjectNotHasProperty('pin_encrypted', $result->phone_numbers[0]);
        $this->assertSame('BIZ_A', $this->wa->profiles()->findByWabaId('WABA_A')->business_id);
    }

    public function testCoexistenceSignupSkipsRegistrationAndStartsBothSyncs(): void
    {
        $this->wa->setMetaTokenService(new FakeMetaTokenService('TOKEN-C'));
        $this->fakeWaba('WABA_C', [[
            'id' => 'PN_C', 'display_phone_number' => '+254 711 111111', 'verified_name' => 'Shop',
            'status' => 'CONNECTED', 'platform_type' => 'CLOUD_API', 'is_on_biz_app' => true,
        ]]);
        $this->http->on('POST', '/PN_C/smb_app_data', ['request_id' => 'r1']);

        $result = $this->wa->completeEmbeddedSignup([
            'code' => 'CODE', 'waba_id' => 'WABA_C', 'phone_number_id' => 'PN_C',
            'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
        ]);

        $this->assertSame('success', $result->status, json_encode($result->errors));
        $this->assertCount(0, $this->http->requestsTo('POST', '/register'));

        $syncTypes = array_map(static fn($r) => $r['body']['sync_type'], $this->http->requestsTo('POST', '/PN_C/smb_app_data'));
        $this->assertSame(['smb_app_state_sync', 'history'], $syncTypes);

        $row = $this->wa->phoneNumbers()->find('PN_C');
        $this->assertSame(1, (int) $row->is_coexistence);
        $this->assertSame('not_required', $row->registration_status);
        $this->assertSame('requested', $row->contacts_sync_status);
        $this->assertSame('requested', $row->history_sync_status);
    }

    public function testSignupWithoutSessionIdsUsesGrantedWabas(): void
    {
        $this->wa->setMetaTokenService(new FakeMetaTokenService('TOKEN-G', ['WABA_G']));
        $this->fakeWaba('WABA_G', [[
            'id' => 'PN_G', 'display_phone_number' => '+1 555 0100', 'status' => 'CONNECTED', 'platform_type' => 'CLOUD_API',
        ]]);

        $result = $this->wa->completeEmbeddedSignup(['code' => 'CODE']);

        $this->assertSame('success', $result->status, json_encode($result->errors));
        $this->assertSame('registered', $this->wa->phoneNumbers()->find('PN_G')->registration_status);
        $this->assertCount(0, $this->http->requestsTo('POST', '/register'), 'already live on Cloud API');
    }

    public function testExistingTwoStepPinMarksNumberPinRequiredAndCustomerPinRegistersIt(): void
    {
        $this->wa->setMetaTokenService(new FakeMetaTokenService('TOKEN-P'));
        $this->fakeWaba('WABA_P', [['id' => 'PN_P', 'display_phone_number' => '+254 722 222222', 'status' => 'PENDING']]);
        $this->http->on('POST', '/PN_P/register', ['error' => ['code' => 133005, 'message' => 'Two step verification PIN Mismatch']], 400);

        $result = $this->wa->completeEmbeddedSignup(['code' => 'CODE', 'waba_id' => 'WABA_P', 'phone_number_id' => 'PN_P']);

        $this->assertSame('partial', $result->status);
        $this->assertSame('pin_required', $this->wa->phoneNumbers()->find('PN_P')->registration_status);

        $this->http->on('POST', '/PN_P/register', ['success' => true]);
        $row = $this->wa->registerPhoneNumber('PN_P', '123456');

        $this->assertSame('registered', $row->registration_status);
        $this->assertObjectNotHasProperty('pin_encrypted', $row);
        $last = $this->http->requestsTo('POST', '/PN_P/register');
        $this->assertSame('123456', end($last)['body']['pin']);
    }

    public function testRepliesGoOutFromTheConversationsOwnNumberWithThatWabasToken(): void
    {
        $this->seedTwoNumbers();
        $this->http->on('POST', '/PN_A/messages', ['messages' => [['id' => 'wamid.A']]]);
        $this->http->on('POST', '/PN_B/messages', ['messages' => [['id' => 'wamid.B']]]);

        $convB = $this->wa->conversations()->create(['contact_phone' => '254700123456', 'business_phone_number_id' => 'PN_B']);
        $sent = $this->wa->sendText($convB, '254700123456', 'hello from B');

        $this->assertSame('sent', $sent->status);
        $this->assertSame('PN_B', $sent->phone_number_id);
        $request = $this->http->requestsTo('POST', '/PN_B/messages')[0];
        $this->assertSame('TOKEN-B', $request['token']);
        $this->assertSame('PN_B', $this->wa->messages()->find($sent->local_id)->business_phone_number_id);

        // A conversation with no number yet goes out from the default sender.
        $legacy = $this->wa->conversations()->create(['contact_phone' => '254799000000']);
        $sentDefault = $this->wa->sendText($legacy, '254799000000', 'hi');
        $this->assertSame('PN_A', $sentDefault->phone_number_id);
        $this->assertSame('TOKEN-A', $this->http->requestsTo('POST', '/PN_A/messages')[0]['token']);

        // And the caller can pick a number explicitly.
        $picked = $this->wa->sendText($legacy, '254799000000', 'hi', 'PN_B');
        $this->assertSame('PN_B', $picked->phone_number_id);
    }

    public function testSameContactOnTwoNumbersGetsTwoThreadsAndLegacyThreadIsClaimed(): void
    {
        $repo = $this->wa->conversations();
        $legacy = $repo->create(['contact_phone' => '254700555555']);

        $found = $repo->findBySender('254700555555', null, 'PN_A');
        $this->assertSame($legacy, (int) $found->id, 'legacy thread matches any number');
        $repo->claimBusinessNumber($legacy, 'PN_A');

        $this->assertNull($repo->findBySender('254700555555', null, 'PN_B'), 'claimed thread belongs to PN_A only');
        $onB = $repo->create(['contact_phone' => '254700555555', 'business_phone_number_id' => 'PN_B']);

        $this->assertSame($legacy, (int) $repo->findBySender('254700555555', null, 'PN_A')->id);
        $this->assertSame($onB, (int) $repo->findBySender('254700555555', null, 'PN_B')->id);
    }

    public function testInboundWebhookRecordsReceivingNumberAndDownloadsMediaWithItsToken(): void
    {
        $this->seedTwoNumbers();
        $_ENV['WHATSAPP_MEDIA_PATH'] = sys_get_temp_dir() . '/wa-test-media-' . getmypid();
        $this->http->on('GET', '/MEDIA1', ['url' => 'https://graph.test/dl/MEDIA1', 'mime_type' => 'image/jpeg']);

        // The binary download goes through curl; stub it by pointing at a
        // data URL is not possible, so only the metadata lookup is checked.
        $results = $this->wa->processWebhook(['entry' => [[
            'id' => 'WABA_B',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['phone_number_id' => 'PN_B', 'display_phone_number' => '254711000002'],
                    'contacts' => [['wa_id' => '254700123456', 'profile' => ['name' => 'Jane']]],
                    'messages' => [['from' => '254700123456', 'id' => 'wamid.in1', 'type' => 'text', 'text' => ['body' => 'Hi B']]],
                ],
            ]],
        ]]]);

        $this->assertSame('PN_B', $results[0]->phone_number_id);
        $this->assertSame('PN_B', $this->wa->messages()->findByWaMessageId('wamid.in1')->business_phone_number_id);

        try {
            $this->wa->downloadMediaForPhoneNumber('PN_B', 'MEDIA1', 'image');
        } catch (\Throwable $e) {
            // curl to the fake URL fails; the token used for the lookup is what matters.
        }
        $this->assertSame('TOKEN-B', $this->http->requestsTo('GET', '/MEDIA1')[0]['token']);
    }

    public function testEchoesAreStoredAsOutboundOnTheRightNumber(): void
    {
        $this->seedTwoNumbers();

        $results = $this->wa->processCoexistenceWebhook('smb_message_echoes', [
            'metadata' => ['phone_number_id' => 'PN_B', 'display_phone_number' => '254711000002'],
            'message_echoes' => [[
                'from' => '254711000002', 'to' => '254700123456', 'id' => 'wamid.echo1',
                'timestamp' => '1765880000', 'type' => 'text', 'text' => ['body' => 'Sent from the phone'],
            ]],
        ]);

        $this->assertSame('stored', $results[0]->status);
        $msg = $this->wa->messages()->findByWaMessageId('wamid.echo1');
        $this->assertSame('outbound', $msg->direction);
        $this->assertSame('Sent from the phone', $msg->message_body);
        $conv = $this->wa->conversations()->findById((int) $msg->conversation_id);
        $this->assertSame('PN_B', $conv->business_phone_number_id);
        $this->assertSame(0, (int) $conv->unread_count);

        // Redelivery is ignored.
        $again = $this->wa->processCoexistenceWebhook('smb_message_echoes', [
            'metadata' => ['phone_number_id' => 'PN_B'],
            'message_echoes' => [['to' => '254700123456', 'id' => 'wamid.echo1', 'type' => 'text', 'text' => ['body' => 'x']]],
        ]);
        $this->assertSame('duplicate', $again[0]->status);
    }

    public function testEchoedMediaIsDownloadedWithTheNumbersToken(): void
    {
        $this->seedTwoNumbers();
        $media = new FakeMediaService(['MEDIA_GONE']);
        $this->wa->setMediaService($media);

        $results = $this->wa->processCoexistenceWebhook('smb_message_echoes', [
            'metadata' => ['phone_number_id' => 'PN_B'],
            'message_echoes' => [
                ['to' => '254700123456', 'id' => 'wamid.vid', 'type' => 'video',
                 'video' => ['id' => 'MEDIA_V', 'mime_type' => 'video/mp4', 'caption' => 'Site tour']],
                ['to' => '254700123456', 'id' => 'wamid.gone', 'type' => 'image',
                 'image' => ['id' => 'MEDIA_GONE', 'mime_type' => 'image/jpeg']],
            ],
        ]);

        $this->assertSame([
            ['phone_number_id' => 'PN_B', 'media_id' => 'MEDIA_V', 'type' => 'video'],
            ['phone_number_id' => 'PN_B', 'media_id' => 'MEDIA_GONE', 'type' => 'image'],
        ], $media->downloads);

        $video = $this->wa->messages()->findByWaMessageId('wamid.vid');
        $this->assertSame('video', $video->media_type);
        $this->assertSame('2026/12/16/MEDIA_V.mp4', $video->media_url);
        $this->assertSame('video/mp4', $video->media_mime_type);
        $this->assertSame('Site tour', $video->caption);
        $this->assertSame('2026/12/16/MEDIA_V.mp4', $results[0]->media_url);
        $this->assertNull($results[0]->media_error);

        // A failed download still stores the message, with the media id to retry.
        $gone = $this->wa->messages()->findByWaMessageId('wamid.gone');
        $this->assertNotNull($gone);
        $this->assertNull($gone->media_url);
        $this->assertSame('MEDIA_GONE', $gone->wa_media_id);
        $this->assertStringContainsString('404', $results[1]->media_error);
    }

    public function testHistoryMediaIsNotDownloaded(): void
    {
        $this->seedTwoNumbers();
        $media = new FakeMediaService();
        $this->wa->setMediaService($media);

        $this->wa->processCoexistenceWebhook('history', [
            'metadata' => ['phone_number_id' => 'PN_B'],
            'history' => [[
                'metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 100],
                'threads' => [[
                    'id' => '254700123456',
                    'messages' => [['from' => '254700123456', 'id' => 'wamid.hvid', 'timestamp' => '1765000000',
                        'type' => 'video', 'video' => ['id' => 'MEDIA_OLD'], 'history_context' => ['status' => 'READ']]],
                ]],
            ]],
        ]);

        $this->assertSame([], $media->downloads);
        $msg = $this->wa->messages()->findByWaMessageId('wamid.hvid');
        $this->assertSame('MEDIA_OLD', $msg->wa_media_id);
    }

    public function testHistoryImportsBothDirectionsWithoutUnreadAndTracksProgress(): void
    {
        $this->seedTwoNumbers();

        $results = $this->wa->processCoexistenceWebhook('history', [
            'metadata' => ['phone_number_id' => 'PN_A', 'display_phone_number' => '254711000001'],
            'history' => [[
                'metadata' => ['phase' => 2, 'chunk_order' => 1, 'progress' => 100],
                'threads' => [[
                    'id' => '254700999999',
                    'messages' => [
                        ['from' => '254700999999', 'id' => 'wamid.h1', 'timestamp' => '1760000000', 'type' => 'text',
                            'text' => ['body' => 'Is the plot available?'], 'history_context' => ['status' => 'READ']],
                        ['from' => '254711000001', 'id' => 'wamid.h2', 'timestamp' => '1760000100', 'type' => 'text',
                            'text' => ['body' => 'Yes it is'], 'history_context' => ['status' => 'DELIVERED']],
                    ],
                ]],
            ]],
        ]);

        $this->assertCount(2, $results);
        $this->assertSame('inbound', $this->wa->messages()->findByWaMessageId('wamid.h1')->direction);
        $this->assertSame('outbound', $this->wa->messages()->findByWaMessageId('wamid.h2')->direction);
        $this->assertSame('delivered', $this->wa->messages()->findByWaMessageId('wamid.h2')->delivery_status);

        $conv = $this->wa->conversations()->findById($results[0]->conversation_id);
        $this->assertSame(0, (int) $conv->unread_count);
        $this->assertNull($conv->session_expires_at, 'history must not open a 24h session');

        $row = $this->wa->phoneNumbers()->find('PN_A');
        $this->assertSame('completed', $row->history_sync_status);
        $this->assertSame(100, (int) $row->history_sync_progress);
    }

    public function testHistoryDeclinedByBusinessIsRecorded(): void
    {
        $this->seedTwoNumbers();
        $results = $this->wa->processCoexistenceWebhook('history', [
            'metadata' => ['phone_number_id' => 'PN_A'],
            'history' => [['errors' => [['code' => 2593109, 'title' => 'History sharing is turned off by user']]]],
        ]);
        $this->assertSame('declined', $results[0]->status);
        $this->assertSame('declined', $this->wa->phoneNumbers()->find('PN_A')->history_sync_status);
    }

    public function testStateSyncCreatesContactsAndReturnsThemForLeadMatching(): void
    {
        $this->seedTwoNumbers();
        $existing = $this->wa->contacts()->create(['phone' => '254700111222']);

        $results = $this->wa->processCoexistenceWebhook('smb_app_state_sync', [
            'metadata' => ['phone_number_id' => 'PN_A'],
            'state_sync' => [
                ['type' => 'contact', 'action' => 'add', 'contact' => ['full_name' => 'Peter Otieno', 'phone_number' => '+254 700 111 222']],
                ['type' => 'contact', 'action' => 'add', 'contact' => ['full_name' => 'New Person', 'phone_number' => '254733444555']],
            ],
        ]);

        $this->assertCount(2, $results);
        $this->assertSame($existing, $results[0]->contact_id);
        $this->assertSame('Peter Otieno', $this->wa->contacts()->findById($existing)->contact_name);
        $this->assertNotNull($this->wa->contacts()->findByPhone('254733444555'));
        $this->assertSame('received', $this->wa->phoneNumbers()->find('PN_A')->contacts_sync_status);
    }

    public function testPartnerRemovedDisconnectsTheWabasNumbers(): void
    {
        $this->seedTwoNumbers();
        $this->wa->processWebhook(['entry' => [[
            'id' => 'WABA_B',
            'changes' => [['field' => 'account_update', 'value' => ['event' => 'PARTNER_REMOVED', 'waba_info' => ['waba_id' => 'WABA_B']]]],
        ]]]);

        $this->assertSame('disconnected', $this->wa->phoneNumbers()->find('PN_B')->status);
        $this->assertSame('active', $this->wa->phoneNumbers()->find('PN_A')->status);
    }

    public function testRouterCallbackRejectsBadSignaturesAndRunsSignupOnGoodOnes(): void
    {
        $this->wa->setMetaTokenService(new FakeMetaTokenService('TOKEN-R'));
        $this->fakeWaba('WABA_R', [['id' => 'PN_R', 'display_phone_number' => '+254 744 000000', 'status' => 'CONNECTED', 'platform_type' => 'CLOUD_API']]);

        $controller = new EmbeddedSignupController($this->wa);
        $body = json_encode(['code' => 'CODE', 'waba_id' => 'WABA_R', 'phone_number_id' => 'PN_R', 'event' => 'FINISH']);

        $bad = $controller->handleRouterCallback($body, 'sha256=deadbeef', 'tenant-secret');
        $this->assertSame(403, $bad['http_status']);

        $good = $controller->handleRouterCallback($body, 'sha256=' . hash_hmac('sha256', $body, 'tenant-secret'), 'tenant-secret');
        $this->assertSame(200, $good['http_status'], json_encode($good['body']));
        $this->assertSame('PN_R', $good['body']['phone_numbers'][0]['phone_number_id']);
        $this->assertSame('WABA_R', $good['body']['phone_numbers'][0]['waba_id']);
    }

    public function testSecretBoxRoundTripAndWrongKeyFails(): void
    {
        $sealed = $this->box->encrypt('482910');
        $this->assertSame('482910', $this->box->decrypt($sealed));

        $this->expectException(\RuntimeException::class);
        (new SecretBox('another-key'))->decrypt($sealed);
    }

    public function testDisconnectLastNumberDeregistersUnsubscribesAndKeepsChats(): void
    {
        $this->seedTwoNumbers();
        $conv = $this->wa->conversations()->create(['contact_phone' => '254700123456', 'business_phone_number_id' => 'PN_A']);
        $this->http
            ->on('POST', '/PN_A/deregister', ['success' => true])
            ->on('DELETE', '/WABA_A/subscribed_apps', ['success' => true]);

        $result = $this->wa->disconnectPhoneNumber('PN_A');

        $this->assertSame([], $result->errors);
        $this->assertTrue($result->waba_unsubscribed);
        $this->assertCount(1, $this->http->requestsTo('POST', '/PN_A/deregister'));
        $this->assertSame('TOKEN-A', $this->http->requestsTo('DELETE', '/WABA_A/subscribed_apps')[0]['token']);

        $row = $this->wa->phoneNumbers()->find('PN_A');
        $this->assertSame('disconnected', $row->status);
        $this->assertSame('deregistered', $row->registration_status);
        $this->assertSame(0, (int) $row->is_default_sender);
        $this->assertObjectNotHasProperty('pin_encrypted', $result->phone_number);

        $this->assertNull((new TokenRepository($this->pdo))->getForWaba('WABA_A'));
        $this->assertNotNull((new TokenRepository($this->pdo))->getForWaba('WABA_B'));
        $this->assertSame('PN_B', $this->wa->defaultSenderId(), 'default moves to a connected number');
        $this->assertNotNull($this->wa->conversations()->findById((int) $conv), 'chats are kept');
    }

    public function testDisconnectKeepsWabaWhenAnotherNumberIsConnected(): void
    {
        $this->seedTwoNumbers();
        $this->wa->phoneNumbers()->upsert('PN_A2', ['waba_id' => 'WABA_A', 'registration_status' => 'registered']);
        $this->http->on('POST', '/PN_A/deregister', ['success' => true]);

        $result = $this->wa->disconnectPhoneNumber('PN_A');

        $this->assertFalse($result->waba_unsubscribed);
        $this->assertCount(0, $this->http->requestsTo('DELETE', '/subscribed_apps'));
        $this->assertNotNull((new TokenRepository($this->pdo))->getForWaba('WABA_A'));
    }

    public function testDisconnectCoexistenceNumberSkipsDeregister(): void
    {
        $this->seedTwoNumbers();
        $this->wa->phoneNumbers()->update('PN_B', ['is_coexistence' => 1, 'registration_status' => 'not_required']);
        $this->http->on('DELETE', '/WABA_B/subscribed_apps', ['success' => true]);

        $result = $this->wa->disconnectPhoneNumber('PN_B');

        $this->assertSame([], $result->errors);
        $this->assertCount(0, $this->http->requestsTo('POST', '/deregister'));
        $row = $this->wa->phoneNumbers()->find('PN_B');
        $this->assertSame('disconnected', $row->status);
        $this->assertSame('not_required', $row->registration_status);
    }

    public function testDisconnectStillMarksNumberWhenMetaRejects(): void
    {
        $this->seedTwoNumbers();
        $this->http
            ->on('POST', '/PN_A/deregister', ['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]], 401)
            ->on('DELETE', '/WABA_A/subscribed_apps', ['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]], 401);

        $result = $this->wa->disconnectPhoneNumber('PN_A');

        $this->assertCount(2, $result->errors);
        $this->assertStringStartsWith('deregister_failed:', $result->errors[0]);
        $this->assertStringStartsWith('unsubscribe_failed:', $result->errors[1]);
        $row = $this->wa->phoneNumbers()->find('PN_A');
        $this->assertSame('disconnected', $row->status);
        $this->assertSame('registered', $row->registration_status, 'Meta still has it registered');
    }

    private function seedTwoNumbers(): void
    {
        $tokens = new TokenRepository($this->pdo);
        $tokens->saveForWaba('WABA_A', ['access_token' => 'TOKEN-A'], null);
        $tokens->saveForWaba('WABA_B', ['access_token' => 'TOKEN-B'], null);

        $phones = $this->wa->phoneNumbers();
        $phones->upsert('PN_A', ['waba_id' => 'WABA_A', 'display_phone_number' => '+254 711 000001', 'registration_status' => 'registered']);
        $phones->upsert('PN_B', ['waba_id' => 'WABA_B', 'display_phone_number' => '+254 711 000002', 'registration_status' => 'registered']);
        $phones->setDefaultSender('PN_A');
    }
}
