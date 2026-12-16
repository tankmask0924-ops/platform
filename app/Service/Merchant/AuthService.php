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

namespace App\Service\Merchant;

use App\Auth\MerchantJwtGuard;
use App\Dao\MerchantDao;
use App\Model\Merchant;
use App\Model\SecurityLog;
use App\Notify\Sms\Mobile;
use App\Service\AbstractService;
use App\Service\Security\SecurityLogService;
use App\Service\Sms\SmsCodeService;
use App\Service\Sms\SmsService;
use Hyperf\Database\Exception\QueryException;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Hyperf\Redis\Redis;

/**
 * 商户管理后台（web/merchant）账户注册/登录（requirements.md 4.1、8.2）。
 *
 * 跟 App\Service\OpenApi\* 是两套不相干的东西：这里服务的是人类浏览器会话
 * （App\Controller\Merchant\AuthController + App\Middleware\MerchantAuthMiddleware），
 * 不是第三方服务器对服务器的开放 API 调用。
 *
 * 校验方式选择：没有用 App\Request\*+FormRequest+#[Scene]（参考 app/Request/UserRequest.php
 * 的既有写法），因为 register 的必填字段依赖 type 是 company 还是 individual，
 * 这种「按另一个字段的值切换必填集合」的条件校验，用 Hyperf 的 Scene（选择一组固定字段名）
 * 表达不直接，容易写成两个 Scene 再在 Controller 里根据 type 选 Scene，反而更绕；
 * 手写校验能把「至少二选一」「跟另一列做唯一性检查」这类逻辑放在同一个方法里，逻辑更直白。
 * login 同理，为了跟 register 风格一致也走手写校验，没有单独混用 FormRequest。
 *
 * 密码最低要求：8 位以上，没有更复杂的强度规则（大小写/数字/符号），仅为跟明显弱密码
 * （空、几位数字）划清界限，requirements.md 没有给出具体强度要求，这是本任务的判断。
 */
class AuthService extends AbstractService
{
    private const MIN_PASSWORD_LENGTH = 8;

    private const GENERIC_LOGIN_FAIL_MESSAGE = '账号或密码错误';

    private const TICKET_TTL_SECONDS = 600;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected QualificationService $qualificationService;

    #[Inject]
    protected MerchantJwtGuard $tokenGuard;

    #[Inject]
    protected SecurityLogService $securityLogService;

    #[Inject]
    protected SmsService $smsService;

    #[Inject]
    protected SmsCodeService $smsCodeService;

    #[Inject]
    protected Redis $redis;

