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
use App\Service\Merchant\AuthService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;
use Hyperf\HttpServer\Annotation\PutMapping;

/**
 * 商户后台「账户安全」：绑定 / 修改手机、开关登录短信验证。都要登录密码，绑定还要新手机号的验证码。
 * 平台没启用短信时不能绑定，也不能开登录短信验证。
 */
#[Controller(prefix: '/merchant/account')]
#[Middleware(MerchantAuthMiddleware::class)]
class AccountSecurityController extends AbstractController
{
    #[Inject]
    protected AuthService $authService;

    #[PostMapping(path: 'mobile/code')]
    public function sendBindCode(): array
    {
        $this->authService->sendBindCode($this->currentMerchant(), $this->request->input('mobile'));

        return ['success' => true];
    }

    #[PutMapping(path: 'mobile')]
    public function bindMobile(): array
    {
        return $this->authService->bindMobile(
            $this->currentMerchant(),
            (string) $this->request->input('password', ''),
            $this->request->input('mobile'),
            (string) $this->request->input('code', ''),
        );
    }

    #[PutMapping(path: 'sms-login')]
    public function setSmsLogin(): array
    {
        return $this->authService->setSmsLogin(
            $this->currentMerchant(),
            $this->request->input('enabled'),
            (string) $this->request->input('password', ''),
        );
    }

    private function currentMerchant(): Merchant
    {
        return $this->request->getAttribute('merchant');
    }
}
