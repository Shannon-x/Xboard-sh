<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 收款码搬出数据库（docs/self-service-refund.md「收款码」）：
 *
 * - object_key：图在 S3 桶里的 key。有值时 data 为空，读图走 App\Services\Refund\RefundQrStorage。
 * - purged_at：图已按保留期删掉（refund:prune-qr）。行留着，后台能说「已删除」而不是「没上传」。
 * - data 改为可空：搬进桶的、已删除的都不再有 base64。
 *
 * 已有的图不在迁移里搬（要连桶、可能失败）：部署填好凭据后跑 `php artisan refund:qr-storage --migrate`。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_refund_qr', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_refund_qr', 'object_key')) {
                $table->string('object_key', 255)->nullable()->after('bytes')
                    ->comment('S3 对象 key；有值时图在桶里，data 为空');
            }
            if (!Schema::hasColumn('v2_refund_qr', 'purged_at')) {
                $table->integer('purged_at')->nullable()->after('created_at')
                    ->comment('图已按保留期删除的时间');
            }
        });
        Schema::table('v2_refund_qr', function (Blueprint $table) {
            $table->mediumText('data')->nullable()->comment('base64；图放在 S3 或已删除时为空')->change();
        });
    }

    public function down(): void
    {
        // data 改回 NOT NULL 前库里得没有空值；已经搬进桶的图要先搬回来，这里不做
        Schema::table('v2_refund_qr', function (Blueprint $table) {
            if (Schema::hasColumn('v2_refund_qr', 'purged_at')) {
                $table->dropColumn('purged_at');
            }
            if (Schema::hasColumn('v2_refund_qr', 'object_key')) {
                $table->dropColumn('object_key');
            }
        });
    }
};
