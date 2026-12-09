//! 把查询结果印成表格、CSV 或 JSON。
//!
//! CSV 和 JSON 用英文列名、原始数值，方便再加工；表格给人看，列名换成中文，
//! 字节数换成 GiB 这样的写法，百分比带上百分号。

use std::io::Write;

use anyhow::{Context, Result};
use chrono::{DateTime, NaiveDate};
use chrono_tz::Tz;
use duckdb::Connection;
use duckdb::arrow::datatypes::DataType;
use duckdb::types::{TimeUnit, ValueRef};
use unicode_width::UnicodeWidthStr;

#[derive(Debug, Clone, Copy, PartialEq, Eq, clap::ValueEnum)]
pub enum Format {
    Table,
    Csv,
    Json,
}

#[derive(Debug, Clone, PartialEq)]
pub enum Cell {
    Null,
    Bool(bool),
    Int(i128),
    Float(f64),
    Text(String),
}

#[derive(Debug, Clone, Default, PartialEq)]
pub struct Table {
    pub columns: Vec<String>,
    pub rows: Vec<Vec<Cell>>,
}

impl Table {
    pub fn new(columns: &[&str]) -> Self {
        Self {
            columns: columns.iter().map(|c| c.to_string()).collect(),
            rows: Vec::new(),
        }
    }
}

/// 跑一条查询并印出来，返回行数。CSV 和 JSON 边读边写，结果再大也不占内存。
pub fn run_query(
    conn: &Connection,
    sql: &str,
    tz: Tz,
    format: Format,
    out: &mut dyn Write,
) -> Result<u64> {
    let mut stmt = conn.prepare(sql)?;
    let mut rows = stmt.query([])?;
    let (columns, with_zone) = {
        let stmt = rows.as_ref().context("查询没有返回结果集")?;
        let columns = stmt.column_names();
        let with_zone: Vec<bool> = (0..columns.len())
            .map(|i| matches!(stmt.column_type(i), DataType::Timestamp(_, Some(_))))
            .collect();
        (columns, with_zone)
    };

    let mut count = 0u64;
    let mut table = Table {
        columns: columns.clone(),
        rows: Vec::new(),
    };
    if format != Format::Table {
        write_header(&columns, format, out)?;
    }
    while let Some(row) = rows.next()? {
        let cells: Vec<Cell> = (0..columns.len())
            .map(|i| row.get_ref(i).map(|value| cell_of(value, with_zone[i], tz)))
            .collect::<duckdb::Result<_>>()?;
        match format {
            Format::Table => table.rows.push(cells),
            _ => write_row(&columns, &cells, format, count == 0, out)?,
        }
        count += 1;
    }
    match format {
        Format::Table => write_table(&table, out)?,
        _ => write_footer(format, out)?,
    }
    Ok(count)
}

pub fn print(table: &Table, format: Format, out: &mut dyn Write) -> Result<()> {
    match format {
        Format::Table => write_table(table, out),
        _ => {
            write_header(&table.columns, format, out)?;
            for (index, row) in table.rows.iter().enumerate() {
                write_row(&table.columns, row, format, index == 0, out)?;
            }
            write_footer(format, out)
        }
    }
}

fn cell_of(value: ValueRef<'_>, with_zone: bool, tz: Tz) -> Cell {
    match value {
        ValueRef::Null => Cell::Null,
        ValueRef::Boolean(v) => Cell::Bool(v),
        ValueRef::TinyInt(v) => Cell::Int(v.into()),
        ValueRef::SmallInt(v) => Cell::Int(v.into()),
        ValueRef::Int(v) => Cell::Int(v.into()),
        ValueRef::BigInt(v) => Cell::Int(v.into()),
        ValueRef::HugeInt(v) => Cell::Int(v),
        ValueRef::UTinyInt(v) => Cell::Int(v.into()),
        ValueRef::USmallInt(v) => Cell::Int(v.into()),
        ValueRef::UInt(v) => Cell::Int(v.into()),
        ValueRef::UBigInt(v) => Cell::Int(v.into()),
        ValueRef::Float(v) => Cell::Float(v.into()),
        ValueRef::Double(v) => Cell::Float(v),
        ValueRef::Decimal(v) => v
            .to_string()
            .parse()
            .map(Cell::Float)
            .unwrap_or_else(|_| Cell::Text(v.to_string())),
        ValueRef::Text(bytes) => Cell::Text(String::from_utf8_lossy(bytes).into_owned()),
        ValueRef::Timestamp(unit, value) => Cell::Text(timestamp(unit, value, with_zone, tz)),
        ValueRef::Date32(days) => Cell::Text(
            NaiveDate::from_num_days_from_ce_opt(days.saturating_add(719_163))
                .map(|d| d.to_string())
                .unwrap_or_else(|| days.to_string()),
        ),
        other => Cell::Text(format!("{other:?}")),
    }
}

