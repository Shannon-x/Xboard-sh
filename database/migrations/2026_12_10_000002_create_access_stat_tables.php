<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 访问分析：把访问记录（S3 上的批次）按天汇总成几张小表，后台「访问分析」只读这些表。
 *
 * access-log:rollup 每 15 分钟把有新批次的日期整天重算一遍（读回当天的批次、在内存里汇总、整天替换），
 * 所以每张表都是「某天的完整结果」，可以随时重算。口径和 tools/access-lake 的每日汇总一致。
 *
 * - v2_access_stat_day：每天一行全站合计（node_type = ''）+ 每个节点一行
 * - v2_access_stat_rank：按站点 / 服务 / 出站 / 端口 / 来源网段 / 来源 IP 的排行（kind 区分）
 * - v2_access_stat_hour：每天各小时，全站和各节点
 * - v2_access_stat_user：每个用户每天一行（连接、流量、站点数、来源网段数、各小时流量）
 * - v2_access_stat_site_user：流量最大的站点上用得最多的用户
 * - v2_access_stat_rollup：每天汇总到了哪个批次，判断要不要重算
 *
 * 带用户 ID 的表和明细留一样久，都由 access-log:prune 按访问记录的保留天数清理。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_access_stat_day')) {
            Schema::create('v2_access_stat_day', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->date('dt');
                $table->string('node_type', 32)->default('')->comment('空 = 全站合计');
                $table->unsignedInteger('node_id')->default(0);
                $table->unsignedBigInteger('records')->default(0)->comment('行数，含长连接的中途上报');
                $table->unsignedBigInteger('conns')->default(0)->comment('结束的连接数');
                $table->unsignedBigInteger('udp_conns')->default(0);
                $table->unsignedBigInteger('silent')->default(0)->comment('连上后没收到数据就结束的 TCP 连接');
                $table->unsignedInteger('users')->default(0);
                $table->unsignedBigInteger('up')->default(0);
                $table->unsignedBigInteger('down')->default(0);
                $table->unsignedBigInteger('seconds')->default(0)->comment('结束的连接的时长之和');
                $table->unsignedInteger('sites')->default(0);
                $table->unsignedInteger('source_nets')->default(0);
                $table->text('durations')->nullable()->comment('连接时长分布 JSON：格 => 连接数');
                $table->unique(['dt', 'node_type', 'node_id'], 'uniq_access_stat_day');
            });
        }
        if (!Schema::hasTable('v2_access_stat_rank')) {
            Schema::create('v2_access_stat_rank', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->date('dt');
                $table->string('kind', 16)->comment('site / service / outbound / port / net / ip');
                $table->string('node_type', 32)->default('');
                $table->unsignedInteger('node_id')->default(0);
                $table->string('name', 191);
                $table->string('label', 64)->nullable()->comment('站点所属的服务，或服务的分类');
                $table->unsignedInteger('users')->default(0);
                $table->unsignedBigInteger('conns')->default(0);
                $table->unsignedBigInteger('udp_conns')->default(0);
                $table->unsignedBigInteger('silent')->default(0);
                $table->unsignedBigInteger('up')->default(0);
                $table->unsignedBigInteger('down')->default(0);
                $table->text('extra')->nullable()->comment('JSON，如来源网段上的账号');
                $table->unique(['dt', 'kind', 'node_type', 'node_id', 'name'], 'uniq_access_stat_rank');
                $table->index(['kind', 'dt'], 'idx_access_stat_rank_kind');
            });
        }
        if (!Schema::hasTable('v2_access_stat_hour')) {
            Schema::create('v2_access_stat_hour', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->date('dt');
                $table->unsignedTinyInteger('hour');
                $table->string('node_type', 32)->default('');
                $table->unsignedInteger('node_id')->default(0);
                $table->unsignedInteger('users')->default(0);
                $table->unsignedBigInteger('conns')->default(0);
                $table->unsignedBigInteger('up')->default(0);
                $table->unsignedBigInteger('down')->default(0);
                $table->unique(['dt', 'hour', 'node_type', 'node_id'], 'uniq_access_stat_hour');
            });
        }
        if (!Schema::hasTable('v2_access_stat_user')) {
            Schema::create('v2_access_stat_user', function (Blueprint $table) {
                $table->date('dt');
                $table->unsignedInteger('user_id');
                $table->unsignedBigInteger('conns')->default(0);
                $table->unsignedBigInteger('udp_conns')->default(0);
                $table->unsignedBigInteger('silent')->default(0);
                $table->unsignedBigInteger('up')->default(0);
                $table->unsignedBigInteger('down')->default(0);
                $table->unsignedBigInteger('seconds')->default(0);
                $table->unsignedInteger('sites')->default(0);
                $table->unsignedInteger('ports')->default(0);
                $table->unsignedInteger('source_ips')->default(0);
                $table->unsignedInteger('source_nets')->default(0);
                $table->unsignedSmallInteger('nodes')->default(0);
                $table->text('hour_bytes')->nullable()->comment('JSON：0–23 点各小时的上下行合计');
                $table->primary(['dt', 'user_id']);
                $table->index(['user_id', 'dt'], 'idx_access_stat_user_user');
            });
        }
        if (!Schema::hasTable('v2_access_stat_site_user')) {
            Schema::create('v2_access_stat_site_user', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->date('dt');
                $table->string('site', 191);
                $table->unsignedInteger('user_id');
                $table->unsignedBigInteger('conns')->default(0);
                $table->unsignedBigInteger('bytes')->default(0);
                $table->unique(['dt', 'site', 'user_id'], 'uniq_access_stat_site_user');
            });
        }
        if (!Schema::hasTable('v2_access_stat_rollup')) {
            Schema::create('v2_access_stat_rollup', function (Blueprint $table) {
                $table->date('dt')->primary();
                $table->unsignedInteger('files')->default(0);
                $table->unsignedBigInteger('max_file_id')->default(0);
                $table->unsignedBigInteger('records')->default(0);
                $table->unsignedInteger('unreadable')->default(0)->comment('读不到的批次或分段');
                $table->unsignedSmallInteger('version')->default(0);
                $table->unsignedInteger('took_ms')->default(0);
                $table->unsignedInteger('rolled_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_access_stat_rollup');
        Schema::dropIfExists('v2_access_stat_site_user');
        Schema::dropIfExists('v2_access_stat_user');
        Schema::dropIfExists('v2_access_stat_hour');
        Schema::dropIfExists('v2_access_stat_rank');
        Schema::dropIfExists('v2_access_stat_day');
    }
};
