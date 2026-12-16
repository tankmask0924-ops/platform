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
use App\Service\Merchant\PayerAccountService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\DeleteMapping;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\PostMapping;
use Hyperf\HttpServer\Annotation\PutMapping;

/**
 * 商户后台：付款账号的增删改查，和平台分配给自己的收款账户。
 */
#[Controller]
#[Middleware(MerchantAuthMiddleware::class)]
class FundingAccountController extends AbstractController
{
    #[Inject]
    protected PayerAccountService $service;

    #[GetMapping(path: '/merchant/payer-accounts')]
    public function index(): array
    {
        return $this->service->list($this->merchant());
    }

    #[PostMapping(path: '/merchant/payer-accounts')]
    public function create(): array
    {
        return $this->service->create($this->merchant(), $this->request->all());
    }

    #[PutMapping(path: '/merchant/payer-accounts/{id:\d+}')]
    public function update(int $id): array
    {
        return $this->service->update($this->merchant(), $id, $this->request->all());
    }

    #[DeleteMapping(path: '/merchant/payer-accounts/{id:\d+}')]
    public function delete(int $id): array
    {
        $this->service->delete($this->merchant(), $id);

        return ['success' => true];
    }

    #[GetMapping(path: '/merchant/receiving-accounts')]
    public function receivingAccounts(): array
    {
        return $this->service->receivingAccounts($this->merchant());
    }

    private function merchant(): Merchant
    {
        return $this->request->getAttribute('merchant');
    }
}