fn timestamp(unit: TimeUnit, value: i64, with_zone: bool, tz: Tz) -> String {
    let micros = match unit {
        TimeUnit::Second => value.saturating_mul(1_000_000),
        TimeUnit::Millisecond => value.saturating_mul(1_000),
        TimeUnit::Microsecond => value,
        TimeUnit::Nanosecond => value / 1_000,
    };
    match DateTime::from_timestamp_micros(micros) {
        Some(utc) if with_zone => utc
            .with_timezone(&tz)
            .format("%Y-%m-%d %H:%M:%S")
            .to_string(),
        Some(utc) => utc.format("%Y-%m-%d %H:%M:%S").to_string(),
        None => value.to_string(),
    }
}

fn write_header(columns: &[String], format: Format, out: &mut dyn Write) -> Result<()> {
    match format {
        Format::Csv => writeln!(
            out,
            "{}",
            columns
                .iter()
                .map(|c| csv_field(c))
                .collect::<Vec<_>>()
                .join(",")
        )?,
        Format::Json => write!(out, "[")?,
        Format::Table => {}
    }
    Ok(())
}

fn write_row(
    columns: &[String],
    cells: &[Cell],
    format: Format,
    first: bool,
    out: &mut dyn Write,
) -> Result<()> {
    match format {
        Format::Csv => {
            let fields: Vec<String> = cells
                .iter()
                .map(|cell| match cell {
                    Cell::Null => String::new(),
                    Cell::Bool(v) => v.to_string(),
                    Cell::Int(v) => v.to_string(),
                    Cell::Float(v) => float_plain(*v),
                    Cell::Text(v) => csv_field(v),
                })
                .collect();
            writeln!(out, "{}", fields.join(","))?;
        }
        Format::Json => {
            let mut object = serde_json::Map::with_capacity(columns.len());
            for (name, cell) in columns.iter().zip(cells) {
                let value = match cell {
                    Cell::Null => serde_json::Value::Null,
                    Cell::Bool(v) => (*v).into(),
                    Cell::Int(v) => match i64::try_from(*v) {
                        Ok(n) => n.into(),
                        Err(_) => v.to_string().into(),
                    },
                    Cell::Float(v) => {
                        serde_json::Number::from_f64(*v).map_or(serde_json::Value::Null, Into::into)
                    }
                    Cell::Text(v) => v.as_str().into(),
                };
                object.insert(name.clone(), value);
            }
            write!(
                out,
                "{}\n  {}",
                if first { "" } else { "," },
                serde_json::Value::Object(object)
            )?;
        }
        Format::Table => {}
    }
    Ok(())
}

fn write_footer(format: Format, out: &mut dyn Write) -> Result<()> {
    if format == Format::Json {
        writeln!(out, "\n]")?;
    }
    Ok(())
}

fn csv_field(value: &str) -> String {
    if value.contains([',', '"', '\n', '\r']) {
        format!("\"{}\"", value.replace('"', "\"\""))
    } else {
        value.to_string()
    }
}

fn float_plain(value: f64) -> String {
    if value.fract() == 0.0 && value.abs() < 1e15 {
        format!("{value:.0}")
    } else {
        value.to_string()
    }
}

