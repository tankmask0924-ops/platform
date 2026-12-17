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

namespace App\Crontab;

use App\Service\Merchant\ConsumptionService;
use Hyperf\Crontab\Annotation\Crontab;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Logger\LoggerFactory;
use Throwable;

/**
 * 每天凌晨把商户前一天及之前的消费结转进 merchants.consumed_total（见 ConsumptionService）。
 * 没跑也不影响显示准确，只是商户列表查实时数的范围大一些。
 */
#[Crontab(rule: '10 3 * * *', name: 'MerchantConsumptionSettle', memo: '商户累计消费结转', onOneServer: true, singleton: true, mutexExpires: 3600)]
class MerchantConsumptionCrontab
{
    #[Inject]
    protected ConsumptionService $consumptionService;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    public function __invoke(): void
    {
        try {
            $settled = $this->consumptionService->settle();
            $this->loggerFactory->get('merchant')->info('merchant consumption settled', ['merchants' => $settled]);
        } catch (Throwable $e) {
            $this->loggerFactory->get('merchant')->error('merchant consumption settle failed', ['error' => $e->getMessage()]);
        }
    }
}
