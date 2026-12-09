# 访问数据的整合分析（access-lake）

[用户访问记录](access-log.md)把每条连接的明细按批存进 S3，适合「查某个用户某几天访问了什么」，不适合回答「全站流量都去了哪、哪个出站占多少、哪个节点连接质量差」这类问题：一天十几万个小文件，谁也没法直接算。

`tools/access-lake` 是一个独立的小工具（Rust + DuckDB），每天夜里把前一天的批次合成一份 Parquet 传到归档桶，同时算出十一张每日汇总；要看报表或查明细时再临时启动，查完就退出，平时不占内存。它不在面板进程里，也不连面板的数据库。

只有装了访问记录功能、有批次进来的面板才用得上它。面板、节点、V2bX 的上报都不需要为它改任何东西。

## 数据流

```
节点 ──批次──> 面板 ──原样──> 来源：S3 前缀 access-logs/v1/dt=…/node=…/hour=…/*.tsv.gz
                                  │  （面板的明细查询和滥用预警继续读这里）
                                  ▼  每晚 03:40，access-lake nightly
                    下载前一天的新批次到本机 → DuckDB 排序、校验 → 一份 Parquet
                                  │
                                  ▼
          归档：S3 前缀 access-lake/
            access/dt=…/part-0000.parquet        明细，按用户、时间排序
            manifest/dt=…/part-0000.json         提交标记和当天的统计
            manifest/dt=…/part-0000.keys.parquet 这一份合进了哪些批次
            rollup/<汇总名>/dt=…/data.parquet     十一张每日汇总
                                  ▲
                                  │  按需：access-lake report / user / sql
                    DuckDB 经 httpfs 直接读桶里的 Parquet，只取用得到的那几段
```

来源和归档可以是同一个桶的两个前缀，也可以是两家不同的存储；两边也都可以写成本机目录（见 `config.example.toml`）。

### 为什么归档只增不改

Wasabi 这类存储对「不满 90 天就删掉或覆盖的对象」照样收满 90 天的存储费。所以这个工具对归档里的明细只增不改：

- 一天的批次合成一份 `part-0000.parquet`，传上去以后不再碰它。
- 之后才到的批次（节点断线后补传，面板最多接受迟到 8 天的）另成一份 `part-0001`、`part-0002`……，不回头重写第一份。
- 每晚回看 9 天（`lookback_days`），哪天多了新批次就给哪天加一份，并把那天的汇总重算一遍。汇总文件很小，覆盖它们的代价可以忽略。
- 哪些批次已经合过，记在 `manifest/` 里，不靠「合完就删原始批次」来防重复。**这个工具从不删除、也不修改来源里的任何东西**，原始批次留多久仍由面板后台的「保留天数」和桶上的生命周期规则决定。

面板后台的保留天数不要设得比 3 天短：夜间任务偶尔失败时要靠第二天重试，原始批次得还在。

## 安装

GitHub 上 `access-lake` 这个工作流每次都会打一个包 `access-lake-linux-amd64.tar.gz`（在工作流运行页面的 Artifacts 里），里面是程序、DuckDB 官方的 `libduckdb.so`、安装脚本、定时器和配置样例。在跑面板的那台服务器上：

```bash
tar xzf access-lake-linux-amd64.tar.gz
cd access-lake
sudo ./install.sh                       # 装到 /opt/access-lake，配置样例放到 /etc/access-lake/config.toml
sudo nano /etc/access-lake/config.toml  # 填桶名、密钥、前缀
sudo access-lake check                  # 检查配置、两边存储的读写、DuckDB 和 httpfs 扩展
sudo access-lake compact                # 手动合并一次回看窗口里的日期
sudo access-lake status
sudo systemctl enable --now access-lake.timer
```

要求：x86-64 的 Linux，glibc 2.35 或更新（Ubuntu 22.04 起）。不需要 Python、Docker 或别的运行环境。第一次查询归档在 S3 上的数据时，DuckDB 会从 `extensions.duckdb.org` 下载 httpfs 扩展（约 20 MB，存在工作目录里）；服务器连不上那个地址时，在别处下载好，用配置里的 `httpfs_extension` 指过去。

升级就是换个新包再跑一次 `install.sh`，配置不会被动。卸载：`systemctl disable --now access-lake.timer`，删掉 `/opt/access-lake`、`/etc/access-lake`、`/var/lib/access-lake` 和两个 systemd 单元文件。归档桶里的数据不受影响。

### 配置

`/etc/access-lake/config.toml`，只让 root 读（里面有密钥）。

