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
use Hyperf\Database\Migrations\Migration;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\Schema;

/*
 * 支付宝转账加款：平台的支付宝收款账户（开放平台应用 + 固定收款码），商户扫码转账后提交支付宝订单号，
 * 按订单号查账务明细对上就入账（merchant_online_payments）。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('alipay_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 64)->comment('账户名称，后台区分用');
            $table->string('app_id', 32)->comment('开放平台应用 AppID');
            $table->text('private_key')->comment('应用私钥（加密存储）');
            $table->text('alipay_public_key')->comment('支付宝公钥');
            $table->string('account', 64)->comment('收款支付宝账号');
            $table->string('account_name', 64)->comment('收款人姓名');
            $table->string('qr_code', 512)->nullable()->comment('固定收款码图片地址（云存储）');
            $table->decimal('min_amount', 10, 2)->comment('单笔最低金额');
            $table->decimal('max_amount', 10, 2)->comment('单笔最高金额');
            $table->string('status', 16)->default('active')->comment('active / disabled');
            $table->string('remark', 255)->nullable();
            $table->datetimes();
        });

        Schema::create('merchant_online_payments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('order_no', 32)->unique()->comment('支付单号 AT + 年月日时分秒 + 6 位随机数');
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('alipay_account_id')->comment('收款的支付宝账户');
            $table->string('alipay_order_no', 64)->unique()->comment('商户填的支付宝订单号，一个订单号只能提交一次');
            $table->decimal('amount', 10, 2)->comment('商户填的转账金额');
            $table->decimal('pay_amount', 10, 2)->comment('入账金额：自动到账等于 amount，后台按流水确认时是流水金额');
            $table->string('receive_account', 64)->comment('收款支付宝账号（快照）');
            $table->string('receive_name', 64)->comment('收款人姓名（快照）');
            $table->string('status', 16)->default('pending')->comment('pending 未到账 / paid 已到账 / cancelled 已取消');
            $table->dateTime('checked_at')->nullable()->comment('最近一次查询支付宝的时间');
            $table->string('check_message', 255)->nullable()->comment('最近一次查询的结果，没到账时告诉商户原因');
            $table->dateTime('paid_at')->nullable();
            $table->string('confirm_type', 16)->nullable()->comment('auto 自动到账 / manual 后台确认');
            $table->string('account_log_id', 64)->nullable()->unique()->comment('入账的支付宝账务流水号，一条流水只能入一单');
            $table->string('payer_account', 128)->nullable()->comment('付款方支付宝账户');
            $table->string('trans_memo', 255)->nullable()->comment('支付宝账务备注');
            $table->dateTime('trans_at')->nullable()->comment('支付宝入账时间');
            $table->string('remark', 255)->nullable()->comment('后台确认入账的备注');
            $table->unsignedBigInteger('confirmed_by')->nullable()->comment('后台确认入账的管理员');
            $table->datetimes();

            $table->index(['merchant_id', 'id']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_online_payments');
        Schema::dropIfExists('alipay_accounts');
    }
};
