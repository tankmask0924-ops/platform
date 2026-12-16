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
use App\Service\Admin\ReceivingAccountAdminService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;
use Hyperf\HttpServer\Annotation\PutMapping;

/**
 * 商户管理 - 收款配置：平台收款账户的增改、启停、分配商户。查看用 recharge.view（审核充值时要对照），修改用 funding.config。
 * 按商户配置（商户列表的「收款配置」）走 /admin/merchants/{id}/receiving-accounts。
 */
#[Controller]
class ReceivingAccountController extends AbstractController
{
    #[Inject]
    protected ReceivingAccountAdminService $service;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('recharge.view')]
    #[GetMapping(path: '/admin/receiving-accounts')]
    public function index(): array
    {
        return $this->service->list();
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PostMapping(path: '/admin/receiving-accounts')]
    public function create(): array
    {
        return $this->service->create($this->admin(), $this->request->all(), $this->ip());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PutMapping(path: '/admin/receiving-accounts/{id:\d+}')]
    public function update(int $id): array
    {
        return $this->service->update($this->admin(), $id, $this->request->all(), $this->ip());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PostMapping(path: '/admin/receiving-accounts/{id:\d+}/status')]
    public function changeStatus(int $id): array
    {
        return $this->service->changeStatus($this->admin(), $id, $this->request->input('status'), $this->ip());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PutMapping(path: '/admin/receiving-accounts/{id:\d+}/merchants')]
    public function assignMerchants(int $id): array
    {
        return $this->service->assignMerchants($this->admin(), $id, $this->request->input('merchant_ids'), $this->ip());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[GetMapping(path: '/admin/merchants/{id:\d+}/receiving-accounts')]
    public function forMerchant(int $id): array
    {
        return $this->service->forMerchant($id);
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('funding.config')]
    #[PutMapping(path: '/admin/merchants/{id:\d+}/receiving-accounts')]
    public function assignToMerchant(int $id): array
    {
        return $this->service->assignToMerchant($this->admin(), $id, $this->request->input('receiving_account_ids'), $this->ip());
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
