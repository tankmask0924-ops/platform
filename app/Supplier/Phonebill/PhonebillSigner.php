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

namespace App\Supplier\Phonebill;

/**
 * phoneBill 商户接口签名（docs/suppliers/phonebill.md，上游文档 2.2）：去掉 sign 和值为空（null / ''）的参数，
 * 按参数名 ASCII 升序拼 `k1=v1&k2=v2`（值不做 URL 编码），用 AppSecret 做 HMAC-SHA256，小写十六进制。
 * 请求签名和结果通知验签是同一套，数字按原样转成字符串。
 */
class PhonebillSigner
{
    /**
     * @param array<string, mixed> $params 只能是标量或 null（上游规定参数值不能是对象或数组）
     */
    public function sign(array $params, string $secret): string
    {
        unset($params['sign']);
        $params = array_filter($params, static fn ($value) => $value !== null && $value !== '');
        ksort($params, SORT_STRING);

        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key . '=' . (is_bool($value) ? ($value ? '1' : '0') : (string) $value);
        }

        return hash_hmac('sha256', implode('&', $pairs), $secret);
    }

    /**
     * 校验结果通知的签名。值里出现数组或对象直接判不通过（上游不会这么发，出现就是被篡改或不是它发的）。
     *
     * @param array<string, mixed> $params
     */
    public function verify(array $params, string $secret): bool
    {
        $given = $params['sign'] ?? null;
        if (! is_string($given) || $given === '' || $secret === '') {
            return false;
        }
        foreach ($params as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return false;
            }
        }

        return hash_equals($this->sign($params, $secret), strtolower($given));
    }
}
