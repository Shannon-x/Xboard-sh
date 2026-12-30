<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 没收到钱却已开通的单自动退回开通前，见 App\Services\Unpaid\UnpaidOrderService。
 *
 * - v2_payment_verification：网关说「未支付」的次数与首次时间、退回时间与快照、后来钱到了重新开通的时间；
 * - v2_order_open_state.after：开通后那一刻的用户状态。退回前拿它和现在比，账户在开通之后又被改过
 *   （手动调整、礼品卡、提前开新周期…）的就不自动退回。
 *
 * 纯新增列，老代码不受影响。
 */
return new class extends Migration
{
    private const VERIFICATION = 'v2_payment_verification';
    private const OPEN_STATE = 'v2_order_open_state';
    private const INDEX = 'idx_payment_verification_reverted_at';

    public function up(): void
    {
        Schema::table(self::VERIFICATION, function (Blueprint $table) {
            if (!Schema::hasColumn(self::VERIFICATION, 'unpaid_count')) {
                $table->unsignedSmallInteger('unpaid_count')->default(0)->comment('网关返回「未支付」的次数');
            }
            if (!Schema::hasColumn(self::VERIFICATION, 'unpaid_since')) {
                $table->integer('unpaid_since')->nullable()->comment('第一次查到「未支付」的时间');
            }
            if (!Schema::hasColumn(self::VERIFICATION, 'reverted_at')) {
                $table->integer('reverted_at')->nullable()->comment('确认没收到钱、已退回开通前的时间');
            }
            if (!Schema::hasColumn(self::VERIFICATION, 'reopened_at')) {
                $table->integer('reopened_at')->nullable()->comment('退回之后钱到了、重新开通的时间');
            }
            if (!Schema::hasColumn(self::VERIFICATION, 'revert_snapshot')) {
                $table->text('revert_snapshot')->nullable()->comment('退回时动过什么（JSON）：退回前的用户状态、佣金、折抵单…');
            }
        });
        if (!Schema::hasIndex(self::VERIFICATION, self::INDEX)) {
            Schema::table(self::VERIFICATION, function (Blueprint $table) {
                $table->index('reverted_at', self::INDEX);
            });
        }
        if (Schema::hasTable(self::OPEN_STATE) && !Schema::hasColumn(self::OPEN_STATE, 'after')) {
            Schema::table(self::OPEN_STATE, function (Blueprint $table) {
                $table->text('after')->nullable()->comment('开通后那一刻的用户状态');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::OPEN_STATE) && Schema::hasColumn(self::OPEN_STATE, 'after')) {
            Schema::table(self::OPEN_STATE, function (Blueprint $table) {
                $table->dropColumn('after');
            });
        }
        if (Schema::hasIndex(self::VERIFICATION, self::INDEX)) {
            Schema::table(self::VERIFICATION, function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }
        foreach (['unpaid_count', 'unpaid_since', 'reverted_at', 'reopened_at', 'revert_snapshot'] as $column) {
            if (Schema::hasColumn(self::VERIFICATION, $column)) {
                Schema::table(self::VERIFICATION, function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
