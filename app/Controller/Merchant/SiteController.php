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
use App\Service\Setting\SiteSettingService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;

/**
 * 商户后台读系统名称（登录页、注册页也要显示，不用登录）。
 */
#[Controller(prefix: '/merchant/site')]
class SiteController extends AbstractController
{
    #[Inject]
    protected SiteSettingService $siteSettingService;

    #[GetMapping(path: '')]
    public function show(): array
    {
        return ['site_name' => $this->siteSettingService->name()];
    }
}
