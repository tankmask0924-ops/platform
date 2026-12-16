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
 * 充值申请记下付款账号、收款账户的快照和打款时间、备注；账号之后被修改、删除、停用都不影响这笔申请。
 * 之前提交的申请没有这些信息，都允许为空。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('merchant_recharge_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('payer_account_id')->nullable()->after('transfer_no');
            $table->string('payer_type', 16)->nullable()->after('payer_account_id');
            $table->string('payer_account_name', 64)->nullable()->after('payer_type');
            $table->string('payer_account_no', 64)->nullable()->after('payer_account_name');
            $table->string('payer_bank_name', 64)->nullable()->after('payer_account_no');
            $table->unsignedBigInteger('receiving_account_id')->nullable()->after('payer_bank_name');
            $table->string('receiving_type', 16)->nullable()->after('receiving_account_id');
            $table->string('receiving_account_name', 64)->nullable()->after('receiving_type');
            $table->string('receiving_account_no', 64)->nullable()->after('receiving_account_name');
            $table->string('receiving_bank_name', 64)->nullable()->after('receiving_account_no');
            $table->dateTime('paid_at')->nullable()->after('receiving_bank_name')->comment('打款时间');
            $table->string('remark', 255)->nullable()->after('paid_at')->comment('打款备注');
        });
    }

    public function down(): void
    {
        Schema::table('merchant_recharge_requests', function (Blueprint $table) {
            $table->dropColumn([
                'payer_account_id', 'payer_type', 'payer_account_name', 'payer_account_no', 'payer_bank_name',
                'receiving_account_id', 'receiving_type', 'receiving_account_name', 'receiving_account_no', 'receiving_bank_name',
                'paid_at', 'remark',
            ]);
        });
    }
};
