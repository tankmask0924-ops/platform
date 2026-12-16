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
use App\Service\Admin\SmsSettingAdminService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;
use Hyperf\HttpServer\Annotation\PutMapping;

/**
 * 系统设置 - 短信配置，权限沿用系统参数的 setting.view / setting.manage。
 */
#[Controller(prefix: '/admin/sms-settings')]
class SmsSettingController extends AbstractController
{
    #[Inject]
    protected SmsSettingAdminService $smsSettingAdminService;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('setting.view')]
    #[GetMapping(path: '')]
    public function show(): array
    {
        return $this->smsSettingAdminService->show();
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('setting.manage')]
    #[PutMapping(path: '')]
    public function update(): array
    {
        /** @var AdminUser $admin */
        $admin = $this->request->getAttribute('admin');

        return $this->smsSettingAdminService->update($admin, $this->request->all(), $this->clientIpResolver->resolve($this->request));
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('setting.manage')]
    #[PostMapping(path: 'test')]
    public function test(): array
    {
        return $this->smsSettingAdminService->test($this->request->input('mobile'));
    }
}