    /**
     * @param array<string, mixed> $data
     */
    public function register(array $data): Merchant
    {
        $type = is_string($data['type'] ?? null) ? $data['type'] : '';
        $phone = trim((string) ($data['phone'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $password = (string) ($data['password'] ?? '');

        $this->validateRegister($type, $phone, $email, $password, $data);

        return Db::transaction(function () use ($type, $phone, $email, $password, $data) {
            try {
                $merchant = $this->merchantDao->create([
                    'type' => $type,
                    'phone' => $phone !== '' ? $phone : null,
                    'email' => $email !== '' ? $email : null,
                    'password' => password_hash($password, PASSWORD_BCRYPT),
                    'status' => 'pending',
                ]);
            } catch (QueryException $e) {
                // 兜底：跟上面 validateRegister() 里的唯一性预检查一起构成防线，
                // 防止两个并发注册请求都通过预检查后在数据库唯一约束上撞车，
                // 让原始 DB 异常以 500 的形式泄露出去。
                throw new HttpException(422, '手机号或邮箱已被注册', 0, $e);
            }

            $this->qualificationService->createPending((int) $merchant->id, $type, $data);

            return $merchant;
        });
    }

    /**
     * 第一步：账号（手机号或邮箱）+ 密码。商户开了登录短信验证、绑定了手机、平台启用了短信时，返回 ticket
     * （验证码已发出，code_sent 为 false 表示 60 秒内刚发过、没再发），再用 verifyLogin() 换 token；否则直接返回 token。
     *
     * @return array{need_sms: true, ticket: string, mobile: string, code_sent: bool}|array{token: string, username: string}
     */
    public function login(string $username, string $password): array
    {
        $username = trim($username);

        $merchant = $username === '' ? null : $this->merchantDao->newQuery()
            ->where(static fn ($q) => $q->where('phone', $username)->orWhere('email', $username))
            ->first();

        if (! $merchant) {
            $this->securityLogService->loginFailed(SecurityLog::PORTAL_MERCHANT, null, $username, null, SecurityLog::REASON_UNKNOWN_USER);
            throw new HttpException(401, self::GENERIC_LOGIN_FAIL_MESSAGE);
        }
        if (! password_verify($password, $merchant->password)) {
            $this->securityLogService->loginFailed(SecurityLog::PORTAL_MERCHANT, $merchant->id, $username, $merchant->id, SecurityLog::REASON_WRONG_PASSWORD);
            throw new HttpException(401, self::GENERIC_LOGIN_FAIL_MESSAGE);
        }

        if ($merchant->status === 'disabled') {
            $this->securityLogService->loginFailed(SecurityLog::PORTAL_MERCHANT, $merchant->id, $username, $merchant->id, SecurityLog::REASON_DISABLED);
            // 密码本身是对的，只是账号被禁用了，跟「账号或密码错误」是不同性质的失败，
            // 用 403（access denied）而不是 401（unauthenticated）。
            throw new HttpException(403, '账号已被禁用');
        }

        if (! $this->needsSms($merchant)) {
            return $this->finishLogin($merchant, $username);
        }
        $ticket = bin2hex(random_bytes(24));
        $this->redis->setex($this->ticketKey($ticket), self::TICKET_TTL_SECONDS, (string) json_encode([
            'merchant_id' => $merchant->id,
            'mobile' => $merchant->phone,
            'username' => $username,
        ]));
        $this->securityLogService->merchant(SecurityLog::EVENT_LOGIN_SMS_SENT, $merchant->id, $username);

        return [
            'need_sms' => true,
            'ticket' => $ticket,
            'mobile' => Mobile::mask((string) $merchant->phone),
            'code_sent' => $this->sendLoginCode((string) $merchant->phone),
        ];
    }

    /**
     * 重新发送登录验证码（60 秒一次）。
     *
     * @return array{mobile: string}
     */
    public function resendLoginCode(string $ticket): array
    {
        [, $mobile] = $this->ticket($ticket);
        $this->smsCodeService->send(SmsCodeService::SCENE_MERCHANT_LOGIN, $mobile);

        return ['mobile' => Mobile::mask($mobile)];
    }

    /**
     * 第二步：ticket + 验证码换 token。验证码错不作废 ticket，验证码输错 5 次作废，要重新获取。
     *
     * @return array{token: string, username: string}
     */
    public function verifyLogin(string $ticket, string $code): array
    {
        [$merchant, $mobile, $username] = $this->ticket($ticket);
        try {
            $this->smsCodeService->verify(SmsCodeService::SCENE_MERCHANT_LOGIN, $mobile, $code);
        } catch (HttpException $e) {
            $this->securityLogService->loginFailed(SecurityLog::PORTAL_MERCHANT, $merchant->id, $username, $merchant->id, SecurityLog::REASON_SMS_CODE);
            throw $e;
        }
        $this->redis->del($this->ticketKey($ticket));

        return $this->finishLogin($merchant, $username);
    }

    /**
     * 平台启用了短信、商户还没绑定手机时，商户后台必须先绑定手机（MerchantAuthMiddleware 据此拦截）。
     */
    public function mustBindMobile(Merchant $merchant): bool
    {
        return ($merchant->phone ?? '') === '' && $this->smsService->available();
    }

    /**
     * 给要绑定的新手机号发验证码。
     */
    public function sendBindCode(Merchant $merchant, mixed $mobile): void
    {
        $mobile = $this->newMobile($merchant, $mobile);
        $this->smsCodeService->send(SmsCodeService::SCENE_BIND_MOBILE, $mobile);
    }

    /**
     * 绑定或修改手机：登录密码 + 新手机号收到的验证码。手机号也是登录账号和找回密码用的号码，改完用新号码登录。
     *
     * @return array{phone: string}
     */
    public function bindMobile(Merchant $merchant, string $password, mixed $mobile, string $code): array
    {
        $this->assertPassword($merchant, $password);
        $mobile = $this->newMobile($merchant, $mobile);
        $this->smsCodeService->verify(SmsCodeService::SCENE_BIND_MOBILE, $mobile, $code);
        $before = $merchant->phone;
        try {
            $merchant->fill(['phone' => $mobile])->save();
        } catch (QueryException $e) {
            throw new HttpException(422, '这个手机号已被其他商户使用', 0, $e);
        }
        $this->securityLogService->merchant(SecurityLog::EVENT_BIND_MOBILE, $merchant->id, $mobile, [
            'before' => $before === null ? null : Mobile::mask($before),
            'after' => Mobile::mask($mobile),
        ]);

        return ['phone' => $mobile];
    }

    /**
     * 开启 / 关闭登录短信验证。开启要先绑定手机、平台启用了短信；关闭随时可以。
     *
     * @return array{sms_login_enabled: bool}
     */
    public function setSmsLogin(Merchant $merchant, mixed $enabled, string $password): array
    {
        $this->assertPassword($merchant, $password);
        $enabled = filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
        if ($enabled) {
            if (($merchant->phone ?? '') === '') {
                throw new HttpException(422, '请先绑定手机');
            }
            if (! $this->smsService->available()) {
                throw new HttpException(422, '平台还没有开通短信服务，暂时不能开启');
            }
        }
        if ($enabled !== (bool) $merchant->sms_login_enabled) {
            $merchant->fill(['sms_login_enabled' => $enabled])->save();
            $this->securityLogService->merchant(SecurityLog::EVENT_SET_SMS_LOGIN, $merchant->id, (string) ($merchant->phone ?? $merchant->email), ['enabled' => $enabled]);
        }

        return ['sms_login_enabled' => $enabled];
    }

    public function assertPassword(Merchant $merchant, string $password): void
    {
        if ($password === '' || ! password_verify($password, $merchant->password)) {
            throw new HttpException(422, '登录密码不正确');
        }
    }

    private function needsSms(Merchant $merchant): bool
    {
        return $merchant->sms_login_enabled && ($merchant->phone ?? '') !== '' && $this->smsService->available();
    }

    /**
     * 登录时自动发一次验证码；60 秒内刚发过就不再发（之前那条还有效），发送失败照常报错。
     */
    private function sendLoginCode(string $mobile): bool
    {
        try {
            $this->smsCodeService->send(SmsCodeService::SCENE_MERCHANT_LOGIN, $mobile);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 429) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * @return array{0: Merchant, 1: string, 2: string} 商户、发验证码的手机号、登录时填的账号
     */
    private function ticket(string $ticket): array
    {
        $data = $ticket === '' ? null : json_decode((string) $this->redis->get($this->ticketKey($ticket)), true);
        $merchant = is_array($data) ? $this->merchantDao->find((int) $data['merchant_id']) : null;
        // 中途被禁用、删除、改了手机号，都要重新登录
        if ($merchant === null || $merchant->status === 'disabled' || $merchant->phone !== $data['mobile']) {
            throw new HttpException(401, '登录已过期，请重新输入账号密码');
        }

        return [$merchant, (string) $merchant->phone, (string) $data['username']];
    }

    /**
     * @return array{token: string, username: string}
     */
    private function finishLogin(Merchant $merchant, string $username): array
    {
        $this->securityLogService->merchant(SecurityLog::EVENT_LOGIN_SUCCESS, $merchant->id, $username);

        return [
            'token' => $this->tokenGuard->issue($merchant->id, $merchant->password),
            'username' => $username,
        ];
    }

    private function newMobile(Merchant $merchant, mixed $mobile): string
    {
        if (! $this->smsService->available()) {
            throw new HttpException(422, '平台还没有开通短信服务，暂时不能绑定手机');
        }
        $mobile = Mobile::normalize($mobile) ?? throw new HttpException(422, '请填写正确的手机号');
        if ($mobile === $merchant->phone) {
            throw new HttpException(422, '和当前绑定的手机号相同');
        }
        $other = $this->merchantDao->findByPhone($mobile);
        if ($other !== null && $other->id !== $merchant->id) {
            throw new HttpException(422, '这个手机号已被其他商户使用');
        }

        return $mobile;
    }

    private function ticketKey(string $ticket): string
    {
        return 'merchant_login_ticket:' . $ticket;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function validateRegister(string $type, string $phone, string $email, string $password, array $data): void
    {
        if (! in_array($type, QualificationService::TYPES, true)) {
            throw new HttpException(422, 'type 必须是 company 或 individual');
        }

        if ($phone === '' && $email === '') {
            throw new HttpException(422, '手机号和邮箱至少填写一个');
        }

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new HttpException(422, '密码长度至少 ' . self::MIN_PASSWORD_LENGTH . ' 位');
        }

        if ($phone !== '' && $this->merchantDao->newQuery()->where('phone', $phone)->exists()) {
            throw new HttpException(422, '手机号已被注册');
        }

        if ($email !== '' && $this->merchantDao->newQuery()->where('email', $email)->exists()) {
            throw new HttpException(422, '邮箱已被注册');
        }

        $this->qualificationService->validate($type, $data);
    }
}
