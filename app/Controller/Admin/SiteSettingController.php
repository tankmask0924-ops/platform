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
use App\Service\Admin\SiteSettingAdminService;
use App\Service\Setting\SiteSettingService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PutMapping;

/**
 * 系统设置 - 系统名称。登录页也要显示名称，所以 GET /admin/site 不用登录；修改沿用系统参数的权限。
 */
#[Controller]
class SiteSettingController extends AbstractController
{
    #[Inject]
    protected SiteSettingAdminService $siteSettingAdminService;

    #[Inject]
    protected SiteSettingService $siteSettingService;

    #[Inject]
    protected ClientIpResolver $clientIpResolver;

    #[GetMapping(path: '/admin/site')]
    public function publicInfo(): array
    {
        return ['site_name' => $this->siteSettingService->name()];
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('setting.view')]
    #[GetMapping(path: '/admin/site-settings')]
    public function show(): array
    {
        return $this->siteSettingAdminService->show();
    }

    #[Middleware(AdminAuthMiddleware::class)]
    #[Middleware(AdminPermissionMiddleware::class)]
    #[RequiresPermission('setting.manage')]
    #[PutMapping(path: '/admin/site-settings')]
    public function update(): array
    {
        /** @var AdminUser $admin */
        $admin = $this->request->getAttribute('admin');

        return $this->siteSettingAdminService->update($admin, $this->request->input('site_name'), $this->clientIpResolver->resolve($this->request));
    }
}
