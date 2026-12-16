<?php

/*
 * 面板巡检（monitor:check，每分钟一次）与仪表盘「队列与定时任务」面板。
 *
 * 巡检看四样东西：Horizon 在不在、每条队列真的有没有在处理任务（金丝雀）、失败任务有没有激增、
 * 每条定时任务有没有按时开始 / 有没有连续失败。发现问题当场直发 Telegram（AdminAlert::urgent），
 * 不经过 send_telegram 队列：队列本身坏了时，经过队列的告警会和故障一起卡住。
 */
return [
    /*
     * 外部心跳（强烈建议配置）：每分钟巡检完 GET 这个地址。Uptime Kuma 的 Push 监控地址直接贴进来，
     * 一切正常推 status=up，有严重问题推 status=down 带原因；healthchecks.io 的 ping 地址也可以
     * （有严重问题时请求 <地址>/fail）。整台机器、Redis 或面板全挂时巡检本身跑不起来，
     * 只有外部监控能发现「心跳停了」。
     */
    'heartbeat_url' => env('MONITOR_HEARTBEAT_URL'),

    // 金丝雀任务排队超过这么多秒还没被执行，就算这条队列卡住（实际阈值取它和 horizon.waits + 60 秒里较大的）
    'stall_min_seconds' => (int) env('MONITOR_STALL_SECONDS', 120),

    // 这些队列不放金丝雀：升级前的旧邮件队列，只为排空存量，清零后会删掉
    'canary_skip' => ['send_email', 'send_email_mass'],

    // 10 分钟内失败任务达到这个数就告警（0 = 不告警）
    'failed_spike' => (int) env('MONITOR_FAILED_SPIKE', 20),

    // 单条队列近 1 小时失败达到这个数，面板上标黄
    'queue_failed_warn' => (int) env('MONITOR_QUEUE_FAILED_WARN', 10),

    // 定时任务到点后多少秒还没开始，算「没按时跑」（调度每分钟一轮，后台命令启动也要几秒）
    'schedule_grace_seconds' => (int) env('MONITOR_SCHEDULE_GRACE', 150),

    /*
     * 允许一轮跑得比调度间隔长的定时任务：命令名 => 一轮最长允许跑多少秒。上一轮还在跑、没超过这个时间时，
     * 后面到点的几轮被 withoutOverlapping 的锁挡住属于正常，不算「没按时跑」，仪表盘显示「这一轮已跑 N 分钟」；
     * 超过了仍按卡死报 critical。秒数要等于 Kernel 里这条命令 withoutOverlapping(分钟) 的锁时长（访问分析汇总是
     * 180 分钟，它的影子运行是 60 分钟：第一轮要从头算当天，可能要二三十分钟）：锁到期会自动释放，那时还没结束就是真卡住了。不在表里的命令判断方式不变。
     * 环境变量写成 "命令=秒,命令=秒"，不设就用下面的默认；设成空字符串就是空表，立刻恢复原来的判断。
     * 见 ScheduleTracker::longRunLimit()
     */
    'schedule_long_running' => env('MONITOR_SCHEDULE_LONG_RUNNING') ?? [
        'access-log:rollup' => 10800,
        'access-log:rollup-shadow' => 3600,
    ],

    // 定时任务连续失败（退出码非 0）几次才告警：汇率接口这类偶发失败不值得半夜叫人
    'schedule_failures_to_alert' => (int) env('MONITOR_SCHEDULE_FAILURES', 3),

    // 节点自评负载 pressure（gemini 上报，max(CPU, 连接名额, 出口带宽)，内存告急为 1）达到这个值、
    // 持续 node_pressure_minutes 分钟就告警（0 = 不看）。只在 Rust 节点上报了 pressure 时生效。
    'node_pressure' => (float) env('MONITOR_NODE_PRESSURE', 0.8),
    'node_pressure_minutes' => (int) env('MONITOR_NODE_PRESSURE_MINUTES', 10),

    // 同一个问题多久重复提醒一次（分钟）
    'repeat_minutes' => [
        'critical' => 30,
        'warning' => 120,
    ],
];
