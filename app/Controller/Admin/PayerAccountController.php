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
use App\Service\Admin\PayerAccountAdminService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;

/**
 * 商户管理 - 充值审核 - 付款账号审核，权限跟充值审核一样：查看 recharge.view，审核 recharge.manage。
 */
#[Controller(prefix: '/admin/payer-accounts')]
class PayerAccountController extends AbstractController
{
    #[Inject]
    protected PayerAccountAdminService $service;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('recharge.view')]
    #[GetMapping(path: '')]
    public function index(): array
    {
        return $this->service->list($this->request->all());
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('recharge.manage')]
    #[PostMapping(path: '{id:\d+}/approve')]
    public function approve(int $id): array
    {
        $this->service->approve($this->admin(), $id, $this->request->input('updated_at'), $this->ip());

        return ['success' => true];
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('recharge.manage')]
    #[PostMapping(path: '{id:\d+}/reject')]
    public function reject(int $id): array
    {
        $this->service->reject($this->admin(), $id, $this->request->input('updated_at'), $this->request->input('reason'), $this->ip());

        return ['success' => true];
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
