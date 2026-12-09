<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 流量提醒改成三档 + 单日用量异常（TrafficReminderService）：
 *   traffic_notified_level 由 0 / 1 预警 / 2 用完 改成 0 / 1 快用完 / 2 仅剩一点 / 3 已用完，原来的 2 挪到 3；
 *   traffic_notified_remaining 发上一封时的剩余字节，剩余比它多了（重置 / 续费 / 加购）才重新武装；
 *   traffic_anomaly_notified_at 上次单日用量异常提醒的时间（冷却期用）。
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_user', 'traffic_notified_remaining')) {
                $table->bigInteger('traffic_notified_remaining')->nullable()->after('traffic_notified_at')
                    ->comment('发上一封流量提醒时的剩余字节；剩余变多（重置 / 加购）后重新武装');
            }
            if (!Schema::hasColumn('v2_user', 'traffic_anomaly_notified_at')) {
                $table->integer('traffic_anomaly_notified_at')->nullable()->after('traffic_notified_remaining')
                    ->comment('上次单日用量异常提醒的时间');
            }
        });

        // 已发过「用完」的人（旧档位 2）记成新的 3；已发过提醒的人记下此刻的剩余，作为重新武装的基准。
        // 只动 remaining 还是空的行：新代码打的标记都带 remaining，迁移中途失败重跑也不会把新的「仅剩一点」改掉
        DB::table('v2_user')->where('traffic_notified_level', 2)->whereNull('traffic_notified_remaining')
            ->update(['traffic_notified_level' => 3]);
        DB::table('v2_user')->where('traffic_notified_level', '>', 0)->whereNull('traffic_notified_remaining')
            ->update(['traffic_notified_remaining' => DB::raw('transfer_enable - u - d')]);
    }

    public function down(): void
    {
        // 新的「仅剩一点」在旧方案里算预警，「已用完」回到 2
        DB::table('v2_user')->where('traffic_notified_level', 2)->update(['traffic_notified_level' => 1]);
        DB::table('v2_user')->where('traffic_notified_level', 3)->update(['traffic_notified_level' => 2]);
        Schema::table('v2_user', function (Blueprint $table) {
            foreach (['traffic_anomaly_notified_at', 'traffic_notified_remaining'] as $column) {
                if (Schema::hasColumn('v2_user', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
