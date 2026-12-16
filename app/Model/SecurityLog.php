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

namespace App\Model;

use Carbon\Carbon;

/**
 * 登录日志（security_logs）：两端的登录成功 / 失败、改密码，商户自助重置密钥、改 IP 白名单、绑定手机、开关登录短信验证。
 * 只写不改，由 App\Service\Security\SecurityLogService 写入。
 *
 * @property int $id
 * @property string $portal
 * @property string $event
 * @property null|int $user_id
 * @property string $username
 * @property null|int $merchant_id
 * @property null|string $ip
 * @property null|string $user_agent
 * @property null|array $detail
 * @property Carbon $created_at
 */
class SecurityLog extends Model
{
    public const PORTAL_ADMIN = 'admin';

    public const PORTAL_MERCHANT = 'merchant';

    public const EVENT_LOGIN_SUCCESS = 'login_success';

    public const EVENT_LOGIN_FAILED = 'login_failed';

    /** 账号密码对了，已发登录验证码 */
    public const EVENT_LOGIN_SMS_SENT = 'login_sms_sent';

    public const EVENT_CHANGE_PASSWORD = 'change_password';

    /** 找回密码（短信验证码） */
    public const EVENT_RESET_PASSWORD = 'reset_password';

    public const EVENT_RESET_SECRET = 'reset_secret';

    public const EVENT_UPDATE_IP_WHITELIST = 'update_ip_whitelist';

    public const EVENT_BIND_MOBILE = 'bind_mobile';

    public const EVENT_SET_SMS_LOGIN = 'set_sms_login';

    public const REASON_UNKNOWN_USER = 'unknown_user';

    public const REASON_WRONG_PASSWORD = 'wrong_password';

    public const REASON_DISABLED = 'disabled';

    public const REASON_SMS_CODE = 'sms_code';

    /** 平台启用了短信，管理员却没设置手机号 */
    public const REASON_NO_MOBILE = 'no_mobile';

    public bool $timestamps = false;

    protected ?string $table = 'security_logs';

    protected array $fillable = [
        'portal',
        'event',
        'user_id',
        'username',
        'merchant_id',
        'ip',
        'user_agent',
        'detail',
        'created_at',
    ];

    protected array $casts = [
        'user_id' => 'integer',
        'merchant_id' => 'integer',
        'detail' => 'array',
    ];

    protected array $dates = [
        'created_at',
    ];
}
