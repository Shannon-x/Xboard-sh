//! 用本机目录当来源和归档，把合并、汇总、查询、清理整条路走一遍。

mod common;

use access_lake::archive;
use access_lake::compact;
use access_lake::layout;
use access_lake::output::Format;
use access_lake::report::{Lake, ReportKind, ReportOptions, UserView};
use access_lake::rollup;
use chrono::Days;
use common::*;
use serde_json::{Value, json};

const MIB: i64 = 1024 * 1024;

fn find<'a>(rows: &'a [Value], column: &str, value: &str) -> &'a Value {
    rows.iter()
        .find(|row| row[column] == value)
        .unwrap_or_else(|| panic!("no row with {column} = {value} in {rows:?}"))
}

#[test]
fn compacts_a_day_once_and_only_once() {
    let env = Env::new();
    let files = write_sample(&env.source_dir());
    // 一个带坏行的批次：坏行跳过，好行照收。
    let junk = encode(
        &[],
        &[
            "oops\tnot-a-row\n",
            "64\t1\t1.0\ttcp\tok.example.com\t443\t-\t192.0.2.1\t1\t2\t1\n",
            "64\t1\t1.0\tsctp\tbad.example.com\t443\t-\t192.0.2.1\t1\t2\t1\n",
        ],
    );
    write_raw(
        &env.source_dir(),
        day(),
        NODE_A,
        6,
        "a1b2c3-00000002",
        &junk,
    );
    // 不是批次的东西不碰。
    std::fs::write(
        env.source_dir().join(format!("v1/dt={}/README.txt", day())),
        "x",
    )
    .unwrap();

    let report = compact::compact_day(&env.ctx(), day(), false).unwrap();
    assert_eq!(report.part, Some(0));
    assert_eq!(report.new_files, files as u64 + 1);
    assert_eq!(report.rows, 10);
    assert_eq!(report.rejected, 2);
    assert_eq!(report.bad_files, 0);
    assert!(report.rollups_rebuilt);

    let archive_dir = env.archive_dir();
    assert!(archive_dir.join(layout::data_key(day(), 0)).is_file());
    assert!(archive_dir.join(layout::keys_key(day(), 0)).is_file());
    for rollup in rollup::ROLLUPS {
        assert!(
            archive_dir
                .join(layout::rollup_key(rollup.name, day()))
                .is_file(),
            "{}",
            rollup.name
        );
    }
    let manifests = archive::load_manifests(&env.archive, day()).unwrap();
    assert_eq!(manifests.len(), 1);
    let manifest = &manifests[0];
    assert_eq!((manifest.rows, manifest.conns, manifest.users), (10, 9, 5));
    assert_eq!(manifest.up, 1513 + 1);
    assert_eq!(manifest.down, (37 * MIB + 2567 + 2) as u64);
    assert_eq!(
        manifest.parquet_bytes,
        std::fs::metadata(archive_dir.join(layout::data_key(day(), 0)))
            .unwrap()
            .len()
    );
    let state = archive::load_rollup_state(&env.archive, day())
        .unwrap()
        .unwrap();
    assert_eq!((state.version, state.parts), (rollup::VERSION, 1));

    // 明细按用户、时间排好；时间按面板时区显示。
    let rows = env.query("SELECT user_id, started_at, seconds, network, host, port, outbound, source_ip, up, down, finished, node, hour, dt FROM access WHERE user_id <> 64 ORDER BY user_id, started_at");
    assert_eq!(rows.len(), 9);
    assert_eq!(
        rows[0],
        json!({"user_id": 7, "started_at": "2026-12-08 03:10:00", "seconds": 30.5, "network": "tcp",
               "host": "www.youtube.com", "port": 443, "outbound": "direct", "source_ip": "198.51.100.7",
               "up": 100, "down": 20 * MIB, "finished": true, "node": NODE_A, "hour": 3, "dt": "2026-12-08"})
    );
    assert_eq!(rows[5]["outbound"], "warp");
    let udp = find(&rows, "host", "149.154.167.51");
    assert_eq!(
        (&udp["network"], &udp["outbound"], &udp["node"]),
        (&json!("udp"), &Value::Null, &json!(NODE_B))
    );
    // 文件里真的是按用户排的，按人查时才能只读其中一小段。
    let path = archive_dir.join(layout::data_key(day(), 0));
    let physical = env.query(&format!(
        "SELECT string_agg(user_id::VARCHAR, ',' ORDER BY file_row_number) AS users, list(DISTINCT network ORDER BY network) AS networks \
         FROM read_parquet('{}', file_row_number = true)",
        path.display()
    ));
    assert_eq!(physical[0]["users"], "7,7,7,7,8,8,9,9,10,64");
    assert_eq!(physical[0]["networks"], "[tcp, udp]");

    // 再跑一遍什么都不做。
    let before = std::fs::metadata(archive_dir.join(layout::data_key(day(), 0)))
        .unwrap()
        .modified()
        .unwrap();
    let again = compact::compact_day(&env.ctx(), day(), false).unwrap();
    assert_eq!(
        (again.part, again.new_files, again.rollups_rebuilt),
        (None, 0, false)
    );
    assert_eq!(
        archive::load_manifests(&env.archive, day()).unwrap().len(),
        1
    );
    assert_eq!(
        std::fs::metadata(archive_dir.join(layout::data_key(day(), 0)))
            .unwrap()
            .modified()
            .unwrap(),
        before
    );
}

