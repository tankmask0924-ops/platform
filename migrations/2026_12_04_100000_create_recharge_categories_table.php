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

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('recharge_categories', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 64)->comment('话费商品分类，如 话费快充、话费慢充、流量');
            $table->unsignedInteger('sort')->default(0)->comment('排序，数字小的在前');
            $table->string('status', 16)->default('active')->comment('active 启用 / disabled 停用（停用后新建商品时选不到）');
            $table->datetimes();

            $table->unique('name');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('category_id')->nullable()->after('brand_id')
                ->comment('话费专用：recharge_categories.id，新建话费商品必填；卡券的分类由品牌带出，这一列为空');
            $table->index('category_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['category_id']);
            $table->dropColumn('category_id');
        });
        Schema::dropIfExists('recharge_categories');
    }
};
