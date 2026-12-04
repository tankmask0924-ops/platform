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

use App\Model\Merchant;
use App\Service\AbstractService;
use App\Service\Storage\CloudStorageService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Hyperf\HttpMessage\Upload\UploadedFile;
use Hyperf\Redis\Redis;

/**
 * 商户后台上传图片（转账凭证、营业执照、身份证照片）：跟后台商品图片一样存到「系统设置 - 云存储」，
 * 公开读；对象放在 `前缀/merchants/{商户 id}/日期/随机串.扩展名`。
 *
 * 每个商户每小时最多传 HOURLY_LIMIT 张，防止拿平台的存储空间当图床。
 */
class UploadService extends AbstractService
{
    public const HOURLY_LIMIT = 60;

    #[Inject]
    protected CloudStorageService $cloudStorageService;

    #[Inject]
    protected Redis $redis;

    /**
     * @return array{url: string, key: string}
     */
    public function uploadImage(Merchant $merchant, mixed $file): array
    {
        if (! $file instanceof UploadedFile) {
            throw new HttpException(422, '请选择要上传的图片（字段名 file）');
        }
        if ($this->cloudStorageService->storedSetting() === null) {
            throw new HttpException(409, '图片上传暂未开放，请联系平台');
        }

        $key = 'merchant:upload:' . $merchant->id . ':' . date('YmdH');
        $count = (int) $this->redis->incr($key);
        if ($count === 1) {
            $this->redis->expire($key, 3600);
        }
        if ($count > self::HOURLY_LIMIT) {
            throw new HttpException(429, '上传太频繁，请稍后再试');
        }

        return $this->cloudStorageService->uploadImage($file, 'merchants/' . $merchant->id);
    }
}
