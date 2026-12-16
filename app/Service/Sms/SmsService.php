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

use App\Crypto\Encryptor;
use App\Dao\SystemSettingDao;
use App\Notify\Sms\AliyunSmsSender;
use App\Notify\Sms\LogSmsSender;
use App\Service\AbstractService;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Guzzle\ClientFactory;
use Hyperf\Logger\LoggerFactory;
use RuntimeException;
use Throwable;

/**
 * 发短信验证码（阿里云短信），参数在管理后台「系统设置 - 短信配置」里填，存 system_settings 的 sms.aliyun，
 * AccessKey Secret 加密存储。
 *
 * 启用了并且参数齐全时 available() 为 true，这时：管理后台登录要短信验证码，商户能绑定手机、开登录短信验证，
 * 重置 AppSecret 要短信验证码。没启用时都不要求，避免短信出问题时所有人都登不上。
 *
 * 找回密码不看 available()：配置了就发；没配置时非生产环境把验证码写进 sms 日志（方便本地调试），生产环境发不出去。
 */
class SmsService extends AbstractService
{
    public const SETTING_KEY = 'sms.aliyun';

    #[Inject]
    protected SystemSettingDao $systemSettingDao;

    #[Inject]
    protected Encryptor $encryptor;

    #[Inject]
    protected ClientFactory $clientFactory;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    #[Inject]
    protected ConfigInterface $config;

    /**
     * 存着的原始配置（access_key_secret 是密文），没配过返回 null。
     *
     * @return null|array<string, mixed>
     */
    public function stored(): ?array
    {
        $value = $this->systemSettingDao->getValue(self::SETTING_KEY);

        return is_array($value) ? $value : null;
    }

    /**
     * 参数齐全时返回解密后的配置（不管启没启用），否则 null。
     *
     * @return null|array{enabled: bool, access_key_id: string, access_key_secret: string, sign_name: string, code_template: string}
     */
    public function config(): ?array
    {
        $stored = $this->stored();
        if ($stored === null) {
            return null;
        }
        foreach (['access_key_id', 'access_key_secret', 'sign_name', 'code_template'] as $field) {
            if (! is_string($stored[$field] ?? null) || $stored[$field] === '') {
                return null;
            }
        }
        try {
            $secret = $this->encryptor->decrypt($stored['access_key_secret']);
        } catch (Throwable) {
            return null;
        }

        return [
            'enabled' => ($stored['enabled'] ?? false) === true,
            'access_key_id' => $stored['access_key_id'],
            'access_key_secret' => $secret,
            'sign_name' => $stored['sign_name'],
            'code_template' => $stored['code_template'],
        ];
    }

    public function available(): bool
    {
        return ($this->config()['enabled'] ?? false) === true;
    }

    /**
     * 发验证码，失败抛 RuntimeException（具体原因由 AliyunSmsSender 记在 sms 日志里）。
     * 没配置时：非生产环境只写日志、算发送成功；生产环境抛异常。
     */
    public function sendCode(string $mobile, string $code): void
    {
        $config = $this->config();
        $sender = $config === null
            ? new LogSmsSender($this->config, $this->loggerFactory)
            : new AliyunSmsSender($config['access_key_id'], $config['access_key_secret'], $config['sign_name'], $config['code_template'], $this->clientFactory, $this->loggerFactory);

        if (! $sender->sendVerificationCode($mobile, $code)) {
            throw new RuntimeException($config === null ? '短信服务没有配置' : '短信发送失败，详见 sms 日志');
        }
    }
}
