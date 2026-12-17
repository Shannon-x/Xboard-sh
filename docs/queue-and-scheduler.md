# 队列、Horizon 与定时任务

后端的异步工作全部走 Redis 队列，由 Horizon（`php artisan horizon`，生产里是独立的 `horizon` 容器）消费；
定时任务由独立的 `scheduler` 容器（`php artisan schedule:work`）每分钟起一个 `schedule:run`，每条到期的 artisan
命令各起一个后台子进程。Octane 的 `tick` 只当看门狗：调度心跳过期时代跑并告警（`config/scheduler.php`，2026-11-23
之前调度直接挂在 tick 里跑，一条命令卡住整块停摆近三天）。队列和定时任务有没有在干活由每分钟的巡检
`monitor:check` 判断，见下文[巡检与告警](#巡检与告警)。生产主机 56 核 / 256 GB，配置按「快、准、不积压」取值，
不按省进程取值。

## 队列与 supervisor（`config/horizon.php`）

> 生产机 `.env` 是 `APP_ENV=local`（2026-10-21 只读采集确认）。Horizon 按 `APP_ENV` 取 `environments` 里的块，
> 所以此前 `production` 块从来没有生效过，线上跑的是主机上手改的 `local` 块。现在 `production` 与 `local`
> 两个键指向同一个 `$supervisors` 数组，改一处即可。生产机把 `config/horizon.php` 挂载进容器，部署时要把
> 新文件同步到主机并重启 `horizon` 容器。

| supervisor | 队列 | 固定进程 | 用途 |
|---|---|---|---|
| traffic | traffic_fetch | 8 | 节点上报流量落库：累加 `v2_user`，同一个事务里记当天按用户 / 按节点的统计 |
| stat | stat | 8 | 只为排空升级那一刻还在队列里的旧统计任务（2026-12 起统计并进了 traffic）；清零后下一版删掉 |
| business | order_handle、default | 各 4 | 订单取消 / 补开通；Chatwoot 推送等杂活 |
| notification | node_sync、send_telegram | 各 2 | 节点名单增量推送、Telegram |
| mail-instant | mail_instant | 2（`MAIL_INSTANT_WORKERS`） | 验证码、登录链接 |
| mail-transactional | mail_transactional | 2（`MAIL_TRANSACTIONAL_WORKERS`） | 收据、提现、工单回复、续费结果等 |
| mail-bulk | mail_bulk | 3（`MAIL_BULK_WORKERS`） | 账单 / 到期 / 挽回 / 流量提醒、验证提醒、到货、佣金日报、后台群发 |
| mail-legacy | send_email、send_email_mass | 各 1 | 升级前的旧队列，只为排空升级那一刻的存量；两个队列清零后下一版删掉 |

全部 `balance=simple`：进程数在 supervisor 的队列间平分、**不伸缩**，每个队列一个独立进程池。生产采集看到旧配置
（`auto` + `balanceCooldown=1`）下 data-pipeline 的 worker 大多活不过 70 秒，自动伸缩在不停地杀 / 起进程；而
traffic_fetch 每 5 分钟约 2,100 个任务（单个 30–40 ms）、stat 约 4,200 个（单个 25 ms），固定池足以让每个队列
始终有空闲 worker 阻塞等在队列上。8 组默认共 37 个 worker，各占一条 MySQL 连接（`max_connections=400`）。
`memory=256`（worker 超过即重启，旧值 128 与 60–115 MB 的实际占用太近），`memory_limit=512`（master）。

`'defaults' => []` 必须保留：Horizon 会把 `config('horizon.defaults')` 里的每个 supervisor 并进每个环境，不写时包自带的 config 会补一个 `supervisor-1`（`default` 队列、1 个进程、`tries` 1），2026-10-21 生产实测它在 32 个 worker 之外一直多跑一个。`tests/Unit/QueueConfigTest::horizon_defaults_do_not_add_a_stray_supervisor` 把关。

`metrics.trim_snapshots` 288：`horizon:snapshot` 每 5 分钟一条，保留 24 小时（原值 24 只有 2 小时）。

`trim.recent` / `trim.completed` 10 分钟（`HORIZON_TRIM_MINUTES`，原值 60）：Horizon 给每个任务在 Redis 里留一份
记录（整份 payload，流量任务一条约 4 KB），成功的留到这个时间才删。留 60 分钟时生产上常驻约 12.8 万条、550 MB，
占 Redis 内存九成；Redis 每次整份落盘（AOF 重写）都要把它们再写一遍。成功任务的记录只在仪表盘「最近任务」里
翻看时有用，10 分钟足够；失败任务仍留 7 天。

`config/queue.php` 的 redis 连接：

- `block_for = 5`：worker 空闲时在队列上 BLPOP 阻塞等待，新任务落队即被捡起；原先每 `sleep(3)` 轮询一次，
  新任务平均要等 1.5 秒。阻塞只在「一个进程守一个队列」时安全（否则列表里靠后的队列会挨饿），
  `tests/Unit/QueueConfigTest` 保证所有守多队列的 supervisor 都是 auto / simple 分池。
- `retry_after = 150`：必须大于最长的任务超时（`SendTelegramAttachmentJob` 120 s），否则任务还在跑就会被
  当作卡死重新投递、附件发两遍。同一个测试把关。

`waits` 给每个队列一个等待阈值（秒），超过时 Horizon 触发 `LongWaitDetected`、仪表盘（`/monitor`）标红：
order_handle / node_sync 30、traffic_fetch 60、send_telegram 120、stat 300；邮件 mail_instant 15、
mail_transactional 60、mail_bulk 900，旧队列 send_email 120、send_email_mass 600。

## 邮件通道

2026-11-27 之前所有邮件挤在一条 `send_email` 队列、2 个 worker：11:30 的批量账单 / 到期提醒（每封要渲染 PDF、
走一次 SMTP 往返）排出 1,265 封，后来的验证码要等 19 分钟，用户拿到时早已过期。现在按「用户等不等得起」分三条
（`App\Services\Mail\MailLane`），各自一组 worker，批量再多也挤不到前两条：

- **即时** `mail_instant`：验证码、登录链接。派发时带 `not_after`（有效期截止，300 秒）。排到时已过期就不发，
  `v2_mail_log` 记一条 `category = expired`，不计入用户的退信 / 临时失败（`MAIL_DROP_EXPIRED_INSTANT=0` 关掉）。
- **交易** `mail_transactional`：`SendEmailJob` 不传队列时的默认值，没想清楚的新调用方最多影响收据，碰不到验证码。
- **批量** `mail_bulk`：定时扫描和群发。`MAIL_BULK_PER_MINUTE`（默认 0 = 不限）给所有批量 worker 一个全局
  每分钟封数上限（`App\Jobs\Middleware\MailLaneThrottle`，Redis 限流），用来对齐 SMTP 服务商的速率限额。

批量账单里每封都要算一次「也可以看看」的套餐席位：`PlanCapacity` 在邮件路径上按套餐组合缓存 60 秒
（`MAIL_CACHE_SECONDS`，进程内），前台列表和下单校验照旧实时查；`v2_user (plan_id, expired_at)` 联合索引让这条统计只读索引。

可选：`MAIL_RELAY_LANES` 列出的通道改由 Rust 投递服务（`mail-relay/`）发，PHP worker 只组信入队，
见 [mail-relay.md](mail-relay.md)。默认不开。

## 流量上报管线

节点每 `server_push_interval`（默认 60 s）上报一次流量（HTTP `/api/v1/server/UniProxy/push` 或 WebSocket），
`UserService::trafficFetch` 只入队一个 `TrafficReportJob`，整次上报在这一个任务里落库。每 1000 个用户一块，
每块一个事务：

- 一条 `CASE WHEN` UPDATE 累加 `v2_user.u/d/t`（`TrafficFetchJob::apply`）；
- 当天按用户 × 倍率的统计 `v2_stat_user`，批量 UPDATE + upsert（`StatUserJob::apply`）；
- 第一块顺带写当天按节点的统计 `v2_stat_server`（`StatServerJob::apply`，只要整次上报的总和）；
- 一行回执（见下）。

提交之后把这一块用户放进 `traffic:pending_check`（`check:traffic-exceeded` 据此通知节点踢掉超量用户）和
`traffic:remind_pending`（流量提醒）。给 worker 的节点信息只有 `id` 与 `rate`（在 `traffic.process.before`
hook 之后取，分时倍率插件改写的倍率生效）。

2026-12 之前 `TrafficReportJob` 只负责拆块，每块再派 `TrafficFetchJob` + `StatUserJob` 两个子任务，整次再派一个
`StatServerJob`：一次上报 4 个任务、3 个事务、3 行回执，同一份明细在 Redis 里走四遍「入队、Horizon 记录、取出、
确认」。生产上每秒约 9 次上报，这部分占 Redis 追加日志的两成多，回执表每天多出 230 万行随机主键的插入
（占 MySQL 数据页写入四成）。三个子任务类还留着，只为处理升级那一刻已经在队列里的旧任务。

### 恰好一次（`App\Support\JobReceipt`）

每一块的数据写入和一行回执（`v2_job_receipt`）在同一个事务里：

- 写入抛异常（死锁、锁等待超时）→ 整个事务回滚，回执也没了 → 重试照常再做；
- 上次其实已提交、worker 只是在确认前被杀或超时（Horizon 按 `retry_after` 重新投递同一份 payload）→
  回执已在 → 重试跳过，不会把同一批流量记两遍；
- 任务做到第几块失败：前面几块的回执已在，重试时跳过，只补没提交的。

回执键 = 父键 + 块号。父键优先用批次身份（`App\Support\TrafficBatchKey`：Rust 节点带的账本号 + 批次号，节点没拿到
确认而重发的同一批算出同一个键），没有时用队列 uuid。键的算法沿用拆任务时代 `TrafficFetchJob` 那一块的键，
所以升级前已经入账、升级后才被节点重发的批次照样认得出来。任务 5 次、退避 1 / 5 / 10 / 30 秒。
回执保留 8 天（覆盖 Horizon 失败任务的 7 天保留期，在仪表盘里重试旧任务也安全），`reset:log` 每天清理。
`dispatchSync` 与测试里直接 `handle()` 没有队列 uuid，直接执行、不记回执。

余额和统计同在一个事务之后，有一种情况会差一点统计（不影响计费）：升级那一刻一个旧版父任务正做到一半、
重试落到新版 worker 上，或者回滚到旧版后节点重发了新版已入账的批次，这一块的 `v2_stat_user` 可能多记一次。

## 节点用户名单缓存（`App\Support\NodeUserListCache`）

节点拉用户名单时，同一组权限组合的节点共用 10 秒内的同一份结果。名单本身放本机内存盘
（`cache.stores.node_users`，默认 `/dev/shm/xboard-node-users`），**不进 Redis**：一份名单 0.6～2.2 MB、四十多种
组合每 10 秒各重写一次，放在开着 AOF 的 Redis 里时这些 SET 原样进追加日志，生产实测占 AOF 字节数的 75%
（约 2 MB/s）。代数（名单变了就加一）和排队用的锁很小，仍在 Redis，所以 web、ws-server、horizon 各容器各存各的、
认同一个代数，改用户、改节点后失效照旧立刻生效。

- 内存盘不可用（没有 `/dev/shm`、写满）时自动退回 Redis，日志里每分钟最多一条 warning。
- Docker 容器的 `/dev/shm` 默认只有 64 MB。生产上名单合计十几 MB，够用；用户或权限组合多的站点在 compose 里给
  web / ws-server / horizon 加 `shm_size: 256m`（`compose.sample.yaml` 已带）。
- `NODE_USER_LIST_CACHE_PATH` 换目录；`NODE_USER_LIST_CACHE_DRIVER=array` 关掉跨请求复用（测试用）。

## 在线设备数回写（`DeviceStateService`）

节点每次上报在线设备，Redis 里的设备状态当场更新（限设备数、踢人都读它），`v2_user.online_count` /
`last_online_at` 只是给后台列表看的快照。原先每个用户每 10 秒最多回写一次、一人一条 UPDATE，生产上每秒约 100 笔
单行事务，占 MySQL 提交数的七成，每笔都要刷一次 redo 和 binlog。现在上报时只把用户 id 记进 Redis 集合
`user_devices:dirty`，`device:reconcile-online-counts` 每分钟取出来按「在线数相同的一批用户一条 UPDATE」写库。
后台看到的在线数最多滞后一分钟。

## 定时任务（`app/Console/Kernel.php`）

| 命令 | 节奏 | 说明 |
|---|---|---|
| check:order | 每分钟 | 只派发「待支付且超过 2 小时」（要取消）和「开通中」（要补开通）的订单。阈值 `OrderHandleJob::PENDING_CANCEL_AFTER`。原先把所有待支付单都派一遍，2 小时内的新单到 worker 只是加锁后原样返回 |
| check:traffic-exceeded | 每分钟 | 取 `traffic:pending_check`，超量用户通过 WebSocket 通知节点 |
| reset:traffic | 每分钟 | 到了 `next_reset_at` 的用户重置流量 |
| device:reconcile-online-counts | 每分钟 | 把这一分钟上报过在线设备的用户批量回写 `online_count` / `last_online_at`，再清掉设备已全部过期的用户的在线数 |
| check:commission | 每 5 分钟 | 订单完成 3 天后确认佣金、结算（原每分钟；不需要分钟级精度） |
| check:ticket | 每 5 分钟 | 24 小时无回复的工单自动关闭（原每分钟） |
| commission:refresh-usdt-rate | 每 10 分钟 | |
| horizon:snapshot | 每 5 分钟 | Horizon 指标快照 |
| renew:auto | 每小时 | 余额自动续费 |
| check:auto-increment | 每小时 | 自增主键耗尽告警 |
| xboard:statistics / reset:log / ticket:clean-attachments / billing:prune-documents / refund:prune-qr / commission:period-sweep | 每天凌晨 | |
| mail:delivery-digest 09:00、send:remindMail 11:30、email-verify:remind 11:35、commission:notify-digest 12:00 | 每天 | 邮件类 |
| monitor:check | 每分钟 | 面板巡检，见[巡检与告警](#巡检与告警) |

每条命令是一次 artisan 子进程启动（本地实测约 0.25 s CPU）。支付回调里的开通走 `OrderHandleJob::dispatchSync`，
不经过队列，Horizon 没起来也不卡单。

## 巡检与告警

`monitor:check`（每分钟，`App\Services\Monitor\SystemMonitor`）和后台仪表盘「队列与定时任务」面板
（`GET system/getMonitorReport`）用的是同一份报告：

- **Horizon**：master 在不在 / 是否暂停，各 supervisor 进程数。
- **每条队列**：等待中、Horizon 预计等待（对照 `horizon.waits` 阈值）、进程数、最近一次快照的每分钟处理量和平均耗时、
  近 1 小时失败数。
- **金丝雀**（`QueueCanaryJob`）：巡检每分钟往每条队列投一个空任务，执行时记下排了多久。它被执行了才说明
  Redis、Horizon、这条队列的 worker 都在干活而且没被堵住；上一个没执行前不投新的，排超过
  `max(stall_min_seconds, 等待阈值 + 60)` 秒算卡住。旧邮件队列（`monitor.canary_skip`）不投。
- **定时任务**（`ScheduleTracker`）：`Kernel::schedule()` 末尾给每条命令挂 before / after，记下开始、结束、退出码。
  到点 150 秒后还没开始算「没按时跑」（多半是上一次卡住占着 `withoutOverlapping` 的锁），连续 3 次退出码非 0
  算「连续失败」。带 `between()` 时间窗的任务（支付通道巡检、两份日报）不判断是否按时：Laravel 在定义调度时
  就把「现在」冻结进了 between 的闭包，常驻进程里判断不准。
  允许长跑的命令（`monitor.schedule_long_running`，环境变量 `MONITOR_SCHEDULE_LONG_RUNNING`，写成「命令=秒」用逗号隔开；
  不设时默认是访问分析汇总 `access-log:rollup` 10800 秒、它的影子运行 `access-log:rollup-shadow` 3600 秒，
  见 [access-stat.md](access-stat.md)）上一轮还在跑、没超过上限时，后面到点的几轮被锁挡住不算没按时跑：状态是「运行中」，
  比调度间隔长时仪表盘多一条 info 提示（不告警、不影响外部心跳）；刚跑完时，跑的那段时间里被锁挡住的最近一个点
  也算它顶过，等下一个点启动；超过上限仍按卡死报。上限取这条命令
  `withoutOverlapping(分钟)` 的锁时长，过了它锁会自动释放，那时还没结束就是真卡住了。置空恢复原来的判断。
- **调度进程**：心跳、网页进程最近有没有代跑（有 = 专用 scheduler 容器没在跑）。
- **邮件投递服务**：开了 `MAIL_RELAY_LANES` 但离线超过 3 分钟。
- **告警通道**：Bot Token、绑了 Telegram 的管理员数、最近一次紧急告警的结果、外部心跳最近一次上报结果。

告警全部走 `AdminAlert::urgent()`：当场直发 Telegram Bot API（5 秒超时、不重试），直发失败才退回
`send_telegram` 队列。原来所有告警都经过 `send_telegram` 队列，队列或 Redis 一坏，告警和故障一起卡住。
新问题汇成一条发出；同一问题严重的 30 分钟、提醒 2 小时重复一次（`monitor.repeat_minutes`）；告警过的问题消失后
发恢复通知。调度停摆仍由 Octane 看门狗告警（巡检这时跑不起来）；看门狗还盯着巡检本身：调度在跑、巡检 5 分钟没跑
也会告警；看门狗读写缓存出错（多半是 Redis 挂了）时直发一条，30 分钟一次。

**外部心跳 `MONITOR_HEARTBEAT_URL`**：每次巡检后 GET 一次，Uptime Kuma Push 地址推 `status=up` / `status=down&msg=原因`，
healthchecks.io 有严重问题时请求 `/fail`。整台机器、Redis 或面板全挂时上面这些都跑不起来，只有外部监控能发现
「心跳停了」，所以强烈建议配上。

## Redis 持久化（只用 AOF）

队列、缓存、锁、调度心跳、Horizon 数据、邮件投递流都在同一个 Redis 里。原来只开 RDB（默认 save 900 1 / 300 10 /
60 10000）：Redis 一重启或被 OOM 杀掉，最近几分钟入队的任务（流量上报、补开通、邮件、告警）直接没了。现在由
`xboard-redis-start`（`.docker/usr/local/bin/`，all-in-one 镜像的 supervisord 与 `compose.sample.yaml` 都用它）开
AOF、`appendfsync everysec`，最多丢 1 秒。

**只留 AOF，不要同时留着 RDB 快照规则。** 两样一起开时，队列和 Horizon 的写入量轻松过 `save 60 10000` 这条线，
Redis 每分钟把整份数据写一遍 `dump.rdb`；AOF 每涨一倍（默认 `auto-aof-rewrite-percentage 100`）又整份重写一遍。
生产 2026-12-10 实测：内存 600 MB 的实例，快照约 70 秒一次（4 MB/s）、AOF 重写约 100 秒一次（3 MB/s），加上
追加日志本身 2.7 MB/s，按白天的速率 Redis 一天往盘上写约 0.8 TB，占整机写入的一半，11 天做了 15,595 次快照、3,075 次重写。
AOF 重启最多丢 1 秒，比快照可靠，快照留着没有用处。脚本的默认值：

| 环境变量 | 默认 | 含义 |
|---|---|---|
| `REDIS_SAVE` | 空（不做快照） | RDB 快照规则；确实要留一份 `dump.rdb` 给备份用时写成 `3600 1` 这样 |
| `REDIS_AOF_REWRITE_PERCENTAGE` | 1000 | AOF 比上次重写后涨了百分之多少才重写（Redis 默认 100） |
| `REDIS_AOF_REWRITE_MIN_SIZE` | 256mb | AOF 小于这个大小不重写（Redis 默认 64mb） |

代价是 AOF 文件在两次重写之间会长到基础大小的 11 倍（生产约 3 GB），Redis 重启时重放要多花一些时间。

**不要**直接给已有数据的实例加 `--appendonly yes` 重启：AOF 开着时 Redis 只从 AOF 加载，没有 AOF 文件就以空库启动
（Redis 7 实测），dump.rdb 里的一切都不会被读。脚本第一次发现「有 dump.rdb、没有 AOF」时先按 RDB 启动，
加载完再在线 `CONFIG SET appendonly yes` 让 Redis 把内存写成 AOF，等它写完才把快照关掉，之后的启动直接从 AOF 加载。

生产机的 compose 在主机上，不随代码更新。在线切换（不用重启 Redis）：

```
R="docker compose exec redis redis-cli -s /data/redis.sock"
$R config set appendonly yes                                  # 已经是 yes 的跳过
$R info persistence | grep aof_rewrite_in_progress            # 等它变 0
ls <redis 数据卷>/appendonlydir                               # 确认 manifest 已生成
$R config set save ""                                         # AOF 就绪之后再关快照
$R config set auto-aof-rewrite-percentage 1000
$R config set auto-aof-rewrite-min-size 256mb
```

然后把 compose 里 redis 的 command 换成 `compose.sample.yaml` 那样，或在原命令上写全
`--save "" --appendonly yes --appendfsync everysec --auto-aof-rewrite-percentage 1000 --auto-aof-rewrite-min-size 256mb`，
下次重启沿用。`failed_jobs` 表由 `queue:prune-failed --hours=720` 每天 3:30 清理，保留 30 天。

## 磁盘写入（SSD 寿命）

面板的写入模式是「大量很小的计数累加」：每个在线用户每次上报都要改 `v2_user` 和 `v2_stat_user` 各一行。
这类负载对消费级 SSD 很伤，上面几节的做法都是为了少写盘。部署时数据库这边还有几项要看（MySQL 8，均可在线
`SET PERSIST`）：

| 配置 | 建议 | 说明 |
|---|---|---|
| `innodb_redo_log_capacity` | 至少几 GB | 默认 100 MB 时 InnoDB 被迫不停刷脏页，同样的流量多写几倍。生产 2026-11-27 前就是这样，MySQL 一天写 1.7 TB |
| `innodb_flush_log_at_trx_commit` | 2 | 每秒落盘一次，不再每笔提交都 fsync；MySQL 进程崩溃不丢，整机断电最多丢 1 秒 |
| `sync_binlog` | 1000 | 同上，binlog 不再每笔 fsync |
| `binlog_row_image` | MINIMAL | 没有从库、不用依赖完整行镜像的工具时，binlog 只记主键和改动的列 |
| `innodb_max_dirty_pages_pct_lwm` | 30 | 脏页少于缓冲池 30% 时不主动预刷，同一页上的多次修改合成一次落盘 |

这台机器上「谁在写盘」的量法：`/proc/<pid>/io` 的 `write_bytes` 差值看进程，`performance_schema.file_summary_by_event_name`
和 `file_summary_by_instance` 差值看 MySQL 的 redo / 数据页 / binlog 和各张表，
`table_io_waits_summary_by_index_usage` 看哪些索引只写不读；Redis 用 `info persistence` 的 `rdb_saves`、
`aof_rewrites` 和 AOF 增量文件按「命令 + 键前缀」统计字节数。

## Octane / Swoole（`config/octane.php`）

- `swoole.options.max_request` / `task_max_request` = 10000：命令行默认 500 会让 worker 每十几秒就重新 boot 一次框架。
- `swoole.options.dispatch_mode` = 3（抢占模式，只投给空闲 worker）。默认 2 按连接的 fd 固定分配；生产约 94%
  的请求（含节点 UniProxy 流量）经中间件 xb-secure 的 5 条 keep-alive 长连接进来，于是只有约 5 个 worker
  在干活（2026-10-21 生产：60 秒采样前 5 个 worker 占 71% CPU，4 小时 52 次回收全在 11 个 worker 上）。
- `OperationTerminated` 用 `App\Listeners\Octane\RollBackLeakedTransactions` 代替 `DisconnectFromDatabases`：
  MySQL 连接跨请求复用（原来每个请求重连一次，约 48 次/秒），只在连接上还挂着未提交事务时回滚并断开、记 warning。
  日志里出现「transaction left open at end of operation」说明某个手写 `beginTransaction()` 的异常路径漏了
  `rollBack()`，应当修那段代码。

- `swoole.php_options` = `-d memory_limit=2G`（环境变量 `OCTANE_MEMORY_LIMIT` 可改）：镜像里没有 php.ini，默认 128M，
  而进程本身常驻六七十 MB。见下一节。

### 内存超限的进程（只回 503 的「坏进程」）

生产是 PHP 8.5 + Swoole 6.2。一次请求超过 `memory_limit` 后，这个 worker **不会退出**：PHP 8.5 把内存超限记成一个
要到请求收尾才清掉的状态，而 Swoole 常驻进程没有「请求收尾」，于是之后派给它的每个请求，Swoole 调 PHP 回调都直接失败，
由 Swoole 自己回一个没有任何头和正文的 `HTTP/1.1 503 Service Unavailable`。不执行 PHP，所以 `laravel.log`、
`swoole_http.log` 里什么都没有；Octane 的 60 秒超时清理也不管它（请求瞬间就结束了）。每超限一次就多一个坏进程，
48 个 worker 里坏 7 个就是约七分之一的请求 503，直到容器重启（现在有自动替换，见下）。

2026-12-10 的经过：收款码识别（`RefundQrScanner`）处理大图时超过 128M。13:20 起陆续出现坏进程（14:13 换镜像时
顺带清掉过一次），14:44～14:51 同一位用户反复重试又攒出 7 个，到 15:36 重启前约七分之一的请求 503：
管理后台的 JS 分片有的拿不到，页面白屏；支付回调、订阅、Chatwoot 身份接口也各有一部分 503。

怎么认：

- 入口（openresty）日志里 503 零星出现、比例稳定、和路径无关（连静态文件都有），而后端日志没有对应的报错。
- 容器里 `octane` worker 的 CPU 时间（`/proc/<pid>/stat` 第 14、15 列）隔 15 秒采两次：正常 worker 都在涨，坏进程一点不涨。
- 要抓是哪段代码超限：宿主机上对镜像里的 php 二进制挂 uprobe（bpftrace，`zend_error_zstr_at` 的消息和文件名参数），
  超限那一刻会打出 `Allowed memory size of … exhausted` 和文件、行号。

怎么处理：`docker compose up -d --no-deps --force-recreate web`（约 1 秒）清掉坏进程；然后修那段吃内存的代码。

自动替换（`App\Support\OctaneWorkerGuard`）：坏进程自己跑不了 PHP，只能由别的进程发现。每个 worker 在请求前后把
「pid、时间」写进 Swoole 共享表 `worker_heartbeat`（`config/octane.php` 的 `tables`），正常的 worker 每 10 秒顺手巡查一次：
过半 worker 的心跳在 20 秒内（说明流量足够轮到每个 worker），而某个 worker 已经 120 秒没动静、状态又是空闲，就 SIGKILL 掉它，
管理进程会重新拉起一个；同时写一条 warning 日志（`[octane-worker-guard]`）并给管理员推一条 Telegram（30 分钟内不重复）。
所以以后再有请求内存超限，影响是「约两分钟内 1/48 的请求 503」，不再是一直坏到有人重启。流量很小、轮转不过来时不判断。
不用 Octane 的 tick 做这件事：tick 的定时器挂在 0 号 worker 上，0 号自己坏了就没有 tick 了。
在临时容器里实测过（线上镜像，4 个 worker，故意让 0 号内存超限）：之后四分之一的请求 503，正好 120 秒后被 2 号换掉，503 消失。

怎么避免：已知吃内存的地方用 `App\Support\MemoryLimit::atLeast()` 先把上限抬够、做完改回去（Octane 里 `ini_set`
不随请求结束复原），并且尽量把用量本身压下来；不要指望「超了报个错、这次请求失败」。

## 部署注意

- 生产主机把 `config/horizon.php` 挂载进容器：改了仓库里的这份，部署时要同步主机上的那份，再重启
  `horizon` 容器（`docker compose up -d horizon`，Horizon 收到 SIGTERM 会等在跑的任务结束）。
- `v2_job_receipt` 由迁移 `2026_10_21_000001` 创建：先 `migrate --force` 再换镜像，旧 worker 不认识这张表也不会
  读它（只有新代码写）。
- 部署前后看 Horizon 仪表盘的 Wait Time 和 failed jobs（`/monitor`，或后台「系统 → 队列」），
  `redis-cli llen queues:traffic_fetch` 可以直接看积压。
