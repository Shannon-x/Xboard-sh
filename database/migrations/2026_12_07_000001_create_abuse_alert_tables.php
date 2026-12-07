<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 滥用预警（见 App\Services\Abuse 和 docs/abuse-alert.md）。
 *
 * - v2_abuse_alert：一个用户、一条规则、一天最多一行。当天再命中只更新次数、最后时间和峰值，
 *   所以一个扫了一整天的账号在列表里是一条而不是二十四条。
 * - v2_abuse_exemption：管理员确认过没问题的用户，对某条规则（或全部规则）不再预警。
 * - v2_access_log_file.abuse_scanned_at：这个批次有没有被预警扫过。按列找没扫的，
 *   不用游标：两个批次的入库顺序和自增号的顺序可能相反，游标会漏。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_abuse_alert')) {
            Schema::create('v2_abuse_alert', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('user_id');
                $table->string('rule', 16)->comment('share / traffic / scan / spam / p2p / flood');
                $table->date('dt')->comment('面板时区的日期');
                $table->string('metric', 32)->comment('命中的判定里超出阈值最多的那一条');
                $table->unsignedBigInteger('value')->comment('该判定的峰值');
                $table->unsignedBigInteger('threshold')->comment('命中时的阈值');
                $table->unsignedInteger('hits')->default(1)->comment('当天命中了多少个时间窗');
                $table->text('detail')->nullable()->comment('各判定的数值、节点和证据，JSON');
                $table->unsignedTinyInteger('status')->default(0)->comment('0 未处理 1 已处理 2 误报');
                $table->unsignedInteger('first_at');
                $table->unsignedInteger('last_at');
                $table->unsignedInteger('notified_at')->nullable()->comment('Telegram 推送时间');
                $table->unsignedInteger('handled_by')->nullable();
                $table->unsignedInteger('handled_at')->nullable();
                $table->string('note', 255)->nullable();
                $table->unsignedInteger('created_at');
                $table->unsignedInteger('updated_at');
                $table->unique(['user_id', 'rule', 'dt'], 'uniq_abuse_alert_user_rule_dt');
                $table->index(['status', 'last_at'], 'idx_abuse_alert_status');
                $table->index('created_at', 'idx_abuse_alert_created');
            });
        }
        if (!Schema::hasTable('v2_abuse_exemption')) {
            Schema::create('v2_abuse_exemption', function (Blueprint $table) {
                $table->unsignedInteger('user_id');
                $table->string('rule', 16)->default('')->comment('空 = 全部规则');
                $table->unsignedInteger('admin_id');
                $table->string('note', 255)->nullable();
                $table->unsignedInteger('created_at');
                $table->primary(['user_id', 'rule']);
            });
        }
        if (Schema::hasTable('v2_access_log_file') && !Schema::hasColumn('v2_access_log_file', 'abuse_scanned_at')) {
            Schema::table('v2_access_log_file', function (Blueprint $table) {
                $table->unsignedInteger('abuse_scanned_at')->nullable();
                $table->index(['abuse_scanned_at', 'id'], 'idx_access_log_file_abuse_scan');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('v2_access_log_file') && Schema::hasColumn('v2_access_log_file', 'abuse_scanned_at')) {
            Schema::table('v2_access_log_file', function (Blueprint $table) {
                $table->dropIndex('idx_access_log_file_abuse_scan');
                $table->dropColumn('abuse_scanned_at');
            });
        }
        Schema::dropIfExists('v2_abuse_exemption');
        Schema::dropIfExists('v2_abuse_alert');
    }
};
