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

namespace App\Notify\Sms;

/**
 * 大陆手机号：校验、打码。
 */
final class Mobile
{
    /**
     * 去掉首尾空白后是 11 位、1 开头的手机号就返回，否则 null。
     */
    public static function normalize(mixed $value): ?string
    {
        $mobile = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return preg_match('/^1\d{10}$/', $mobile) === 1 ? $mobile : null;
    }

    /**
     * 138****1234；不是 11 位的原样返回。
     */
    public static function mask(string $mobile): string
    {
        return strlen($mobile) === 11 ? substr($mobile, 0, 3) . '****' . substr($mobile, -4) : $mobile;
    }
}
