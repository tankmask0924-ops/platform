<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\Cases\Auth;

use App\Model\AdminUser;
use App\Model\Merchant;
use App\Model\SecurityLog;
use App\Service\Sms\SmsService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Testing\Client;
use HyperfTest\Cases\Admin\CreatesAdmins;
use HyperfTest\HttpTestCase;
use HyperfTest\RebuildsContainer;

use function Hyperf\Support\make;

/**
 * 短信两步登录（管理后台、商户后台）、商户强制绑定手机、重置 AppSecret 要短信验证码、登录日志。
 * 短信服务换成 FakeSmsService：available 可控，发出去的验证码记在内存里。
 *
 * @internal
 * @coversNothing
 */
class SmsVerificationTest extends HttpTestCase
{
    use CreatesAdmins;
    use RebuildsContainer;

    private const PASSWORD = 'correct-password';

    private FakeSmsService $sms;

    private array $merchantIds = [];

    protected function setUp(): void
    {
        $this->rebuildContainer();
        $this->sms = new FakeSmsService();
        ApplicationContext::getContainer()->set(SmsService::class, $this->sms);
        $this->client = make(Client::class);
    }

    protected function tearDown(): void
    {
        SecurityLog::whereIn('user_id', $this->adminUserIds)->where('portal', SecurityLog::PORTAL_ADMIN)->delete();
        SecurityLog::whereIn('merchant_id', $this->merchantIds)->delete();
        $this->cleanUpAdmins();
        Merchant::withTrashed()->whereKey($this->merchantIds)->forceDelete();
        $this->merchantIds = [];

        parent::tearDown();
    }

    public function testAdminLoginSkipsSmsWhenPlatformHasNoSms()
    {
        $this->sms->enabled = false;
        $admin = $this->createAdminWithPermissions([]);

        $this->assertNotNull($this->loginAs($admin));
        $this->assertSame([], $this->sms->sent);
    }

    public function testAdminWithoutMobileCannotLoginOnceSmsIsEnabled()
    {
        $admin = $this->createAdminWithPermissions([]);

        $response = $this->jsonRequest('POST', '/admin/auth/login', null, ['username' => $admin->username, 'password' => self::PASSWORD]);

        $this->assertSame(403, $response->getStatusCode());
        $log = SecurityLog::where('portal', 'admin')->where('user_id', $admin->id)->orderByDesc('id')->first();
        $this->assertSame(SecurityLog::EVENT_LOGIN_FAILED, $log->event);
        $this->assertSame(SecurityLog::REASON_NO_MOBILE, $log->detail['reason']);
    }

    public function testAdminTwoStepLogin()
    {
        $mobile = $this->randomMobile();
        $admin = $this->createAdminWithPermissions([]);
        AdminUser::where('id', $admin->id)->update(['mobile' => $mobile]);

        $step1 = $this->body($this->jsonRequest('POST', '/admin/auth/login', null, ['username' => $admin->username, 'password' => self::PASSWORD]));
        $this->assertTrue($step1['need_sms']);
        $this->assertTrue($step1['code_sent']);
        $this->assertSame(substr($mobile, 0, 3) . '****' . substr($mobile, -4), $step1['mobile']);
        $this->assertArrayNotHasKey('token', $step1);

        $wrong = $this->jsonRequest('POST', '/admin/auth/login/verify', null, ['ticket' => $step1['ticket'], 'code' => $this->wrongCode($mobile)]);
        $this->assertSame(422, $wrong->getStatusCode());

        // 60 秒内不能重发
        $this->assertSame(429, $this->jsonRequest('POST', '/admin/auth/login/resend', null, ['ticket' => $step1['ticket']])->getStatusCode());

        $ok = $this->body($this->jsonRequest('POST', '/admin/auth/login/verify', null, ['ticket' => $step1['ticket'], 'code' => $this->sms->sent[$mobile]]));
        $this->assertNotEmpty($ok['token']);
        $this->assertSame(200, $this->jsonRequest('GET', '/admin/auth/me', $ok['token'])->getStatusCode());

        // ticket 用过即作废
        $again = $this->jsonRequest('POST', '/admin/auth/login/verify', null, ['ticket' => $step1['ticket'], 'code' => $this->sms->sent[$mobile]]);
        $this->assertSame(401, $again->getStatusCode());

        $events = SecurityLog::where('portal', 'admin')->where('user_id', $admin->id)->orderBy('id')->pluck('event')->all();
        $this->assertSame([SecurityLog::EVENT_LOGIN_SMS_SENT, SecurityLog::EVENT_LOGIN_FAILED, SecurityLog::EVENT_LOGIN_SUCCESS], $events);
    }

