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

namespace App\Service\Sms;

use App\Network\ClientIpResolver;
use App\Network\IpAddress;
use App\Service\AbstractService;
use Hyperf\Context\Context;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\Logger\LoggerFactory;
use Hyperf\Redis\Redis;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * 短信验证码（登录、绑定手机、重置 AppSecret）：6 位数字，5 分钟有效，按「场景 + 手机号」存 Redis（只存哈希），
 * 各场景的验证码互不通用。
 *
 * - 同一手机号 60 秒一次，1 小时最多 5 次，一天最多 10 次；
 * - 同一 IP（所有场景、所有手机号合计）1 小时最多 10 次，一天最多 30 次。IP 取法同操作日志（ClientIpResolver，
 *   反向代理后面要配 OPEN_API_TRUSTED_PROXIES），取不到或是本机回环地址时不按 IP 限，免得一个人刷满全站都收不到；
 * - 被限制拦下的这次不计数，发送失败撤销计数，可以马上重试；
 * - 输错 5 次作废，验证通过立即作废。
 *
 * 找回密码沿用 App\Service\Merchant\PasswordService 自己的验证码（10 分钟有效、账号不存在也返回同样结果），不走这里。
 */
class SmsCodeService extends AbstractService
{
    public const SCENE_ADMIN_LOGIN = 'admin_login';

    public const SCENE_MERCHANT_LOGIN = 'merchant_login';

    public const SCENE_BIND_MOBILE = 'bind_mobile';

    public const SCENE_RESET_SECRET = 'reset_secret';

    public const COOLDOWN_SECONDS = 60;

    public const TTL_SECONDS = 300;

    public const MAX_ATTEMPTS = 5;

    private const HOURLY_LIMIT = 5;

    private const DAILY_LIMIT = 10;

    private const IP_HOURLY_LIMIT = 10;

    private const IP_DAILY_LIMIT = 30;

    #[Inject]
    protected Redis $redis;

    #[Inject]
    protected SmsService $smsService;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[Inject]
    protected RequestInterface $request;

    /**
     * @throws HttpException 太频繁（429）、发送失败（422）
     */
    public function send(string $scene, string $mobile): void
    {
        $cooldownKey = "sms_cooldown:{$mobile}";
        if (! $this->redis->set($cooldownKey, '1', ['nx', 'ex' => self::COOLDOWN_SECONDS])) {
            $ttl = max(1, (int) $this->redis->ttl($cooldownKey));
            throw new HttpException(429, "验证码发送太频繁，请 {$ttl} 秒后再试");
        }
        try {
            $counters = $this->countUp($mobile, $this->clientIp());
        } catch (HttpException $e) {
            $this->redis->del($cooldownKey);
            throw $e;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        try {
            $this->smsService->sendCode($mobile, $code);
        } catch (Throwable $e) {
            $this->redis->del($cooldownKey);
            $this->countDown($counters);
            $this->loggerFactory->get('sms')->error('发送验证码失败', ['scene' => $scene, 'mobile' => '***' . substr($mobile, -4), 'error' => $e->getMessage()]);
            throw new HttpException(422, '验证码发送失败，请稍后再试或联系平台');
        }
        $this->redis->setex($this->codeKey($scene, $mobile), self::TTL_SECONDS, (string) json_encode(['hash' => $this->hash($code), 'attempts' => 0]));
    }

    /**
     * 校验通过后作废。
     *
     * @throws HttpException 过期、没发过或不正确（422）
     */
    public function verify(string $scene, string $mobile, string $code): void
    {
        $key = $this->codeKey($scene, $mobile);
        $stored = json_decode((string) $this->redis->get($key), true);
        if (! is_array($stored)) {
            throw new HttpException(422, '验证码已失效，请重新获取');
        }
        if (! hash_equals((string) $stored['hash'], $this->hash(trim($code)))) {
            $attempts = (int) $stored['attempts'] + 1;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->redis->del($key);
                throw new HttpException(422, '验证码错误次数太多，请重新获取');
            }
            $stored['attempts'] = $attempts;
            // KEEPTTL：只改次数，不延长有效期
            $this->redis->set($key, (string) json_encode($stored), ['keepttl']);
            throw new HttpException(422, '验证码不正确');
        }
        // 删成功才算通过：并发用同一个验证码只有一个能过
        if (! $this->redis->del($key)) {
            throw new HttpException(422, '验证码已失效，请重新获取');
        }
    }

    /**
     * 手机号、IP 各时段的发送次数加 1；有一项超了就全部撤回（这次不算）并报 429。
     *
     * @return list<string> 加过的计数 key
     */
    private function countUp(string $mobile, ?string $ip): array
    {
        $hour = date('YmdH');
        $day = date('Ymd');
        $limits = [
            ["sms_hourly:{$mobile}:{$hour}", 3600, self::HOURLY_LIMIT, '这个手机号获取验证码太频繁，请 1 小时后再试'],
            ["sms_daily:{$mobile}:{$day}", 86400, self::DAILY_LIMIT, '这个手机号今天获取验证码的次数太多，请明天再试'],
        ];
        if ($ip !== null) {
            $limits[] = ["sms_ip_hourly:{$ip}:{$hour}", 3600, self::IP_HOURLY_LIMIT, '当前网络获取验证码太频繁，请 1 小时后再试'];
            $limits[] = ["sms_ip_daily:{$ip}:{$day}", 86400, self::IP_DAILY_LIMIT, '当前网络今天获取验证码的次数太多，请明天再试'];
        }

        $counted = [];
        foreach ($limits as [$key, $ttl, $limit, $message]) {
            $count = (int) $this->redis->incr($key);
            $this->redis->expire($key, $ttl);
            $counted[] = $key;
            if ($count > $limit) {
                $this->countDown($counted);
                throw new HttpException(429, $message);
            }
        }

        return $counted;
    }

    /**
     * @param list<string> $keys
     */
    private function countDown(array $keys): void
    {
        foreach ($keys as $key) {
            $this->redis->decr($key);
        }
    }

    private function clientIp(): ?string
    {
        if (! Context::has(ServerRequestInterface::class)) {
            return null;
        }
        $ip = $this->clientIpResolver->resolve($this->request);
        if ($ip === null || IpAddress::inRange($ip, '127.0.0.0/8') || IpAddress::equals($ip, '::1')) {
            return null;
        }

        return $ip;
    }

    private function codeKey(string $scene, string $mobile): string
    {
        return "sms_code:{$scene}:{$mobile}";
    }

    private function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