| 项 | 默认 | 说明 |
|---|---|---|
| `timezone` | `Asia/Shanghai` | **必须和面板的时区一致**，面板按它给批次分日 |
| `work_dir` | `/var/lib/access-lake` | 下载的批次、排序的临时文件、最近几天明细的本机副本、审计记录 |
| `lookback_days` | `9` | 每晚回看几天，1 到 60 |
| `retention_days` | `90` | 明细、清单、带用户 ID 的汇总留几天 |
| `rollup_retention_days` | `400` | 不带用户 ID 的汇总留几天 |
| `memory_limit` | `4GB` | DuckDB 最多用多少内存，超出时用临时文件 |
| `threads` | `4` | DuckDB 用几个线程 |
| `transfers` | `16` | 同时下载几个批次 |
| `services_file` | 自带 | 站点到服务的对照表 |
| `audit_log` | `<work_dir>/audit.log` | 审计记录 |
| `httpfs_extension` | 空 | 离线安装 httpfs 扩展用 |
| `[archive]` | | `endpoint`、`region`、`bucket`、`prefix`、`access_key`、`secret_key`、`path_style`；或者只写 `path` 用本机目录 |
| `[source]` | | 同上。和归档同一个桶时只写 `prefix`，其余沿用 `[archive]` |

归档用的密钥需要对归档前缀可读、可写、可删，对来源前缀只读就够。两个前缀不能相同，也不能一个套着另一个。

改了 `work_dir`，或者把归档、来源写成本机目录时，记得同步改 `/etc/systemd/system/access-lake.service` 里的 `ReadWritePaths`。

## 命令

```bash
access-lake nightly                       # 定时器每晚跑的：合并 + 补算汇总 + 清理过期
access-lake compact [--date 2026-12-08]   # 手动合并；不带日期就是回看窗口里的每一天
access-lake rollup --from 2026-12-01 --to 2026-12-08   # 只重算汇总
access-lake prune [--dry-run]             # 清理过了保留期的对象
access-lake status [--days 30]            # 每天合并了多少、汇总算没算
access-lake check                         # 自检
```

### 报表

报表只读汇总，一次几十毫秒到几百毫秒。日期参数通用：`--date` 看一天，`--from/--to` 看一段，`--days N` 看最近 N 天，都不写就是最近 7 天（不含今天）。`--format table|csv|json`，默认是给人看的表格。

| 命令 | 看什么 | `--by` 可选 |
|---|---|---|
| `access-lake report days` | 每天的用户数、连接数、流量、站点数 | |
| `access-lake report sites` | 目标站排行：日均用户、连接、流量占比、无回应占比。加 `--node vless-12` 只看一个节点 | `traffic` `conns` `users` |
| `access-lake report services` | 按服务归类（YouTube、Telegram……）的排行 | `traffic` `conns` `users` |
| `access-lake report outbounds` | 各出站的连接数、UDP 占比、流量占比。可加 `--node` | `traffic` `conns` |
| `access-lake report nodes` | 各节点的连接质量：无回应占比、连接时长的中位数和 90 分位、流量 | `traffic` `conns` `silent` |
| `access-lake report hours` | 一天里各小时的平均用户、连接、流量。可加 `--node` | |
| `access-lake report users` | 用户排行：流量、连接、访问站点数、来源网段数 | `traffic` `conns` `sites` `sources` `silent` |
| `access-lake report sources` | 来源网段排行：哪些 /24、/48 上有多个账号 | `users` `traffic` `conns` |
| `access-lake report ports` | 目标端口排行 | `traffic` `conns` `users` |

### 查一个用户

```bash
access-lake user 12345 --from 2026-12-01 --to 2026-12-08                 # 逐条连接
access-lake user 12345 --days 30 --view sites                            # 按站点归并
access-lake user 12345 --days 30 --view sources                          # 按来源 IP 归并：账号有没有被多处使用
access-lake user 12345 --days 90 --view days                             # 每天的小计
access-lake user 12345 --date 2026-12-08 --host '*.example.com' --format csv --out /root/u12345.csv --note "工单 5521"
```

明细按用户排序存放，查一个用户只读文件里属于他的那几段，不用把整天的数据下载下来。日期指的是上报日（见下面的口径）。默认最多 1,000 行，`--limit` 可以放大。

### 任意 SQL

```bash
access-lake sql "SELECT site_of(host) AS site, count(DISTINCT user_id) AS users FROM access WHERE dt = '2026-12-08' AND port = 25 GROUP BY 1 ORDER BY 2 DESC LIMIT 20"
```

能用的表：明细 `access`，以及十一张汇总 `day_total`、`site_day`、`service_day`、`node_site_day`、`outbound_day`、`node_hour`、`node_duration_day`、`hour_day`、`user_day`、`source_day`、`port_day`。每张表都多一列 `dt`（日期）。扫明细时记得带上 `dt` 的范围，否则会把保留期内的全部明细读一遍。可用的宏：`site_of(host)` 把域名或 IP 归并成站点，`net_of(ip)` 把地址归并成 /24 或 /48。

