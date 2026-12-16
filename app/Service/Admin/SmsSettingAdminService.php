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

namespace App\Service\Admin;

use App\Crypto\Encryptor;
use App\Dao\AdminOperationLogDao;
use App\Dao\SystemSettingDao;
use App\Model\AdminUser;
use App\Notify\Sms\Mobile;
use App\Service\AbstractService;
use App\Service\Sms\SmsService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Throwable;

/**
 * 系统设置 - 短信配置：阿里云短信 AccessKey、签名、验证码模板（模板变量 ${code}）、是否启用。
 * AccessKey Secret 加密存储、不回显，保存时留空表示不改。保存记操作日志（不含密钥）。
 *
 * 启用后：管理后台登录要短信验证码（管理员要先设置手机号），商户可以开登录短信验证，商户重置 AppSecret 要短信验证码。
 */
class SmsSettingAdminService extends AbstractService
{
    private const MODULE = 'system';

    #[Inject]
    protected SmsService $smsService;

    #[Inject]
    protected SystemSettingDao $systemSettingDao;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    #[Inject]
    protected Encryptor $encryptor;

    /**
     * @return array{enabled: bool, access_key_id: string, access_key_secret_set: bool, sign_name: string, code_template: string, available: bool}
     */
    public function show(): array
    {
        $stored = $this->smsService->stored() ?? [];

        return [
            'enabled' => ($stored['enabled'] ?? false) === true,
            'access_key_id' => (string) ($stored['access_key_id'] ?? ''),
            'access_key_secret_set' => ($stored['access_key_secret'] ?? '') !== '',
            'sign_name' => (string) ($stored['sign_name'] ?? ''),
            'code_template' => (string) ($stored['code_template'] ?? ''),
            'available' => $this->smsService->available(),
        ];
    }

    /**
     * @param array<string, mixed> $data enabled / access_key_id / access_key_secret（留空不改）/ sign_name / code_template
     * @return array<string, mixed> 同 show()
     */
    public function update(AdminUser $operator, array $data, ?string $ip): array
    {
        $before = $this->show();
        $stored = $this->smsService->stored() ?? [];
        $secret = is_string($data['access_key_secret'] ?? null) ? trim($data['access_key_secret']) : '';
        if ($secret === '' && ($stored['access_key_secret'] ?? '') === '') {
            throw new HttpException(422, '请填写 AccessKey Secret');
        }
        $accessKeyId = $this->text($data['access_key_id'] ?? null);
        if (preg_match('/^[A-Za-z0-9]{8,128}$/', $accessKeyId) !== 1) {
            throw new HttpException(422, 'AccessKey ID 格式不对');
        }
        $signName = $this->text($data['sign_name'] ?? null);
        if ($signName === '' || mb_strlen($signName) > 32) {
            throw new HttpException(422, '请填写短信签名（最多 32 个字）');
        }
        $template = $this->text($data['code_template'] ?? null);
        if (preg_match('/^SMS_\d+$/', $template) !== 1) {
            throw new HttpException(422, '验证码模板格式不对，如 SMS_123456789');
        }

        $value = [
            'enabled' => filter_var($data['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'access_key_id' => $accessKeyId,
            'access_key_secret' => $secret !== '' ? $this->encryptor->encrypt($secret) : (string) $stored['access_key_secret'],
            'sign_name' => $signName,
            'code_template' => $template,
        ];

        Db::transaction(function () use ($operator, $value, $before, $secret, $ip) {
            $attrs = ['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'description' => '短信配置', 'updated_by' => $operator->id];
            $row = $this->systemSettingDao->findByKey(SmsService::SETTING_KEY);
            $row ? $row->fill($attrs)->save() : $this->systemSettingDao->create(['key' => SmsService::SETTING_KEY] + $attrs);

            $after = $value;
            unset($after['access_key_secret']);
            $this->operationLogDao->record($operator->id, self::MODULE, 'update_sms_setting', 'system_setting', null, $before, $after + ['access_key_secret_changed' => $secret !== ''], $ip);
        });

        return $this->show();
    }

    /**
     * 用已保存的配置给指定手机号发一条验证码短信（随机码，不能用来登录）。启没启用都能测。
     *
     * @return array{success: bool, message: string}
     */
    public function test(mixed $mobile): array
    {
        $mobile = Mobile::normalize($mobile) ?? throw new HttpException(422, '请填写正确的手机号');
        if ($this->smsService->config() === null) {
            return ['success' => false, 'message' => '还没有保存完整的短信配置'];
        }
        try {
            $this->smsService->sendCode($mobile, str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT));
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return ['success' => true, 'message' => '已发送，请查看手机是否收到'];
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
