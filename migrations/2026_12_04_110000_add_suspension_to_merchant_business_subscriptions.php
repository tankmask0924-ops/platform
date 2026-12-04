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
 * 平台临时停用商户的某条业务线：status 多一个取值 suspended（已停用），恢复后回到 approved。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('merchant_business_subscriptions', function (Blueprint $table) {
            $table->string('suspend_reason', 255)->nullable()->after('reject_reason')->comment('停用原因（商户能看到）');
            $table->unsignedBigInteger('suspended_by')->nullable()->after('suspend_reason')->comment('停用操作人 admin_users.id');
            $table->dateTime('suspended_at')->nullable()->after('suspended_by')->comment('停用时间');
        });
    }

    public function down(): void
    {
        Schema::table('merchant_business_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['suspend_reason', 'suspended_by', 'suspended_at']);
        });
    }
};
