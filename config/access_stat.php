<?php

/*
 * 访问分析汇总（access-log:rollup，见 docs/access-stat.md）。
 */
return [
    /*
     * full        —— 每轮把有新批次的那天整天重算（默认，原来的做法）
     * shadow      —— 整天重算照常写生产表；另跑 access-log:rollup-shadow 做增量，结果只写成 JSON，
     *                用 access-log:compare 和生产表逐表对比
     * incremental —— 增量写生产表，整天重算不再跑。回滚：改回 full 并重建 scheduler 容器，下一轮就回到整天重算
     */
    'mode' => env('ACCESS_STAT_MODE', 'full'),

    /*
     * 增量汇总存中间状态的目录（每天一份，回看窗口 9 天，过了自动删）。线上放 /storage（SATA 盘），
     * 不要放 MySQL、Redis 所在的 NVMe：一天会写约 10 GB。scheduler 容器要挂上这个目录。
     */
    'state_dir' => env('ACCESS_STAT_STATE_DIR', storage_path('access-stat')),

    // 增量汇总同时从 S3 下载几个批次（跨节点）。整天重算一个节点一次最多 16 个
    'concurrency' => (int) env('ACCESS_STAT_CONCURRENCY', 32),
];
