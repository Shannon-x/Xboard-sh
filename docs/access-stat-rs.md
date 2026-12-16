# 访问分析汇总的 Rust 试验版（tools/access-stat-rs）

访问分析汇总（`access-log:rollup`，见 [access-stat.md](access-stat.md)）的一个独立实现，用来回答三个问题：

1. 同样的输入，Rust 版和面板的增量汇总算出的 5 张表是不是一样；
2. 增量一轮、整天重算一天各快多少，CPU、内存、下载量各省多少；
3. 多维护一个程序、一种语言，省下来的值不值。

它**只写影子结果**（`<state_dir>/shadow/<日期>.json.gz`，格式和面板 shadow 模式写的一样），不连写库、不碰生产表；读面板库只要 `v2_access_log_file` 的 SELECT。停掉它对线上没有任何影响。比完由负责人决定要不要换；要换的话由面板调度调它、PHP 版留着当回退，并且最后只留一份汇总逻辑。

## 和面板的关系

- **逐条移植**：`src/acc.rs` 是 `AccessStatAccumulator`，`src/classify.rs` 是 `SiteClassifier` 和 `AbuseBatchScan::prefix()`，`src/php.rs` 是 PHP 的 `(int)` / `(float)` / `round()` / `mb_substr()`。各种上限、截断、并进「(other)」、提前并长尾，连并列时谁排前面都照 PHP 数组的先后来，所以同样的批次、同样的顺序喂，结果**逐行相同（连行的先后都一样）**。服务对照表编译时读 `tools/access-lake/services.csv`，和面板是同一份。
- **增量的记法也一样**（`src/engine.rs` 对应 `AccessStatIncremental`）：低水位 + 已处理集合、入库 10 分钟才推进低水位、下载失败重试 8 轮才算读不到、每轮写新的一代再切 `current`、没动过的节点硬链接、状态坏了自动整天重算、只留回看窗口（9 天）。喂的顺序同样是「先按轮、轮内按节点类型、节点、批次号」。
- **口径版本**：`engine::VERSION` 跟着面板的 `AccessStatRollup::VERSION`（现在都是 2）。
- **不同的只有存法和下载**：域名、来源 IP、网段、出站、节点第一次见到时编号（编号的先后就是 PHP 数组键的先后），用户集合用 roaring 位图；状态用 postcard 编码 + zstd 1 级压缩，存在自己的目录，不和面板的 `ACCESS_STAT_STATE_DIR` 共用文件。下载一直保持 `concurrency`（默认 64）个请求在路上，解压在后台线程，汇总在主线程，三件事同时进行。
- **四舍五入**按 PHP 8.4 以后的 `round()`（生产是 8.5）：不做「预舍入」。本机用 PHP 8.3 算的结果里，连接总时长 `seconds` 加起来恰好是 x.4999999… 的那几个用户会差 1 秒（8.3 把它当成 x.5 往上进）；`access-log:compare` 本来就把 seconds 差 1 秒当成舍入放过。

### 两边怎么保证一直对得上

`tools/access-stat-rs/tests/fixtures/parity/` 是一份两边共用的样本：6 个节点、分 3 轮到达的约 2 万行明细，故意带上各种边角（并列的流量、大小写和结尾的点、co.uk、IPv4 / IPv6 目标和来源、`[redacted]`、坏行、读不到的段、空批次、晚到的小号批次、扫了 2300 个高位端口的用户、60 个账号共用的出口），以及**面板算出的**期望结果（整天重算 / 三轮增量 × 不并长尾 / 提前并长尾，共 4 份）。

- 面板这边 `tests/Feature/AccessStatRustParityTest.php`：面板现在的汇总器必须还能一字不差地算出这 4 份期望结果。
- Rust 这边 `cargo test`：`tests/parity.rs` 用汇总器按同样的顺序喂，`tests/engine.rs` 走一遍真的增量流程（清单、下载、状态存取、三轮到达），结果都要和期望结果逐行相同。

**改了面板的汇总口径**，面板那个测试会失败。这时 Rust 版要跟着改，然后重新生成样本和期望结果再提交：

```bash
ACCESS_STAT_PARITY_REGENERATE=1 vendor/bin/phpunit --filter AccessStatRustParityTest
cd tools/access-stat-rs && cargo test
```

## 本机实测

