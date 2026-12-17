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
use Hyperf\Context\ApplicationContext;
use Hyperf\Database\Migrations\Migration;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\Schema;
use Hyperf\Redis\Redis;

/*
 * - orders：商户申请撤单（话费）的状态。撤单中时供应商明确失败就直接失败退款，不再换下一家。
 * - merchants：累计消费的结转值，每天结转一次，商户列表显示时再加上结转之后的实时数。
 * - 订单列表按手机号查：order_recharges.recharge_account、order_movies.mobile 加索引。
 *
 * 商户接了 model-cache（整行序列化），缓存里的旧行没有新加的列，迁移完清掉商户的缓存。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('cancel_status', 16)->nullable()->after('fail_reason')
                ->comment('商户申请撤单：cancelling 撤单中 / rejected 撤单被拒绝 / cancelled 已撤单（订单失败）');
            $table->dateTime('cancel_requested_at')->nullable()->after('cancel_status')->comment('最近一次申请撤单的时间');
            $table->string('cancel_message', 255)->nullable()->after('cancel_requested_at')->comment('撤单被拒绝的原因（供应商给的）');
        });

        Schema::table('merchants', function (Blueprint $table) {
            $table->decimal('consumed_total', 14, 2)->default(0)->after('credit_limit')->comment('consumed_until 之前的累计消费（实扣减去退款）');
            $table->date('consumed_until')->nullable()->after('consumed_total')->comment('累计消费结转到哪天之前（不含这天）');
        });

        Schema::table('order_recharges', function (Blueprint $table) {
            $table->index('recharge_account');
        });
        Schema::table('order_movies', function (Blueprint $table) {
            $table->index('mobile');
        });

        $this->flushMerchantCache();
    }

    public function down(): void
    {
        Schema::table('order_movies', function (Blueprint $table) {
            $table->dropIndex(['mobile']);
        });
        Schema::table('order_recharges', function (Blueprint $table) {
            $table->dropIndex(['recharge_account']);
        });
        Schema::table('merchants', function (Blueprint $table) {
            $table->dropColumn(['consumed_total', 'consumed_until']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['cancel_status', 'cancel_requested_at', 'cancel_message']);
        });

        $this->flushMerchantCache();
    }

    private function flushMerchantCache(): void
    {
        $redis = ApplicationContext::getContainer()->get(Redis::class);
        $cursor = null;
        do {
            $keys = $redis->scan($cursor, 'mc:*:m:merchants:*', 500);
            if (is_array($keys) && $keys !== []) {
                $redis->del(...$keys);
            }
        } while ($cursor > 0);
    }
};