#[test]
fn rollups_match_the_sample() {
    let env = Env::new();
    write_sample(&env.source_dir());
    compact::compact_day(&env.ctx(), day(), false).unwrap();

    let total = env.query("SELECT * FROM day_total");
    assert_eq!(
        total[0],
        json!({"records": 9, "conns": 8, "users": 4, "up": 1513, "down": 37 * MIB + 2567, "hosts": 8, "sites": 7,
               "nodes": 2, "source_ips": 5, "dt": "2026-12-08"})
    );

    let sites = env.query("SELECT * FROM site_day");
    assert_eq!(sites.len(), 3);
    assert_eq!(
        find(&sites, "site", "youtube.com"),
        &json!({"site": "youtube.com", "sites": 1, "users": 2, "conns": 2, "up": 1110, "down": 20 * MIB + 2500,
                "silent": 0, "seconds": 31.5, "dt": "2026-12-08"})
    );
    // 只有一个用户，但流量过了门槛，单独留着。
    let video = find(&sites, "site", "googlevideo.com");
    assert_eq!(
        (&video["users"], &video["down"]),
        (&json!(1), &json!(17 * MIB))
    );
    // 其余五个站点都只有一个用户、流量很小，并成一行。
    assert_eq!(
        find(&sites, "site", "(other)"),
        &json!({"site": "(other)", "sites": 5, "users": 4, "conns": 5, "up": 353, "down": 67, "silent": 1,
                "seconds": 1215.6, "dt": "2026-12-08"})
    );

    let services = env.query("SELECT * FROM service_day");
    assert_eq!(
        find(&services, "service", "YouTube"),
        &json!({"service": "YouTube", "category": "视频", "sites": 2, "users": 2, "conns": 3, "up": 1160,
                "down": 37 * MIB + 2500, "dt": "2026-12-08"})
    );
    let telegram = find(&services, "service", "Telegram");
    assert_eq!(
        (&telegram["users"], &telegram["conns"], &telegram["up"]),
        (&json!(1), &json!(1), &json!(40))
    );
    let unsorted = find(&services, "service", "(未归类)");
    assert_eq!(
        (
            &unsorted["sites"],
            &unsorted["users"],
            &unsorted["conns"],
            &unsorted["up"],
            &unsorted["down"]
        ),
        (&json!(4), &json!(4), &json!(4), &json!(313), &json!(7))
    );

    let node_sites = env.query(&format!(
        "SELECT * FROM node_site_day WHERE node = '{NODE_B}' ORDER BY up + down DESC"
    ));
    assert_eq!(node_sites.len(), 4);
    assert_eq!(
        (
            &node_sites[0]["site"],
            &node_sites[0]["conns"],
            &node_sites[0]["down"]
        ),
        (&json!("youtube.com"), &json!(0), &json!(2000))
    );

    let outbounds = env.query("SELECT * FROM outbound_day ORDER BY node, outbound, network");
    assert_eq!(outbounds.len(), 4);
    assert_eq!(
        outbounds[0],
        json!({"node": NODE_B, "outbound": "-", "network": "udp", "users": 1, "conns": 1, "up": 40, "down": 60, "dt": "2026-12-08"})
    );
    assert_eq!(
        outbounds[1],
        json!({"node": NODE_B, "outbound": "direct", "network": "tcp", "users": 2, "conns": 2, "up": 1012, "down": 2005, "dt": "2026-12-08"})
    );
    assert_eq!(
        (
            &outbounds[2]["users"],
            &outbounds[2]["conns"],
            &outbounds[2]["up"]
        ),
        (&json!(3), &json!(4), &json!(161))
    );
    assert_eq!(outbounds[3]["outbound"], "warp");

    let hours = env.query("SELECT * FROM node_hour ORDER BY node, hour");
    assert_eq!(hours.len(), 5);
    let a4 = hours
        .iter()
        .find(|h| h["node"] == NODE_A && h["hour"] == 4)
        .unwrap();
    assert_eq!(
        (
            &a4["users"],
            &a4["conns"],
            &a4["udp_conns"],
            &a4["silent"],
            &a4["seconds"]
        ),
        (&json!(1), &json!(2), &json!(0), &json!(1), &json!(6.0))
    );
    let b4 = hours
        .iter()
        .find(|h| h["node"] == NODE_B && h["hour"] == 4)
        .unwrap();
    assert_eq!(
        (&b4["conns"], &b4["udp_conns"], &b4["silent"]),
        (&json!(2), &json!(1), &json!(0))
    );
    // 连了 20 分钟、最后一段下行为 0 的长连接不算无回应。
    let b5 = hours
        .iter()
        .find(|h| h["node"] == NODE_B && h["hour"] == 5)
        .unwrap();
    assert_eq!(
        (&b5["conns"], &b5["silent"], &b5["up"]),
        (&json!(1), &json!(0), &json!(1007))
    );

    // 时长分布：每格的上沿是 0.1 × 2^(bucket/4) 秒。1200 秒落在第 55 格（1158 到 1378 秒）。
    let durations = env.query(&format!(
        "SELECT bucket, conns FROM node_duration_day WHERE node = '{NODE_B}' ORDER BY bucket"
    ));
    assert_eq!(
        durations,
        vec![
            json!({"bucket": 10, "conns": 1}),
            json!({"bucket": 27, "conns": 1}),
            json!({"bucket": 55, "conns": 1})
        ]
    );
    assert_eq!(
        env.query("SELECT sum(conns) AS n FROM node_duration_day")[0]["n"],
        8
    );

    let by_hour = env.query("SELECT * FROM hour_day ORDER BY hour");
    assert_eq!(by_hour.len(), 4);
    assert_eq!(
        (
            &by_hour[1]["hour"],
            &by_hour[1]["users"],
            &by_hour[1]["conns"]
        ),
        (&json!(4), &json!(2), &json!(4))
    );

    let users = env.query("SELECT * FROM user_day ORDER BY user_id");
    assert_eq!(users.len(), 4);
    assert_eq!(
        users[0],
        json!({"user_id": 7, "conns": 3, "udp_conns": 0, "silent": 0, "up": 1157, "down": 37 * MIB + 2000,
               "seconds": 1232.5, "sites": 3, "hosts": 3, "ports": 1, "source_ips": 2, "source_nets": 2, "nodes": 2,
               "dt": "2026-12-08"})
    );
    assert_eq!(
        (
            &users[2]["user_id"],
            &users[2]["udp_conns"],
            &users[2]["source_nets"],
            &users[2]["ports"]
        ),
        (&json!(9), &json!(1), &json!(1), &json!(2))
    );

    let sources = env.query("SELECT * FROM source_day ORDER BY users DESC");
    assert_eq!(sources.len(), 2);
    assert_eq!(
        sources[0],
        json!({"net": "198.51.100.0/24", "nets": 1, "users": 3, "conns": 5, "up": 461, "down": 37 * MIB + 502, "dt": "2026-12-08"})
    );
    assert_eq!(
        (
            &sources[1]["net"],
            &sources[1]["nets"],
            &sources[1]["users"],
            &sources[1]["conns"]
        ),
        (&json!("(other)"), &json!(2), &json!(2), &json!(3))
    );

    let ports = env.query("SELECT * FROM port_day");
    assert_eq!(ports.len(), 1);
    assert_eq!(
        (
            &ports[0]["network"],
            &ports[0]["port"],
            &ports[0]["users"],
            &ports[0]["conns"]
        ),
        (&json!("tcp"), &json!(443), &json!(2), &json!(5))
    );
}

