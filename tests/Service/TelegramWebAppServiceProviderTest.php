<?php

namespace Micromagicman\TelegramWebApp\Tests\Service;

use BadMethodCallException;
use DOMDocument;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Micromagicman\TelegramWebApp\Dto\TelegramUser;
use Micromagicman\TelegramWebApp\Facade\TelegramFacade;
use Micromagicman\TelegramWebApp\Service\TelegramWebAppService;
use Micromagicman\TelegramWebApp\TelegramWebAppServiceProvider;
use Micromagicman\TelegramWebApp\Tests\Fixtures\StubBotApi;
use Micromagicman\TelegramWebApp\Util\Crypto;
use Micromagicman\TelegramWebApp\Util\Time;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

class TelegramWebAppServiceProviderTest extends TestCase
{
    use WithWorkbench;

    protected function useDisabledMode(Application $app): void
    {
        $app['config']->set('telegram-webapp.enabled', false);
    }

    protected function useTestTelegramBotToken(Application $app): void
    {
        $app['config']->set('telegram-webapp.botToken', 'test-token');
    }

    /**
     * @throws Exception
     */
    protected function useCryptoServiceMock(Application $app): void
    {
        $cryptoMock = $this->createMock(Crypto::class);
        $cryptoMock->expects($this->atLeast(2))
            ->method('hmacSHA256')
            ->willReturn('1e22c77f7ed7c91699d93eaf3925dc7e84a3ebb695642bb6a7664e34df63cc32');
        $app->singleton(Crypto::class, fn () => $cryptoMock);
    }

    protected function useAuthDateLifetimeMinute(Application $app): void
    {
        $app['config']->set('telegram-webapp.authDateLifetimeSeconds', 60);
    }

    #[Test]
    public function test_publish_config_in_console_context()
    {
        Artisan::call('vendor:publish', ['--provider' => TelegramWebAppServiceProvider::class]);
        $publishedFilePath = config_path('telegram-webapp.php');
        $this->assertTrue(file_exists($publishedFilePath), 'Config file was not published.');
    }

    #[Test]
    public function test_web_app_page_loads_correctly()
    {
        $webAppPageResponse = $this->get('/');
        $dom = $this->loadDOM($webAppPageResponse->getContent());
        $webAppScript = $dom->getElementById('telegram-webapp-script');
        $pageContentBlock = $dom->getElementById('app-content');

        $this->assertNotNull($pageContentBlock);
        $this->assertNotNull($webAppScript);
        $this->assertEquals($webAppScript->getAttribute('src'), config('telegram-webapp.webAppScriptLocation'));
        $this->assertEquals(200, $webAppPageResponse->getStatusCode());
    }

    #[Test]
    #[DefineEnvironment('useDisabledMode')]
    public function test_web_app_page_loads_correctly_in_disabled_mode()
    {
        $webAppPageResponse = $this->get('/');
        $dom = $this->loadDOM($webAppPageResponse->getContent());
        $webAppScript = $dom->getElementById('telegram-webapp-script');
        $pageContentBlock = $dom->getElementById('app-content');

        $this->assertEquals(200, $webAppPageResponse->getStatusCode());
        $this->assertNotNull($pageContentBlock);
        $this->assertNull($webAppScript);
    }

    #[Test]
    #[DefineEnvironment('useDisabledMode')]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_api_request_with_disabled_mode()
    {
        $response = $this->post('/api/telegram-webapp');
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['message' => 'OK'], $response->json());
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_request_passed_with_invalid_user_data_json()
    {
        $response = $this->post('/api/telegram-webapp?query_id=AAE0m7oLAAAAADSbugtKyT4p&user=NOT_JSON&auth_date=1698814911&hash=1e22c77f7ed7c91699d93eaf3925dc7e84a3ebb695642bb6a7664e34df63cc32');
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['message' => 'OK'], $response->json());
        $this->assertNull(TelegramFacade::getWebAppUser());
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_request_passed_with_valid_telegram_data()
    {
        $response = $this->post('/api/telegram-webapp?query_id=AAE0m7oLAAAAADSbugtKyT4p&user={"id":111111111,"first_name":"Evgen","last_name":"Evgen","username":"micromagicman","language_code":"xx","is_premium":true,"allows_write_to_pm":true}&auth_date=1698814911&hash=dfe88aa8ef09d25f3de5a4c88dae3058ba480f3fece4dcfda376111617df11da');
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['message' => 'OK'], $response->json());

