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

namespace App\Controller\Admin;

use App\Annotation\RequiresPermission;
use App\Controller\AbstractController;
use App\Middleware\AdminAuthMiddleware;
use App\Middleware\AdminPermissionMiddleware;
use App\Model\AdminUser;
use App\Network\ClientIpResolver;
use App\Service\Admin\AlipayAccountAdminService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;
use Hyperf\HttpServer\Annotation\PutMapping;

/**
 * 收款配置 - 支付宝转账加款账户。查看用 recharge.view，修改、测试连接、给商户指定账户用 funding.config。
 * 收款码图片用管理后台通用的图片上传（/admin/uploads/image）拿到地址后作为 qr_code 传进来。
 */
#[Controller]
class AlipayAccountController extends AbstractController
{
    #[Inject]
    protected AlipayAccountAdminService $service;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('recharge.view')]
    #[GetMapping(path: '/admin/alipay-accounts')]
    public function index(): array
    {
        return $this->service->list();
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PostMapping(path: '/admin/alipay-accounts')]
    public function create(): array
    {
        return $this->service->create($this->admin(), $this->request->all(), $this->ip());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PutMapping(path: '/admin/alipay-accounts/{id:\d+}')]
    public function update(int $id): array
    {
        return $this->service->update($this->admin(), $id, $this->request->all(), $this->ip());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PostMapping(path: '/admin/alipay-accounts/{id:\d+}/status')]
    public function changeStatus(int $id): array
    {
        return $this->service->changeStatus($this->admin(), $id, $this->request->input('status'), $this->ip());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PostMapping(path: '/admin/alipay-accounts/{id:\d+}/test')]
    public function test(int $id): array
    {
        return $this->service->test($id);
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[GetMapping(path: '/admin/merchants/{id:\d+}/alipay-account')]
    public function forMerchant(int $id): array
    {
        return $this->service->forMerchant($id);
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PutMapping(path: '/admin/merchants/{id:\d+}/alipay-account')]
    public function bindMerchant(int $id): array
    {
        return $this->service->bindMerchant($this->admin(), $id, $this->request->input('alipay_account_id'), $this->ip());
    }

    private function admin(): AdminUser
    {
        return $this->request->getAttribute('admin');
    }

    private function ip(): ?string
    {
        return $this->clientIpResolver->resolve($this->request);
    }
}