fn write_table(table: &Table, out: &mut dyn Write) -> Result<()> {
    if table.rows.is_empty() {
        writeln!(out, "（没有数据）")?;
        return Ok(());
    }
    let headers: Vec<String> = table.columns.iter().map(|c| title(c).to_string()).collect();
    let body: Vec<Vec<String>> = table
        .rows
        .iter()
        .map(|row| {
            row.iter()
                .zip(&table.columns)
                .map(|(cell, column)| pretty(cell, column))
                .collect()
        })
        .collect();
    let right: Vec<bool> = (0..table.columns.len())
        .map(|i| {
            table
                .rows
                .iter()
                .all(|row| !matches!(row[i], Cell::Text(_) | Cell::Bool(_)))
        })
        .collect();
    let widths: Vec<usize> = (0..headers.len())
        .map(|i| {
            body.iter()
                .map(|row| row[i].width())
                .chain([headers[i].width()])
                .max()
                .unwrap_or(0)
        })
        .collect();

    let line = |cells: &[String]| -> String {
        let padded: Vec<String> = cells
            .iter()
            .enumerate()
            .map(|(i, cell)| {
                let pad = " ".repeat(widths[i].saturating_sub(cell.width()));
                if right[i] {
                    format!("{pad}{cell}")
                } else {
                    format!("{cell}{pad}")
                }
            })
            .collect();
        padded.join("  ").trim_end().to_string()
    };
    writeln!(out, "{}", line(&headers))?;
    writeln!(
        out,
        "{}",
        widths
            .iter()
            .map(|w| "-".repeat(*w))
            .collect::<Vec<_>>()
            .join("  ")
    )?;
    for row in &body {
        writeln!(out, "{}", line(row))?;
    }
    Ok(())
}

fn pretty(cell: &Cell, column: &str) -> String {
    match cell {
        Cell::Null => "-".to_string(),
        Cell::Bool(true) => "是".to_string(),
        Cell::Bool(false) => "否".to_string(),
        Cell::Text(v) => v.clone(),
        Cell::Int(v) if is_bytes(column) => human_bytes(*v as f64),
        Cell::Float(v) if is_bytes(column) => human_bytes(*v),
        Cell::Int(v) if is_id(column) => v.to_string(),
        Cell::Int(v) => thousands(*v),
        Cell::Float(v) if column.ends_with("_pct") => format!("{v:.1}%"),
        Cell::Float(v) => grouped(*v),
    }
}

/// 一位小数，整数部分带千位分隔。
fn grouped(value: f64) -> String {
    let text = format!("{:.1}", value.abs());
    let (whole, frac) = text.split_once('.').unwrap_or((&text, "0"));
    let whole = whole
        .parse::<i128>()
        .map(thousands)
        .unwrap_or_else(|_| whole.to_string());
    format!("{}{whole}.{frac}", if value < 0.0 { "-" } else { "" })
}

fn is_bytes(column: &str) -> bool {
    matches!(column, "up" | "down" | "traffic")
        || column.ends_with("_bytes")
        || column.starts_with("traffic_per")
}

fn is_id(column: &str) -> bool {
    matches!(column, "user_id" | "port" | "hour" | "part")
}

pub fn human_bytes(value: f64) -> String {
    const UNITS: [&str; 5] = ["B", "KiB", "MiB", "GiB", "TiB"];
    let mut value = value;
    let mut unit = 0;
    while value.abs() >= 1024.0 && unit < UNITS.len() - 1 {
        value /= 1024.0;
        unit += 1;
    }
    if unit == 0 {
        format!("{value:.0} B")
    } else {
        format!("{value:.2} {}", UNITS[unit])
    }
}

pub fn thousands(value: i128) -> String {
    let digits = value.unsigned_abs().to_string();
    let mut out = String::with_capacity(digits.len() + digits.len() / 3 + 1);
    for (i, ch) in digits.chars().enumerate() {
        if i > 0 && (digits.len() - i).is_multiple_of(3) {
            out.push(',');
        }
        out.push(ch);
    }
    if value < 0 { format!("-{out}") } else { out }
}

