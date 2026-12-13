<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 单张订单的自助退款延期（docs/self-service-refund.md「给单张订单延期」）：
 *
 * refund_extended_until：管理员给这张订单放宽的申请截止时间（unix 秒）。为空就是没延期，
 * 截止时间照常是「付款时间 + 全局时间窗」；有值时取两者里更晚的那个（RefundEligibility::deadlineFor）。
 * 用 `php artisan refund:extend <订单号> --hours=N` 设置，`--clear` 清掉。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_order', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_order', 'refund_extended_until')) {
                $table->integer('refund_extended_until')->nullable()->after('paid_at')
                    ->comment('管理员放宽的自助退款申请截止时间；为空按付款时间 + 时间窗');
            }
        });
    }

    public function down(): void
    {
        Schema::table('v2_order', function (Blueprint $table) {
            if (Schema::hasColumn('v2_order', 'refund_extended_until')) {
                $table->dropColumn('refund_extended_until');
            }
        });
    }
};