### 审计

`user`、`sql` 和 `report users` 会查到具体的人，每次执行都往 `audit_log` 追加一行 JSON：时间、操作的系统账号（用 sudo 时记原账号）、命令和参数、返回了多少行、`--note` 里写的原因。文件权限是 600。其它报表不含用户 ID，不记。

## 表结构和口径

明细 `access`：

| 列 | 类型 | 说明 |
|---|---|---|
| `user_id` | BIGINT | |
| `started_at` | TIMESTAMPTZ | 连接开始的时间 |
| `seconds` | DECIMAL(9,1) | 到这一行为止连接持续了多久 |
| `network` | VARCHAR | `tcp` / `udp` |
| `host`、`port` | VARCHAR、INTEGER | 目标 |
| `outbound` | VARCHAR | 出站名，没有时为空 |
| `source_ip` | VARCHAR | 客户端地址 |
| `up`、`down` | BIGINT | 字节数；`finished = false` 的行是长连接的中途上报，记的是增量 |
| `finished` | BOOLEAN | 这一行是不是连接结束时记的 |
| `node`、`hour` | VARCHAR、UTINYINT | 上报的节点（`类型-编号`）和所属小时 |

口径：

- **一天**指批次所属的那一天（面板时区），也就是流量上报的那天，和面板自己的流量统计一致。跨零点的长连接，开始时间可能在前一天。
- **连接数**只数 `finished` 的行；**流量**把中途上报的增量也加进来，所以同一条长连接不会被数成多条连接，流量也不会漏。
- **无回应**：连上以后一个字节都没收到就结束的 TCP 连接（时长不到 10 分钟的才算）。占比高说明目标站不通、被目标站拒绝，或者这个出口被封。访问记录里只有连上的连接，连不上的看不到。
- **站点**：域名按最后两段归并（`a.b.example.com` → `example.com`），国家域名下的通用二级域按三段（`a.shop.co.uk` → `shop.co.uk`）；IPv4 归到 /24，IPv6 归到 /48。这是粗略的规则，没有用公共后缀表，`foo.github.io` 会并进 `github.io`。
- **长尾**：`site_day` 里只有一个用户、当天流量又不到 16 MiB 的站点并成一行 `(other)`，`source_day` 同理。这样单个用户的冷门去向不会出现在全站排行里，表也小得多。要查它们就查明细。`node_site_day` 每个节点只留流量最大的 200 个站点。`port_day` 只留有 2 个以上用户、20 条以上连接或 16 MiB 以上流量的端口。
- **多天的用户数**：汇总里的用户数是每天去重后的数。看多天时报表给「日均用户」和「单日最多用户」，不是这段时间里去重后的总人数。
- **连接时长的分位数**：`node_duration_day` 把每个节点当天结束的连接按时长分桶（时长每翻一倍分 4 个桶），节点报表里的中位数和 90 分位是从桶里读出来的，和真实值最多差一成。没有直接对明细算分位数，是因为几千万行一起算要几十 GB 的临时空间。
- **服务**：按 `services.csv` 把站点归到服务，对不上的归 `(未归类)`。对照表是一份粗略的起步清单，可以自己增删；改完只影响之后合并的日期，要让以前的日期也按新表算，跑 `access-lake rollup --from … --to …`。

## 失败了会怎样

每一步都可以重跑，重跑不会产生重复数据：

- **某一天合并失败**（网络、磁盘、存储出错）：这一天什么都不算数，其它天照常处理；`nightly` 以非零状态退出，`systemctl status access-lake` 和日志里能看到原因。下次运行会重试，已经下载好的批次不用重下。
- **明细传上去了、提交标记还没写就中断**：那份 Parquet 没人认，查询看不到它；下次运行会用同一个文件名重传并提交。
- **提交了、汇总没算完就中断**：下次运行发现汇总和明细对不上，补算。
- **批次里有读不出来的行**：跳过这些行，行数记在清单和 `status` 的「跳过的行」里。
- **整个批次文件损坏**：跳过这个批次，名字记在清单的 `bad_files` 里，不会每晚反复重试。
- **同时启动了两个**：后启动的那个直接退出。只读的命令（报表、查询、status）不受影响。

写出 Parquet 以后会读回来核对行数和上下行字节数，再核对批次清单里的行数之和，对不上就不上传。

## 费用和资源

按 Wasabi 的按量价（2026 年 7 月起所有区域 7.99 美元/TB/月，最低按 1 TB 计费，对象不满 90 天删除照收 90 天，不足 4 KB 的对象按 4 KB 计，不收请求费，下载量不超过存储量时不收流量费）：

