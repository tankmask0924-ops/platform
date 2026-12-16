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
use App\Service\Merchant\OnlinePaymentService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;

/**
 * 商户后台 - 充值 - 支付宝转账加款。
 */
#[Controller(prefix: '/merchant/online-payments')]
#[Middleware(MerchantAuthMiddleware::class)]
class OnlinePaymentController extends AbstractController
{
    #[Inject]
    protected OnlinePaymentService $service;

    #[GetMapping(path: 'options')]
    public function options(): array
    {
        return $this->service->options($this->merchant());
    }

    #[GetMapping(path: '')]
    public function index(): array
    {
        return $this->service->list($this->merchant(), $this->request->all());
    }

    #[PostMapping(path: '')]
    public function create(): array
    {
        return $this->service->create($this->merchant(), $this->request->all());
    }

    #[PostMapping(path: '{id:\d+}/check')]
    public function check(int $id): array
    {
        return $this->service->check($this->merchant(), $id);
    }

    #[PostMapping(path: '{id:\d+}/cancel')]
    public function cancel(int $id): array
    {
        return $this->service->cancel($this->merchant(), $id);
    }

    private function merchant(): Merchant
    {
        return $this->request->getAttribute('merchant');
    }
}
