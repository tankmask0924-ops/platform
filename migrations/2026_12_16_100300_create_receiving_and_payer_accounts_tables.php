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
 * 收款配置：平台的收款账户（支付宝 / 对公）、分配给哪些商户；商户自己的付款账号（平台审核）。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('receiving_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('type', 16)->comment('alipay 支付宝 / bank 对公');
            $table->string('account_name', 64)->comment('户名 / 支付宝实名');
            $table->string('account_no', 64)->comment('银行账号 / 支付宝账号');
            $table->string('bank_name', 64)->nullable()->comment('开户行，对公必填');
            $table->string('status', 16)->default('active')->comment('active 启用 / disabled 停用');
            $table->string('remark', 255)->nullable();
            $table->datetimes();
        });

        Schema::create('merchant_receiving_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('receiving_account_id');
            $table->dateTime('created_at')->nullable();

            $table->unique(['merchant_id', 'receiving_account_id'], 'mra_merchant_account_unique');
            $table->index('receiving_account_id', 'mra_receiving_account_index');
        });

        Schema::create('merchant_payer_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('merchant_id');
            $table->string('type', 16)->comment('alipay 支付宝 / bank 对公');
            $table->string('account_name', 64)->comment('户名 / 支付宝实名');
            $table->string('account_no', 64)->comment('银行账号 / 支付宝账号');
            $table->string('bank_name', 64)->nullable()->comment('开户行，对公必填');
            $table->string('status', 16)->default('pending')->comment('pending 待审核 / approved 已通过 / rejected 已驳回；商户修改后回到待审核');
            $table->string('reject_reason', 255)->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->datetimes();
            $table->dateTime('deleted_at')->nullable()->comment('商户删除（软删除）');

            $table->index(['merchant_id', 'id']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_payer_accounts');
        Schema::dropIfExists('merchant_receiving_accounts');
        Schema::dropIfExists('receiving_accounts');
    }
};