fn title(column: &str) -> &str {
    match column {
        "dt" => "日期",
        "site" => "站点",
        "service" => "服务",
        "category" => "类别",
        "users" => "用户数",
        "users_per_day" => "日均用户",
        "users_peak" => "单日最多用户",
        "users_peak_hour" => "单小时最多用户",
        "conns" => "连接数",
        "conns_per_day" => "日均连接",
        "records" => "记录数",
        "up" => "上行",
        "down" => "下行",
        "traffic" => "流量",
        "traffic_per_day" => "日均流量",
        "traffic_pct" => "流量占比",
        "silent" => "无回应连接",
        "silent_pct" => "无回应占比",
        "udp_pct" => "UDP 占比",
        "outbound" => "出站",
        "network" => "协议",
        "node" => "节点",
        "nodes" => "节点数",
        "hour" => "小时",
        "user_id" => "用户 ID",
        "sites" => "站点数",
        "hosts" => "域名数",
        "ports" => "端口数",
        "source_ips" => "来源 IP 数",
        "source_nets" => "来源网段数",
        "net" => "来源网段",
        "nets" => "网段数",
        "port" => "端口",
        "p50_seconds" => "时长中位数(秒)",
        "p90_seconds" => "时长 90 分位(秒)",
        "avg_seconds" => "平均时长(秒)",
        "active_days" => "活跃天数",
        "started_at" => "开始时间",
        "seconds" => "时长(秒)",
        "host" => "目标",
        "source_ip" => "来源 IP",
        "finished" => "已结束",
        "first_seen" => "最早",
        "last_seen" => "最晚",
        "parts" => "份数",
        "rows" => "行数",
        "files" => "批次数",
        "raw_bytes" => "原始批次",
        "parquet_bytes" => "Parquet",
        "rejected" => "跳过的行",
        "bad_files" => "坏批次",
        "rollup" => "汇总",
        "pending" => "待合并批次",
        other => other,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn sample() -> Table {
        Table {
            columns: vec![
                "site".into(),
                "conns".into(),
                "traffic".into(),
                "traffic_pct".into(),
                "user_id".into(),
            ],
            rows: vec![
                vec![
                    Cell::Text("example.com".into()),
                    Cell::Int(1234567),
                    Cell::Int(3 << 30),
                    Cell::Float(61.25),
                    Cell::Int(10001),
                ],
                vec![
                    Cell::Text("a,\"b\"".into()),
                    Cell::Int(5),
                    Cell::Int(900),
                    Cell::Null,
                    Cell::Int(7),
                ],
            ],
        }
    }

    fn render(format: Format) -> String {
        let mut out = Vec::new();
        print(&sample(), format, &mut out).unwrap();
        String::from_utf8(out).unwrap()
    }

    #[test]
    fn table_is_for_people() {
        let text = render(Format::Table);
        let lines: Vec<&str> = text.lines().collect();
        assert!(lines[0].starts_with("站点"));
        assert!(lines[0].contains("流量占比"));
        assert!(lines[2].contains("1,234,567"));
        assert!(lines[2].contains("3.00 GiB"));
        assert!(lines[2].contains("61.2%") || lines[2].contains("61.3%"));
        assert!(lines[2].ends_with("10001"));
        assert!(lines[3].contains("900 B"));
    }

    #[test]
    fn csv_and_json_keep_raw_values() {
        let csv = render(Format::Csv);
        assert_eq!(
            csv.lines().next().unwrap(),
            "site,conns,traffic,traffic_pct,user_id"
        );
        assert!(csv.contains("example.com,1234567,3221225472,61.25,10001"));
        assert!(csv.contains("\"a,\"\"b\"\"\",5,900,,7"));

        let json: serde_json::Value = serde_json::from_str(&render(Format::Json)).unwrap();
        assert_eq!(json[0]["traffic"], 3221225472i64);
        assert_eq!(json[1]["traffic_pct"], serde_json::Value::Null);
        assert_eq!(json[1]["site"], "a,\"b\"");
    }

    #[test]
    fn empty_results() {
        let empty = Table::new(&["site"]);
        let mut out = Vec::new();
        print(&empty, Format::Table, &mut out).unwrap();
        assert_eq!(String::from_utf8(out).unwrap(), "（没有数据）\n");
        let mut out = Vec::new();
        print(&empty, Format::Json, &mut out).unwrap();
        assert_eq!(String::from_utf8(out).unwrap().trim(), "[\n]");
    }

    #[test]
    fn number_helpers() {
        assert_eq!(thousands(0), "0");
        assert_eq!(thousands(-1234), "-1,234");
        assert_eq!(thousands(1_000_000), "1,000,000");
        assert_eq!(grouped(29207.04), "29,207.0");
        assert_eq!(grouped(-0.26), "-0.3");
        assert_eq!(grouped(999.95), "1,000.0");
        assert_eq!(human_bytes(1023.0), "1023 B");
        assert_eq!(human_bytes(1536.0), "1.50 KiB");
    }
}
