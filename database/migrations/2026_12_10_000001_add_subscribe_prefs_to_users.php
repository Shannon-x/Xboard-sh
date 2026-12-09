<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 用户自选订阅节点（见 App\Services\SubscribeSelection）。
 *
 * v2_user.subscribe_prefs JSON，空 = 没动过（订阅里是全部可用节点，与上线前一样）：
 *   excluded  取消勾选、不进订阅的节点 id。只记「不要的」，以后新加的节点默认进订阅
 *   groups    用户自建的分组 [{name, auto, servers:[节点 id]}]，Clash / Surge / sing-box 配置里成为同名策略组
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_user', 'subscribe_prefs')) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->json('subscribe_prefs')->nullable()->after('admin_group_ids');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_user', 'subscribe_prefs')) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->dropColumn('subscribe_prefs');
            });
        }
    }
};
