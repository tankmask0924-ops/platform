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
use Hyperf\DbConnection\Db;
use Hyperf\Redis\Redis;

/*
 * 商户：授信额度、登录短信验证开关、支付宝转账加款账户、软删除。
 *
 * 软删除后手机号、邮箱要能重新注册：原来的唯一索引换成 (phone, alive) / (email, alive)，
 * alive 是生成列，未删除时为 1、删除后为 NULL（MySQL 唯一索引里 NULL 互不冲突）。
 *
 * 商户接了 model-cache（整行序列化），缓存里的旧行没有新加的列，迁移完清掉商户的缓存。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('merchants', function (Blueprint $table) {
            $table->decimal('credit_limit', 10, 2)->default(0)->after('frozen_balance')->comment('授信额度，可用余额最低可以到负的授信额度');
            $table->boolean('sms_login_enabled')->default(false)->after('password')->comment('登录要不要短信验证码（商户自己开关）');
            $table->unsignedBigInteger('alipay_account_id')->nullable()->after('ip_whitelist')->comment('支付宝转账加款用的收款账户，空表示不能用');
            $table->dateTime('deleted_at')->nullable();
        });

        Db::statement('ALTER TABLE merchants ADD COLUMN alive TINYINT GENERATED ALWAYS AS (IF(deleted_at IS NULL, 1, NULL)) VIRTUAL');

        Schema::table('merchants', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->dropUnique(['email']);
            $table->unique(['phone', 'alive']);
            $table->unique(['email', 'alive']);
        });

        $this->flushMerchantCache();
    }

    public function down(): void
    {
        Schema::table('merchants', function (Blueprint $table) {
            $table->dropUnique(['phone', 'alive']);
            $table->dropUnique(['email', 'alive']);
        });
        Schema::table('merchants', function (Blueprint $table) {
            $table->dropColumn(['alive', 'credit_limit', 'sms_login_enabled', 'alipay_account_id', 'deleted_at']);
            $table->unique('phone');
            $table->unique('email');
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
