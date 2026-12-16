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
 * 登录日志：管理后台、商户后台的登录成功 / 失败，改密码，商户自助重置密钥、改 IP 白名单、绑定手机、开关登录短信验证。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('security_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('portal', 16)->comment('admin 管理后台 / merchant 商户后台');
            $table->string('event', 32)->comment('login_success、login_failed、login_sms_sent、change_password、reset_secret…');
            $table->unsignedBigInteger('user_id')->nullable()->comment('管理员 id 或商户 id，账号不存在时为空');
            $table->string('username', 128)->comment('登录时填的账号，原样记录');
            $table->unsignedBigInteger('merchant_id')->nullable()->comment('商户后台的事件记商户 id');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->json('detail')->nullable()->comment('补充信息，如登录失败原因 reason');
            $table->dateTime('created_at');

            $table->index('created_at');
            $table->index('ip');
            $table->index(['portal', 'username']);
            $table->index('merchant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_logs');
    }
};