- 归档每天多十几个对象：1 份明细、2 个清单文件、11 张汇总和 1 个状态文件。
- 明细的大小见下面的实测。满量（每天约 6,000 万条）每天不到 1 GB，留 90 天在 100 GB 以内。
- 原始批次如果也放在 Wasabi，满量约 2 GB/天；面板后台设 30 天删除，账单上仍按 90 天算，约 180 GB。
- 两项加起来远低于 1 TB 的最低计费线。已经在为这个桶付最低月费的话，这部分不会让账单变多。
- 每晚下载的量等于当天的原始批次（满量约 2 GB），按需查询只读用得到的片段，都远小于存储量。

服务器上的占用（云端 4 核机器实测，合成数据）：

| | 600 万条 / 1.7 万个批次 | 6,000 万条 / 17 万个批次 |
|---|---|---|
| 合并一天的用时 | 15 秒 | 3 分 44 秒 |
| CPU 时间 | 51 秒 | 11 分 49 秒 |
| 内存峰值 | 1.7 GiB | 4.3 GiB |
| 工作目录磁盘峰值 | 没量 | 9.1 GiB |
| 原始批次（gzip） | 203 MiB | 1.98 GiB |
| 合成的 Parquet | 88 MiB（原始的 43%） | 852 MiB（原始的 42%） |
| 十一张汇总合计 | 3 MiB | 6 MiB |
| 一张报表 | 0.1 到 0.2 秒，约 100 MiB 内存 | 0.1 到 0.8 秒，60 到 110 MiB 内存 |
| 按用户查明细 | 0.2 到 0.4 秒 | 0.1 到 0.2 秒；把一个重度用户当天的 41 万条导出成 CSV 用 0.9 秒、205 MiB 内存 |
| 用 SQL 把一天的明细整个扫一遍 | 没量 | 3.4 秒（`host LIKE` 过滤再去重计数） |

两组都是来源和归档在本机目录时量的；来源在 S3 时要再加上下载当天批次的时间和约 2 GB 磁盘。内存峰值比 `memory_limit` 的 4 GB 略高，是因为 DuckDB 有一部分内存不归这个上限管，systemd 单元里的 8 GB 上限留了余量。

合成数据的域名是随机生成的，比真实流量难压缩（原始批次每条约 35 字节，生产上实测是 20 字节左右）；真实数据上 Parquet 应该更小，但没有实测过。夜间任务在 systemd 里以最低优先级运行，限 4 个核、8 GB 内存；其余时间这个工具不在运行。

工作目录的磁盘占用：合并时是「当天的原始批次（来源在 S3 时）+ DuckDB 临时库 + 输出的 Parquet」，满量时峰值约 12 GB；合并完只留最近 `lookback_days + 1` 天明细的本机副本（归档在 S3 时才留，用来给迟到批次补算汇总，丢了会自动从桶里取回），满量约 9 GB。所以工作目录所在的盘留 30 GB 空余比较稳妥。

## 和面板自带功能的关系

- 后台「用户访问记录」里的明细查询、导出，以及滥用预警的扫描，继续读原始批次，行为不变。
- 面板的保留天数只管原始批次；Parquet 留多久由这里的 `retention_days` 决定。两处都要写进服务条款里告知的保留期，按较长的那个说。
- 这个工具目前只有命令行。后台页面要用这些数字时，读归档里的汇总 Parquet 即可（文件小、格式稳定），不需要再扫明细。

## 开发

```bash
cd tools/access-lake
DUCKDB_DOWNLOAD_LIB=1 cargo test          # 自动下载官方 libduckdb.so 并动态链接
DUCKDB_DOWNLOAD_LIB=1 cargo build --release
```

- 默认动态链接 DuckDB 官方发布的库，构建只要一两分钟，而且和官方的 httpfs 扩展保证对得上。程序在自己所在的目录里找 `libduckdb.so`，所以两个文件要放在一起。
- `--features bundled` 是把 DuckDB 源码编进程序（单个文件，首次构建要几十分钟）。这种构建没有测过加载官方 httpfs 扩展，归档在 S3 时不建议用。
- `tests/end_to_end.rs`、`tests/cli.rs` 用本机目录当来源和归档，造面板格式的批次，核对每张汇总的每个数字。`tests/s3.rs` 走 S3 的整条路，需要一个 S3 兼容的服务，设了 `ACCESS_LAKE_TEST_S3_ENDPOINT` 和 `ACCESS_LAKE_TEST_S3_BUCKET` 才跑（CI 里起了一个 moto）。
- 改了 `src/rollup.rs` 里任何一条汇总的口径，把 `VERSION` 加一：夜间任务会把回看窗口里的日期按新口径重算，更早的日期用 `access-lake rollup` 手动重算。
- 升级 DuckDB 就是改 `Cargo.toml` 里 `duckdb` 的版本（`1.20001.0` 对应 DuckDB 2.0.1）；CI 打包时会校验 `libduckdb.so` 的 SHA-256，要一起更新。