#[test]
fn site_and_net_rules() {
    let env = Env::new();
    write_sample(&env.source_dir());
    compact::compact_day(&env.ctx(), day(), false).unwrap();
    let cases = [
        ("www.google.com", "google.com"),
        ("google.com", "google.com"),
        ("localhost", "localhost"),
        ("a.b.shop.co.uk", "shop.co.uk"),
        ("x.y.z.com.cn", "z.com.cn"),
        ("foo.bar.io", "bar.io"),
        ("WWW.Example.COM", "example.com"),
        ("[redacted]", "[redacted]"),
        ("", "(empty)"),
        ("149.154.167.51", "149.154.167.0/24"),
        ("2001:db8:1:2::9", "2001:db8:1::/48"),
        ("2001:0DB8::5", "2001:db8:0::/48"),
        ("::1", "0:0:0::/48"),
        ("2001:db8:aa:bb:cc:dd:ee:ff", "2001:db8:aa::/48"),
        ("fe80::1%eth0", "fe80:0:0::/48"),
    ];
    for (host, site) in cases {
        let got = env.query(&format!("SELECT site_of('{host}') AS site"));
        assert_eq!(got[0]["site"], site, "{host}");
    }
}

#[test]
fn late_batches_become_another_part() {
    let env = Env::new();
    write_sample(&env.source_dir());
    compact::compact_day(&env.ctx(), day(), false).unwrap();
    let first = std::fs::read(env.archive_dir().join(layout::data_key(day(), 0))).unwrap();

    // 第二天夜里又到了一个属于这一天的批次（节点断线后补传）。
    let late = Row {
        user: 8,
        started: at(day(), 22, 0),
        seconds: "3.0",
        udp: false,
        host: "www.youtube.com",
        port: 443,
        outbound: "direct",
        source: "198.51.100.8",
        up: 1,
        down: 9,
        finished: true,
    };
    write_batch(
        &env.source_dir(),
        day(),
        NODE_A,
        22,
        "a1b2c3-00000009",
        &[late],
    );

    let report = compact::compact_day(&env.ctx(), day(), false).unwrap();
    assert_eq!(
        (report.part, report.new_files, report.rows),
        (Some(1), 1, 1)
    );
    // 第一份原样不动。
    assert_eq!(
        std::fs::read(env.archive_dir().join(layout::data_key(day(), 0))).unwrap(),
        first
    );
    assert_eq!(
        archive::load_rollup_state(&env.archive, day())
            .unwrap()
            .unwrap()
            .parts,
        2
    );

    let total = env.query("SELECT records, conns, users, up, down FROM day_total");
    assert_eq!(
        total[0],
        json!({"records": 10, "conns": 9, "users": 4, "up": 1514, "down": 37 * MIB + 2576})
    );
    let site = env.query("SELECT users, conns FROM site_day WHERE site = 'youtube.com'");
    assert_eq!(site[0], json!({"users": 2, "conns": 3}));
    assert_eq!(env.query("SELECT count(*) AS n FROM access")[0]["n"], 10);

    let third = compact::compact_day(&env.ctx(), day(), false).unwrap();
    assert_eq!((third.part, third.rollups_rebuilt), (None, false));
}