    public function testMerchantLoginNeedsSmsOnlyWhenTurnedOn()
    {
        $mobile = $this->randomMobile();
        $merchant = $this->createMerchant(['phone' => $mobile]);

        $direct = $this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $mobile, 'password' => self::PASSWORD]));
        $this->assertNotEmpty($direct['token']);

        $toggle = $this->jsonRequest('PUT', '/merchant/account/sms-login', $direct['token'], ['enabled' => true, 'password' => 'wrong']);
        $this->assertSame(422, $toggle->getStatusCode());
        $toggle = $this->body($this->jsonRequest('PUT', '/merchant/account/sms-login', $direct['token'], ['enabled' => true, 'password' => self::PASSWORD]));
        $this->assertTrue($toggle['sms_login_enabled']);

        $step1 = $this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $mobile, 'password' => self::PASSWORD]));
        $this->assertTrue($step1['need_sms']);
        $ok = $this->body($this->jsonRequest('POST', '/merchant/auth/login/verify', null, ['ticket' => $step1['ticket'], 'code' => $this->sms->sent[$mobile]]));
        $this->assertNotEmpty($ok['token']);

        // 平台关了短信，开着开关也不要验证码
        $this->sms->enabled = false;
        $plain = $this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $mobile, 'password' => self::PASSWORD]));
        $this->assertNotEmpty($plain['token']);

        $this->assertTrue(SecurityLog::where('merchant_id', $merchant->id)->where('event', SecurityLog::EVENT_SET_SMS_LOGIN)->exists());
        $this->assertTrue(SecurityLog::where('merchant_id', $merchant->id)->where('event', SecurityLog::EVENT_LOGIN_SMS_SENT)->exists());
    }

    public function testMerchantWithoutPhoneMustBindBeforeUsingTheBackend()
    {
        $email = 'm' . random_int(100000, 999999) . '@example.com';
        $merchant = $this->createMerchant(['phone' => null, 'email' => $email]);
        $token = $this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $email, 'password' => self::PASSWORD]))['token'];

        $me = $this->body($this->jsonRequest('GET', '/merchant/auth/me', $token));
        $this->assertTrue($me['must_bind_mobile']);
        $this->assertSame(403, $this->jsonRequest('GET', '/merchant/dev-settings', $token)->getStatusCode());

        $mobile = $this->randomMobile();
        $this->assertSame(200, $this->jsonRequest('POST', '/merchant/account/mobile/code', $token, ['mobile' => $mobile])->getStatusCode());
        $wrong = $this->jsonRequest('PUT', '/merchant/account/mobile', $token, ['mobile' => $mobile, 'code' => $this->sms->sent[$mobile], 'password' => 'nope']);
        $this->assertSame(422, $wrong->getStatusCode());
        $bound = $this->body($this->jsonRequest('PUT', '/merchant/account/mobile', $token, ['mobile' => $mobile, 'code' => $this->sms->sent[$mobile], 'password' => self::PASSWORD]));
        $this->assertSame($mobile, $bound['phone']);

        $this->assertSame(200, $this->jsonRequest('GET', '/merchant/dev-settings', $token)->getStatusCode());
        $this->assertSame($mobile, Merchant::find($merchant->id)->phone);
        // 绑定的手机号也是登录账号
        $this->assertNotEmpty($this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $mobile, 'password' => self::PASSWORD]))['token']);
    }

    public function testMerchantCannotBindPhoneUsedByAnotherMerchant()
    {
        $taken = $this->randomMobile();
        $this->createMerchant(['phone' => $taken]);
        $email = 'm' . random_int(100000, 999999) . '@example.com';
        $this->createMerchant(['phone' => null, 'email' => $email]);
        $token = $this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $email, 'password' => self::PASSWORD]))['token'];

        $response = $this->jsonRequest('POST', '/merchant/account/mobile/code', $token, ['mobile' => $taken]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('已被其他商户使用', (string) $response->getBody());
    }

    public function testResetAppSecretNeedsSmsCodeWhenSmsIsEnabled()
    {
        $mobile = $this->randomMobile();
        $merchant = $this->createMerchant(['phone' => $mobile, 'app_key' => 'ak_' . bin2hex(random_bytes(8)), 'app_secret' => 'x']);
        $token = $this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $mobile, 'password' => self::PASSWORD]))['token'];

        $settings = $this->body($this->jsonRequest('GET', '/merchant/dev-settings', $token));
        $this->assertSame(substr($mobile, 0, 3) . '****' . substr($mobile, -4), $settings['reset_secret_mobile']);

        $noCode = $this->jsonRequest('POST', '/merchant/dev-settings/app-secret/reset', $token, ['password' => self::PASSWORD]);
        $this->assertSame(422, $noCode->getStatusCode());

        $this->assertSame(200, $this->jsonRequest('POST', '/merchant/dev-settings/app-secret/reset/code', $token)->getStatusCode());
        $reset = $this->body($this->jsonRequest('POST', '/merchant/dev-settings/app-secret/reset', $token, ['password' => self::PASSWORD, 'code' => $this->sms->sent[$mobile]]));
        $this->assertSame(64, strlen($reset['app_secret']));

        $log = SecurityLog::where('merchant_id', $merchant->id)->where('event', SecurityLog::EVENT_RESET_SECRET)->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString($reset['app_secret'], json_encode($log->toArray()));
    }

    public function testSecurityLogListFiltersAndEmptyResult()
    {
        $this->sms->enabled = false;
        $viewer = $this->createAdminWithPermissions(['security_log.view']);
        $token = $this->loginAs($viewer);
        $this->jsonRequest('POST', '/admin/auth/login', null, ['username' => $viewer->username, 'password' => 'wrong-password']);

        $logs = $this->body($this->jsonRequest('GET', '/admin/security-logs?portal=admin&username=' . $viewer->username, $token));
        $this->assertSame(2, $logs['total']);
        $this->assertSame(SecurityLog::EVENT_LOGIN_FAILED, $logs['data'][0]['event']);
        $this->assertSame(SecurityLog::REASON_WRONG_PASSWORD, $logs['data'][0]['detail']['reason']);
        $this->assertSame(SecurityLog::EVENT_LOGIN_SUCCESS, $logs['data'][1]['event']);

        $empty = $this->body($this->jsonRequest('GET', '/admin/security-logs?username=nobody-' . uniqid(), $token));
        $this->assertSame(0, $empty['total']);
        $this->assertSame([], $empty['data']);

        $noPermission = $this->loginAs($this->createAdminWithPermissions([]));
        $this->assertSame(403, $this->jsonRequest('GET', '/admin/security-logs', $noPermission)->getStatusCode());
    }

    private function createMerchant(array $overrides = []): Merchant
    {
        $merchant = Merchant::create(array_merge([
            'type' => 'company',
            'phone' => $this->randomMobile(),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ], $overrides));
        $this->merchantIds[] = $merchant->id;

        return $merchant;
    }

    private function randomMobile(): string
    {
        return '139' . random_int(10000000, 99999999);
    }

    private function wrongCode(string $mobile): string
    {
        return $this->sms->sent[$mobile] === '000000' ? '111111' : '000000';
    }
}

/**
 * 测试用短信服务：不读配置、不发短信，验证码按手机号记下来。
 */
class FakeSmsService extends SmsService
{
    public bool $enabled = true;

    /** @var array<string, string> */
    public array $sent = [];

    public function __construct()
    {
    }

    public function available(): bool
    {
        return $this->enabled;
    }

    public function sendCode(string $mobile, string $code): void
    {
        $this->sent[$mobile] = $code;
    }
}
