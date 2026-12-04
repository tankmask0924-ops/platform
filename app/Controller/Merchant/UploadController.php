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

namespace App\Controller\Merchant;

use App\Controller\AbstractController;
use App\Middleware\MerchantAuthMiddleware;
use App\Model\Merchant;
use App\Service\Merchant\UploadService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;

/**
 * 商户后台上传图片（multipart 字段名 `file`），返回公开地址，再把地址填进转账凭证、证件照片字段。
 * 待审核、被驳回的商户也能传（补证件照片要用），MerchantAuthMiddleware 只拦禁用。
 */
#[Controller(prefix: '/merchant/uploads')]
class UploadController extends AbstractController
{
    #[Inject]
    protected UploadService $uploadService;

    #[Middleware(MerchantAuthMiddleware::class)]
    #[PostMapping(path: 'image')]
    public function image(): array
    {
        /** @var Merchant $merchant */
        $merchant = $this->request->getAttribute('merchant');

        return $this->uploadService->uploadImage($merchant, $this->request->file('file'));
    }
}