#[test]
fn unreadable_batches_are_skipped_and_remembered() {
    let env = Env::new();
    write_sample(&env.source_dir());
    let good = encode(&[sample_rows()[0].2.clone()], &[]);
    write_raw(
        &env.source_dir(),
        day(),
        NODE_B,
        7,
        "broken-00000001",
        &good[..good.len() / 2],
    );
    write_raw(&env.source_dir(), day(), NODE_B, 7, "empty-00000001", b"");

    let report = compact::compact_day(&env.ctx(), day(), false).unwrap();
    assert_eq!((report.rows, report.bad_files), (9, 1));
    let manifest = &archive::load_manifests(&env.archive, day()).unwrap()[0];
    assert_eq!(
        manifest.bad_files,
        vec![format!(
            "v1/dt={}/node={NODE_B}/hour=07/broken-00000001.tsv.gz",
            day()
        )]
    );
    assert_eq!(manifest.source_files, 7);

    // 坏批次记过了，下次不再反复重试。
    let again = compact::compact_day(&env.ctx(), day(), false).unwrap();
    assert_eq!(again.part, None);
}

#[test]
fn a_run_that_died_before_committing_is_redone() {
    let env = Env::new();
    write_sample(&env.source_dir());
    // 上次传完明细、还没写提交标记就死了：留下一个没人认的文件。
    let orphan = env.archive_dir().join(layout::data_key(day(), 0));
    std::fs::create_dir_all(orphan.parent().unwrap()).unwrap();
    std::fs::write(&orphan, b"not parquet").unwrap();

    // 没提交的明细查询时看不见。
    let lake = Lake::open(&env.cfg, &env.archive).unwrap();
    assert_eq!(lake.view("access", None).unwrap(), 0);
    drop(lake);

    let report = compact::compact_day(&env.ctx(), day(), false).unwrap();
    assert_eq!((report.part, report.rows), (Some(0), 9));
    assert_eq!(env.query("SELECT count(*) AS n FROM access")[0]["n"], 9);

    // 汇总没算完就死了：下次补上。
    std::fs::remove_file(env.archive_dir().join(layout::rollup_state_key(day()))).unwrap();
    std::fs::remove_file(
        env.archive_dir()
            .join(layout::rollup_key("site_day", day())),
    )
    .unwrap();
    let again = compact::compact_day(&env.ctx(), day(), false).unwrap();
    assert_eq!((again.part, again.rollups_rebuilt), (None, true));
    assert!(
        env.archive_dir()
            .join(layout::rollup_key("site_day", day()))
            .is_file()
    );
}