        $expectedUser = new TelegramUser([
            'id' => 111111111,
            'first_name' => 'Evgen',
            'last_name' => 'Evgen',
            'username' => 'micromagicman',
            'language_code' => 'xx',
            'is_premium' => true,
            'allows_write_to_pm' => true,
        ]);

        $this->assertEquals($expectedUser, TelegramFacade::getWebAppUser());
        $this->assertEquals($expectedUser, TelegramFacade::getWebAppUser(request()));
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_request_declined_without_telegram_data()
    {
        $response = $this->post('/api/telegram-webapp');
        $this->assertEquals(config('telegram-webapp.error.status'), $response->getStatusCode());
        $this->assertNull(TelegramFacade::getWebAppUser());
    }

    #[Test]
    #[DataProvider('malformedInitDataProvider')]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_request_declined_with_malformed_telegram_data(string $queryString)
    {
        $response = $this->post("/api/telegram-webapp?$queryString");
        $this->assertEquals(config('telegram-webapp.error.status'), $response->getStatusCode());
    }

    public static function malformedInitDataProvider(): array
    {
        $user = '{"id":111111111,"first_name":"Evgen"}';
        $hash = 'dfe88aa8ef09d25f3de5a4c88dae3058ba480f3fece4dcfda376111617df11da';

        return [
            'missing hash' => ["user=$user&auth_date=1698814911"],
            'missing auth_date' => ["user=$user&hash=$hash"],
            'non-numeric auth_date' => ["user=$user&auth_date=yesterday&hash=$hash"],
            'user as array' => ["user[]=x&auth_date=1698814911&hash=$hash"],
            'hash as array' => ["user=$user&auth_date=1698814911&hash[]=$hash"],
            'other field as array' => ["query_id[]=x&user=$user&auth_date=1698814911&hash=$hash"],
        ];
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_verify_init_data_falls_back_to_current_request()
    {
        $this->post('/api/telegram-webapp?query_id=AAE0m7oLAAAAADSbugtKyT4p&user={"id":111111111,"first_name":"Evgen","last_name":"Evgen","username":"micromagicman","language_code":"xx","is_premium":true,"allows_write_to_pm":true}&auth_date=1698814911&hash=dfe88aa8ef09d25f3de5a4c88dae3058ba480f3fece4dcfda376111617df11da');

        $this->assertTrue(TelegramFacade::verifyInitData());
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_telegram_user_is_injected_into_controller()
    {
        $response = $this->post('/api/telegram-webapp/user?query_id=AAE0m7oLAAAAADSbugtKyT4p&user={"id":111111111,"first_name":"Evgen","last_name":"Evgen","username":"micromagicman","language_code":"xx","is_premium":true,"allows_write_to_pm":true}&auth_date=1698814911&hash=dfe88aa8ef09d25f3de5a4c88dae3058ba480f3fece4dcfda376111617df11da');
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['id' => 111111111, 'first_name' => 'Evgen'], $response->json());
    }

    private const VALID_INIT_DATA = 'query_id=AAE0m7oLAAAAADSbugtKyT4p&user={"id":111111111,"first_name":"Evgen","last_name":"Evgen","username":"micromagicman","language_code":"xx","is_premium":true,"allows_write_to_pm":true}&auth_date=1698814911&hash=dfe88aa8ef09d25f3de5a4c88dae3058ba480f3fece4dcfda376111617df11da';

    protected function useNoInitDataHeader(Application $app): void
    {
        $app['config']->set('telegram-webapp.initDataHeader', '');
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_request_passed_with_init_data_in_header()
    {
        $response = $this->post('/api/telegram-webapp', [], ['X-Telegram-Init-Data' => self::VALID_INIT_DATA]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertTrue(TelegramFacade::verifyInitData());
        $this->assertSame('AAE0m7oLAAAAADSbugtKyT4p', webAppQueryId());
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_url_encoded_init_data_in_header_is_accepted()
    {
        parse_str(self::VALID_INIT_DATA, $fields);

        $response = $this->post('/api/telegram-webapp', [], ['X-Telegram-Init-Data' => http_build_query($fields)]);
        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_header_is_preferred_over_query()
    {
        $response = $this->post('/api/telegram-webapp?query_id=x&user=NOT_JSON&auth_date=1698814911&hash=0000', [], ['X-Telegram-Init-Data' => self::VALID_INIT_DATA]);
        $this->assertEquals(200, $response->getStatusCode());

        $response = $this->post('/api/telegram-webapp?'.self::VALID_INIT_DATA, [], ['X-Telegram-Init-Data' => 'user=NOT_JSON&auth_date=1698814911&hash=0000']);
        $this->assertEquals(config('telegram-webapp.error.status'), $response->getStatusCode());
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_telegram_user_is_injected_from_header()
    {
        $response = $this->post('/api/telegram-webapp/user', [], ['X-Telegram-Init-Data' => self::VALID_INIT_DATA]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['id' => 111111111, 'first_name' => 'Evgen'], $response->json());
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    #[DefineEnvironment('useNoInitDataHeader')]
    public function test_empty_header_name_reads_the_query_only()
    {
        $response = $this->post('/api/telegram-webapp', [], ['X-Telegram-Init-Data' => self::VALID_INIT_DATA]);
        $this->assertEquals(config('telegram-webapp.error.status'), $response->getStatusCode());

        $response = $this->post('/api/telegram-webapp?'.self::VALID_INIT_DATA);
        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_declined_init_data_is_not_logged()
    {
        Log::spy();

        $this->post('/api/telegram-webapp', [], ['X-Telegram-Init-Data' => 'user=NOT_JSON&auth_date=1698814911&hash=secret-hash']);

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context = []): bool => $message === 'Telegram WebApp User is invalid!' && $context === []);
    }

    #[Test]
    #[DefineEnvironment('useCryptoServiceMock')]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_telegram_user_injection_aborts_without_valid_user()
    {
        $response = $this->post('/api/telegram-webapp/user?query_id=AAE0m7oLAAAAADSbugtKyT4p&user=NOT_JSON&auth_date=1698814911&hash=1e22c77f7ed7c91699d93eaf3925dc7e84a3ebb695642bb6a7664e34df63cc32');
        $this->assertEquals(config('telegram-webapp.error.status'), $response->getStatusCode());
    }

    #[Test]
    #[DefineEnvironment('useCryptoServiceMock')]
    #[DefineEnvironment('useTestTelegramBotToken')]
    #[DefineEnvironment('useAuthDateLifetimeMinute')]
    public function test_request_passed_with_valid_auth_date()
    {
        $authDate = time() - 55;
        $response = $this->post("/api/telegram-webapp?query_id=AAE0m7oLAAAAADSbugtKyT4p&user={\"id\":111111111,\"first_name\":\"Evgen\",\"last_name\":\"Evgen\",\"username\":\"micromagicman\",\"language_code\":\"xx\",\"is_premium\":true,\"allows_write_to_pm\":true}&auth_date=$authDate&hash=1e22c77f7ed7c91699d93eaf3925dc7e84a3ebb695642bb6a7664e34df63cc32");
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['message' => 'OK'], $response->json());
        $expectedUser = new TelegramUser([
            'id' => 111111111,
            'first_name' => 'Evgen',
            'last_name' => 'Evgen',
            'username' => 'micromagicman',
            'language_code' => 'xx',
            'is_premium' => true,
            'allows_write_to_pm' => true,
        ]);

        $this->assertEquals($expectedUser, TelegramFacade::getWebAppUser());
        $this->assertEquals($expectedUser, TelegramFacade::getWebAppUser(request()));
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    #[DefineEnvironment('useAuthDateLifetimeMinute')]
    public function test_request_passed_with_invalid_auth_date()
    {
        $authDate = time() - 61;
        $response = $this->post("/api/telegram-webapp?query_id=AAE0m7oLAAAAADSbugtKyT4p&user={\"id\":111111111,\"first_name\":\"Evgen\",\"last_name\":\"Evgen\",\"username\":\"micromagicman\",\"language_code\":\"xx\",\"is_premium\":true,\"allows_write_to_pm\":true}&auth_date=$authDate&hash=1e22c77f7ed7c91699d93eaf3925dc7e84a3ebb695642bb6a7664e34df63cc32");
        $this->assertEquals(403, $response->getStatusCode());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_telegram_bot_api_proxy_with_existing_method()
    {
        $mockApi = $this->getMockBuilder(StubBotApi::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMe'])
            ->getMock();
        $mockApi->expects($this->once())
            ->method('getMe')
            ->willReturn(['ok' => true]);
        $service = new TelegramWebAppService($mockApi, new Crypto, new Time);
        $result = $service->getMe();
        $this->assertEquals(['ok' => true], $result);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_telegram_bot_api_proxy_with_not_existing_method()
    {
        $mockApi = $this->createStub(StubBotApi::class);
        $service = new TelegramWebAppService($mockApi, new Crypto, new Time);
        $this->assertThrows(
            fn () => $service->notExists(),
            BadMethodCallException::class,
            'Method notExists does not exists in Telegram bot api'
        );
    }

    #[Test]
    #[DefineEnvironment('useTestTelegramBotToken')]
    public function test_get_web_app_data_maps_all_fields()
    {
        $request = Request::create('/api/telegram-webapp', 'GET', [
            'query_id' => 'AAE0m7oLAAAAADSbugtKyT4p',
            'user' => json_encode(['id' => 111111111, 'first_name' => 'Evgen']),
            'receiver' => json_encode(['id' => 222222222, 'first_name' => 'Other']),
            'chat' => json_encode(['id' => 333333333, 'type' => 'group', 'title' => 'Test']),
            'chat_type' => 'group',
            'chat_instance' => '444444444',
            'start_param' => 'ref123',
            'can_send_after' => '1698815000',
            'auth_date' => '1698814911',
            'signature' => 'abc123',
        ]);

        $service = new TelegramWebAppService(new StubBotApi, new Crypto, new Time);
        $data = $service->getWebAppData($request);

        $this->assertSame('AAE0m7oLAAAAADSbugtKyT4p', $data->getQueryId());
        $this->assertSame(111111111, $data->getUser()->getId());
        $this->assertSame(222222222, $data->getReceiver()->getId());
        $this->assertSame(333333333, $data->getChat()->getId());
        $this->assertSame('group', $data->getChatType());
        $this->assertSame('444444444', $data->getChatInstance());
        $this->assertSame('ref123', $data->getStartParam());
        $this->assertSame(1698815000, $data->getCanSendAfter());
        $this->assertSame(1698814911, $data->getAuthDate());
        $this->assertSame('abc123', $data->getSignature());
    }

    protected function useSignatureValidation(Application $app): void
    {
        $app['config']->set('telegram-webapp.signature.enabled', true);
        $app['config']->set('telegram-webapp.signature.botId', '7342037359');
    }

    #[Test]
    #[DefineEnvironment('useSignatureValidation')]
    public function test_signature_validation_passes_for_valid_telegram_signature()
    {
        $service = new TelegramWebAppService(new StubBotApi, new Crypto, new Time);

        $this->assertTrue($service->verifyInitData($this->signatureRequest()));
    }

    #[Test]
    #[DefineEnvironment('useSignatureValidation')]
    public function test_signature_validation_fails_for_tampered_signature()
    {
        $service = new TelegramWebAppService(new StubBotApi, new Crypto, new Time);
        $request = Request::create('/path', 'GET', [
            'user' => $this->signatureUserJson(),
            'chat_instance' => '8134722200314281151',
            'chat_type' => 'private',
            'auth_date' => '1733584787',
            'signature' => 'tampered-signature-value',
        ]);

        $this->assertFalse($service->verifyInitData($request));
    }

    #[Test]
    #[DefineEnvironment('useSignatureValidation')]
    public function test_signature_validation_fails_for_array_field()
    {
        $service = new TelegramWebAppService(new StubBotApi, new Crypto, new Time);
        $request = Request::create('/path', 'GET', [
            'user' => $this->signatureUserJson(),
            'chat_instance' => '8134722200314281151',
            'chat_type' => ['private'],
            'auth_date' => '1733584787',
            'signature' => 'zL-ucjNyREiHDE8aihFwpfR9aggP2xiAo3NSpfe-p7IbCisNlDKlo7Kb6G4D0Ao2mBrSgEk4maLSdv6MLIlADQ',
        ]);

        $this->assertFalse($service->verifyInitData($request));
    }

    protected function useSignatureValidationTokenBotId(Application $app): void
    {
        $app['config']->set('telegram-webapp.signature.enabled', true);
        $app['config']->set('telegram-webapp.botToken', '7342037359:TESTTOKEN');
    }

    protected function useSignatureValidationInvalidKey(Application $app): void
    {
        $app['config']->set('telegram-webapp.signature.enabled', true);
        $app['config']->set('telegram-webapp.signature.botId', '7342037359');
        $app['config']->set('telegram-webapp.signature.publicKey', 'not-a-hex-key');
    }

    #[Test]
    #[DefineEnvironment('useSignatureValidation')]
    public function test_signature_validation_fails_when_signature_missing()
    {
        $service = new TelegramWebAppService(new StubBotApi, new Crypto, new Time);
        $request = Request::create('/path', 'GET', [
            'user' => $this->signatureUserJson(),
            'chat_instance' => '8134722200314281151',
            'chat_type' => 'private',
            'auth_date' => '1733584787',
        ]);

        $this->assertFalse($service->verifyInitData($request));
    }

    #[Test]
    #[DefineEnvironment('useSignatureValidation')]
    public function test_signature_validation_fails_for_invalid_base64_signature()
    {
        $service = new TelegramWebAppService(new StubBotApi, new Crypto, new Time);
        $request = Request::create('/path', 'GET', [
            'user' => $this->signatureUserJson(),
            'chat_instance' => '8134722200314281151',
            'chat_type' => 'private',
            'auth_date' => '1733584787',
            'signature' => 'not_a_valid_base64!',
        ]);

        $this->assertFalse($service->verifyInitData($request));
    }

    #[Test]
    #[DefineEnvironment('useSignatureValidationTokenBotId')]
    public function test_signature_validation_derives_bot_id_from_token()
    {
        $service = new TelegramWebAppService(new StubBotApi, new Crypto, new Time);

        $this->assertTrue($service->verifyInitData($this->signatureRequest()));
    }

    #[Test]
    #[DefineEnvironment('useSignatureValidationInvalidKey')]
    public function test_signature_validation_fails_for_invalid_public_key()
    {
        $service = new TelegramWebAppService(new StubBotApi, new Crypto, new Time);

        $this->assertFalse($service->verifyInitData($this->signatureRequest()));
    }

    private function signatureRequest(): Request
    {
        return Request::create('/path', 'GET', [
            'user' => $this->signatureUserJson(),
            'chat_instance' => '8134722200314281151',
            'chat_type' => 'private',
            'auth_date' => '1733584787',
            'signature' => 'zL-ucjNyREiHDE8aihFwpfR9aggP2xiAo3NSpfe-p7IbCisNlDKlo7Kb6G4D0Ao2mBrSgEk4maLSdv6MLIlADQ',
        ]);
    }

    private function signatureUserJson(): string
    {
        return '{"id":279058397,"first_name":"Vladislav + - ? \/","last_name":"Kibenko","username":"vdkfrost","language_code":"ru","is_premium":true,"allows_write_to_pm":true,"photo_url":"https:\/\/t.me\/i\/userpic\/320\/4FPEE4tmP3ATHa57u6MqTDih13LTOiMoKoLDRG4PnSA.svg"}';
    }

    private function loadDOM(string $htmlContent): DOMDocument
    {
        $dom = new DOMDocument;
        $dom->loadHTML($htmlContent);

        return $dom;
    }
}
