<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 删掉三个建在流量计数列上、没有查询在用的索引。
 *
 *   · v2_user (u, d, expired_at, group_id, banned, transfer_enable)   2023-12 上游加的
 *   · v2_stat_user (u)、v2_stat_user (d)                              2025-01 上游加的
 *
 * u / d 是每次节点上报都在累加的计数器。索引建在它们上面，每累加一次就要在索引里删一条旧值、插一条新值，
 * 而且落点是随机的：生产上 v2_user 每秒改约 950 行、v2_stat_user 约 840 行（2026-12-10 实测），
 * 这三个索引让同样的流量多写出一两倍的 redo 和脏页，全是 SSD 上的实际写入。
 *
 * 没有查询用得上它们。复合索引以 u 这个范围列打头，后面的 group_id、expired_at 等都接不上
 * （2026_09_11 给 group_id 单独补索引时就记过这一点）；代码里也没有按单日 u 或 d 筛选、排序 v2_stat_user
 * 的地方。生产实例运行 46 天，performance_schema 里这三个索引合计只被读过约 250 万行，相当于两张表各被
 * 扫过几遍，同期这两张表被改了几十亿行次。后台用户列表按「已用上行」排序是唯一可能碰到复合索引的地方，
 * 几万行的表直接排序也只要几毫秒。
 *
 * MySQL 8 删二级索引是在线操作，只改元数据，不重建表、不堵读写。但它要短暂拿一下表的元数据锁：
 * 这时若有长事务占着表（比如 mysqldump --single-transaction 正备份到一半），ALTER 会一直等，后面所有
 * 读写 v2_user 的语句又排在它后面，等于全站卡住。所以先把本会话的等锁时间压到 15 秒，等不到就让迁移
 * 失败退出，避开备份时段重跑即可（每个索引都先判断在不在，重跑是安全的）。
 */
return new class extends Migration {
    /** @var array<int, array{0:string, 1:array<int, string>}> 表、索引的列（索引名按 Laravel 默认规则由它们推出） */
    private const INDEXES = [
        ['v2_user', ['u', 'd', 'expired_at', 'group_id', 'banned', 'transfer_enable']],
        ['v2_stat_user', ['u']],
        ['v2_stat_user', ['d']],
    ];

    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 15');
        }

        foreach (self::INDEXES as [$table, $columns]) {
            $name = $this->indexName($table, $columns);
            // 全新安装、手工删过、或者上游迁移没跑到的库里可能本来就没有
            if (!Schema::hasTable($table) || !Schema::hasIndex($table, $name)) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($name) {
                $blueprint->dropIndex($name);
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $columns]) {
            $name = $this->indexName($table, $columns);
            if (!Schema::hasTable($table) || Schema::hasIndex($table, $name)) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $name) {
                $blueprint->index($columns, $name);
            });
        }
    }

    /**
     * @param array<int, string> $columns
     */
    private function indexName(string $table, array $columns): string
    {
        return $table . '_' . implode('_', $columns) . '_index';
    }
};