#[test]
fn reports_and_user_lookups() {
    let env = Env::new();
    write_sample(&env.source_dir());
    compact::compact_day(&env.ctx(), day(), false).unwrap();
    let lake = Lake::open(&env.cfg, &env.archive).unwrap();
    let opts = |by: Option<&str>, node: Option<&str>| ReportOptions {
        from: day(),
        to: day(),
        by: by.map(str::to_string),
        node: node.map(str::to_string),
        limit: 50,
    };
    let run = |kind, by, node| -> Vec<Value> {
        let mut out = Vec::new();
        lake.report(kind, &opts(by, node), Format::Json, &mut out)
            .unwrap();
        serde_json::from_slice(&out).unwrap()
    };

    let sites = run(ReportKind::Sites, None, None);
    assert_eq!(sites[0]["site"], "youtube.com");
    assert_eq!(sites[0]["users_per_day"], 2.0);
    assert_eq!(sites[0]["traffic"], 20 * MIB + 3610);
    let share: f64 = sites
        .iter()
        .map(|s| s["traffic_pct"].as_f64().unwrap())
        .sum();
    assert!((share - 100.0).abs() < 0.05, "{share}");
    assert_eq!(
        run(ReportKind::Sites, Some("users"), None)[0]["site"],
        "(other)"
    );
    assert_eq!(
        run(ReportKind::Sites, None, Some(NODE_B))[0]["site"],
        "youtube.com"
    );

    let services = run(ReportKind::Services, None, None);
    assert_eq!(
        (&services[0]["service"], &services[0]["category"]),
        (&json!("YouTube"), &json!("视频"))
    );

    let outbounds = run(ReportKind::Outbounds, Some("conns"), None);
    assert_eq!(
        (
            &outbounds[0]["outbound"],
            &outbounds[0]["conns"],
            &outbounds[0]["nodes"]
        ),
        (&json!("direct"), &json!(6), &json!(2))
    );
    assert_eq!(find(&outbounds, "outbound", "-")["udp_pct"], 100.0);

    let nodes = run(ReportKind::Nodes, Some("silent"), None);
    assert_eq!(nodes[0]["node"], NODE_A);
    assert_eq!(nodes[0]["silent_pct"], 20.0);
    assert_eq!(find(&nodes, "node", NODE_B)["udp_pct"], 33.3);
    // 时长的分位数是从分布估的，和真实值差不过一格（约 ±10%）：A 的中位数是 2.0 秒，B 是 10.0 秒。
    assert_eq!(
        (&nodes[0]["p50_seconds"], &nodes[0]["p90_seconds"]),
        (&json!(2.1), &json!(33.2))
    );
    let b = find(&nodes, "node", NODE_B);
    assert_eq!(
        (&b["p50_seconds"], &b["p90_seconds"], &b["avg_seconds"]),
        (&json!(9.9), &json!(1263.4), &json!(403.5))
    );

    assert_eq!(run(ReportKind::Hours, None, None).len(), 4);
    assert_eq!(run(ReportKind::Hours, None, Some(NODE_A)).len(), 3);
    assert_eq!(
        run(ReportKind::Days, None, None)[0]["traffic"],
        37 * MIB + 2567 + 1513
    );

    let users = run(ReportKind::Users, Some("sources"), None);
    assert_eq!(
        (
            &users[0]["user_id"],
            &users[0]["source_nets"],
            &users[0]["active_days"]
        ),
        (&json!(7), &json!(2), &json!(1))
    );
    assert_eq!(
        run(ReportKind::Sources, None, None)[0]["net"],
        "198.51.100.0/24"
    );
    assert_eq!(run(ReportKind::Ports, None, None)[0]["port"], 443);

    // 写错排序字段、在不支持的报表上指定节点，都给出能看懂的提示。
    let mut sink = Vec::new();
    let error = lake
        .report(
            ReportKind::Sites,
            &opts(Some("nope"), None),
            Format::Json,
            &mut sink,
        )
        .unwrap_err();
    assert!(
        error.to_string().contains("traffic、conns、users"),
        "{error}"
    );
    assert!(
        lake.report(
            ReportKind::Users,
            &opts(None, Some(NODE_A)),
            Format::Json,
            &mut sink
        )
        .is_err()
    );
    // 没有数据的日期。
    let empty = ReportOptions {
        from: day().succ_opt().unwrap(),
        to: day().succ_opt().unwrap(),
        by: None,
        node: None,
        limit: 5,
    };
    let error = lake
        .report(ReportKind::Sites, &empty, Format::Json, &mut sink)
        .unwrap_err();
    assert!(error.to_string().contains("没有汇总数据"), "{error}");

    let user = |view, host: Option<&str>, format| -> String {
        let mut out = Vec::new();
        lake.user(7, view, day(), day(), host, 100, format, &mut out)
            .unwrap();
        String::from_utf8(out).unwrap()
    };
    let detail = user(UserView::Detail, None, Format::Csv);
    let lines: Vec<&str> = detail.lines().collect();
    assert_eq!(lines.len(), 5);
    assert_eq!(
        lines[0],
        "started_at,seconds,network,host,port,outbound,source_ip,up,down,finished,node"
    );
    assert_eq!(
        lines[1],
        format!(
            "2026-12-08 03:10:00,30.5,tcp,www.youtube.com,443,direct,198.51.100.7,100,{},true,{NODE_A}",
            20 * MIB
        )
    );
    assert_eq!(
        user(UserView::Detail, Some("youtube"), Format::Csv)
            .lines()
            .count(),
        3
    );
    assert_eq!(
        user(UserView::Detail, Some("*.example.com"), Format::Csv)
            .lines()
            .count(),
        2
    );

    let by_site: Vec<Value> =
        serde_json::from_str(&user(UserView::Sites, None, Format::Json)).unwrap();
    assert_eq!(
        (
            &by_site[0]["site"],
            &by_site[0]["conns"],
            &by_site[0]["source_ips"]
        ),
        (&json!("youtube.com"), &json!(1), &json!(2))
    );
    assert_eq!(by_site[0]["first_seen"], "2026-12-08 03:10:00");
    let by_source: Vec<Value> =
        serde_json::from_str(&user(UserView::Sources, None, Format::Json)).unwrap();
    assert_eq!(
        (&by_source[0]["source_ip"], &by_source[0]["last_seen"]),
        (&json!("203.0.113.50"), &json!("2026-12-08 04:50:00"))
    );
    let by_day: Vec<Value> =
        serde_json::from_str(&user(UserView::Days, None, Format::Json)).unwrap();
    assert_eq!(
        (&by_day[0]["dt"], &by_day[0]["sites"]),
        (&json!("2026-12-08"), &json!(3))
    );

    let table = user(UserView::Detail, None, Format::Table);
    assert!(
        table.lines().next().unwrap().starts_with("开始时间"),
        "{table}"
    );
    assert!(table.contains("20.00 MiB"));
}