同一份造的数据：一天 5760 个批次（60 个节点 × 96 批）、201.6 万行、5000 个用户、20 多万个站点，批次放在本机目录（没有网络往返，只比 CPU 和内存），4 核 2.1 GHz。

| | PHP（面板的汇总器） | Rust |
|---|---|---|
| 整天重算一天 | 28.7 秒，内存峰值 722 MB | 7.4 秒（其中汇总 5.7 秒），内存峰值 325 MB |
| 分 4 轮增量的最后一轮（喂 1440 个新批次） | 15.1 秒，状态写入 68.5 MB | 3.5 秒，状态写入 41.5 MB，内存峰值 314 MB |
| 结果 | 基准 | `access-log:compare` 通过；day / hour / rank / site_user 逐行相同，user 只有 3 行 seconds 差 1（上面说的 PHP 8.3 舍入） |

按线上一天 1.77 亿行（约 88 倍）粗估：Rust 整天重算一天约 10 分钟（汇总约 8 分钟，下载和它同时进行），PHP 现在是 67 分钟。增量一轮两边都是一两分钟的量级，Rust 能省的主要是读写状态和出结果的那几十秒。这些是本机数字，线上要以试跑记下的为准（每轮的输出里有等下载、汇总、读写状态、出结果各花了多久）。

## 怎么跑（试验期）

**要准备的**（都要负责人点头再做）：

1. 面板库的只读账号，只给这一张表：

   ```sql
   CREATE USER 'access_stat_ro'@'%' IDENTIFIED BY '…';
   GRANT SELECT ON xboard.v2_access_log_file TO 'access_stat_ro'@'%';
   ```

2. 访问记录那个桶的一把只读密钥（只要 `GetObject`，范围是 `access-logs/v1/`）。
3. CI（`.github/workflows/access-stat-rs.yml`）打的包 `access-stat-rs-linux-amd64.tar.gz`，解到 dn437 的 `/opt/access-stat-rs/`；配置照 `config.example.toml` 写到 `/etc/access-stat-rs/config.toml`（chmod 600）；状态目录 `/storage/access-stat-rs`。

**跑一轮**：放在独立的容器里，挂上面板的 docker 网络（连 MySQL 用容器名），限 CPU 和内存：

```bash
docker run --rm --name access-stat-rs --network 1panel-network --cpus 2 --memory 2g \
  -v /opt/access-stat-rs:/opt/access-stat-rs:ro \
  -v /etc/access-stat-rs:/etc/access-stat-rs:ro \
  -v /etc/ssl/certs:/etc/ssl/certs:ro \
  -v /storage/access-stat-rs:/storage/access-stat-rs \
  debian:bookworm-slim /opt/access-stat-rs/access-stat-rs run
```

试验期每 15 分钟跑一次（宿主机 cron 或 systemd timer），同一时间只会有一个在算（状态目录有锁，拿不到锁的那一轮直接跳过）。

**命令**

```bash
access-stat-rs run                              # 回看窗口里有新批次的日期（没有状态的只从今天开始跟）
access-stat-rs run --date 2026-12-15 --rebuild  # 删掉这天的状态从头算：测整天重算的速度
access-stat-rs run --json                       # 每天一行 JSON（耗时分解、下载量、状态写入量、内存峰值）
access-stat-rs status                           # 各日期的状态：第几代、批次数、低水位、待重试、状态大小
```

**和面板的增量汇总对比**（面板在 shadow 模式下跑满一天以后）：Rust 的影子结果拷进 scheduler 容器，用 `--base` 拿面板的影子结果当基准：

```bash
docker cp /storage/access-stat-rs/shadow/2026-12-15.json.gz index-scheduler-1:/tmp/rs-2026-12-15.json.gz
docker exec -w /www index-scheduler-1 php artisan access-log:compare --date=2026-12-15 \
  --base=/storage/access-stat/shadow/2026-12-15.json.gz --file=/tmp/rs-2026-12-15.json.gz
```

对比哪几天、看什么，和文档里定的一样：最大的一天 12-15（两边都 `--rebuild`）和影子跑满的一整天，两边都用「重建一天」和「增量」各跑一次；记耗时、CPU 秒、内存峰值、下载字节数，整理成一张表。

**停掉**：删掉 cron 那一行、`rm -rf /storage/access-stat-rs`，再删掉只读账号和那把密钥。不影响面板。
