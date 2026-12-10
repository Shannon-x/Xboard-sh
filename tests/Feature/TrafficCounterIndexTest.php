<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 流量计数列（u / d）上不留索引：每次上报累加都要改索引，却没有查询用它们
 * （见 2026_12_10_000002_drop_unread_traffic_indexes）。
 */
class TrafficCounterIndexTest extends TestCase
{
    use RefreshDatabase;

    private const DROPPED = [
        ['v2_user', 'v2_user_u_d_expired_at_group_id_banned_transfer_enable_index'],
        ['v2_stat_user', 'v2_stat_user_u_index'],
        ['v2_stat_user', 'v2_stat_user_d_index'],
    ];

    #[Test]
    public function counter_columns_carry_no_index_after_migrating(): void
    {
        foreach (self::DROPPED as [$table, $index]) {
            $this->assertFalse(Schema::hasIndex($table, $index), $index);
        }
        // 真正有查询在用的索引不受影响
        $this->assertTrue(Schema::hasIndex('v2_user', 'v2_user_t_index'));
        $this->assertTrue(Schema::hasIndex('v2_user', 'idx_v2_user_group_id'));
        $this->assertTrue(Schema::hasIndex('v2_stat_user', 'idx_stat_user_record_user'));
    }

    #[Test]
    public function the_migration_can_be_rolled_back_and_run_again(): void
    {
        $migration = require base_path('database/migrations/2026_12_10_000002_drop_unread_traffic_indexes.php');

        $migration->down();
        foreach (self::DROPPED as [$table, $index]) {
            $this->assertTrue(Schema::hasIndex($table, $index), $index);
        }

        // 重复执行不报错：索引已经不在的库（全新安装、手工删过）直接跳过
        $migration->up();
        $migration->up();
        foreach (self::DROPPED as [$table, $index]) {
            $this->assertFalse(Schema::hasIndex($table, $index), $index);
        }
    }
}