#[test]
fn prune_keeps_aggregates_longer_than_details() {
    let env = Env::with("retention_days = 30\nrollup_retention_days = 60\n");
    let today = compact::today(&env.cfg);
    let fresh = today.checked_sub_days(Days::new(29)).unwrap();
    let old = today.checked_sub_days(Days::new(31)).unwrap();
    let ancient = today.checked_sub_days(Days::new(61)).unwrap();
    let mut keys = Vec::new();
    for dt in [fresh, old, ancient] {
        keys.extend([
            layout::data_key(dt, 0),
            layout::keys_key(dt, 0),
            layout::manifest_key(dt, 0),
            layout::rollup_key("user_day", dt),
            layout::rollup_key("site_day", dt),
            layout::rollup_state_key(dt),
        ]);
    }
    for key in &keys {
        env.archive
            .put(key, bytes::Bytes::from_static(b"x"))
            .unwrap();
    }
    let left = |env: &Env| -> Vec<String> {
        ["access", "manifest", "rollup"]
            .iter()
            .flat_map(|d| env.archive.list(d).unwrap())
            .map(|e| e.key)
            .collect()
    };

    let dry = compact::prune(&env.ctx(), true).unwrap();
    assert_eq!((dry.detail.len(), dry.rollup.len(), dry.deleted), (8, 2, 0));
    assert_eq!(left(&env).len(), keys.len());

    let done = compact::prune(&env.ctx(), false).unwrap();
    assert_eq!(done.deleted, 10);
    let left = left(&env);
    assert_eq!(left.len(), 8);
    // 31 天前的：明细、清单、带用户 ID 的汇总都清了，不带用户 ID 的汇总还在。
    assert!(left.contains(&layout::rollup_key("site_day", old)));
    assert!(left.contains(&layout::rollup_state_key(old)));
    assert!(!left.contains(&layout::rollup_key("user_day", old)));
    assert!(!left.contains(&layout::data_key(old, 0)));
    assert!(!left.iter().any(|k| layout::dt_of(k) == Some(ancient)));
    assert_eq!(
        left.iter()
            .filter(|k| layout::dt_of(k) == Some(fresh))
            .count(),
        6
    );
}

#[test]
fn default_days_end_yesterday() {
    let env = Env::with("lookback_days = 3\n");
    let today = compact::today(&env.cfg);
    let days = compact::default_days(&env.cfg);
    assert_eq!(days.len(), 3);
    assert_eq!(days[2], today.pred_opt().unwrap());
    assert!(days.windows(2).all(|w| w[0] < w[1]));
}
