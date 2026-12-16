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
use App\Service\Admin\OnlinePaymentAdminService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;

/**
 * 充值审核 - 支付宝转账：查看 recharge.view；查找到账记录、确认入账 recharge.manage。
 */
#[Controller(prefix: '/admin/online-payments')]
class OnlinePaymentController extends AbstractController
{
    #[Inject]
    protected OnlinePaymentAdminService $service;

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
    #[GetMapping(path: '{id:\d+}/candidates')]
    public function candidates(int $id): array
    {
        return $this->service->candidates($id);
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('recharge.manage')]
    #[PostMapping(path: '{id:\d+}/confirm')]
    public function confirm(int $id): array
    {
        /** @var AdminUser $admin */
        $admin = $this->request->getAttribute('admin');

        return $this->service->confirm($admin, $id, $this->request->input('account_log_id'), $this->request->input('remark'), $this->clientIpResolver->resolve($this->request));
    }
}
