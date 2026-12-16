//! 和 PHP 一样地把明细里的字段转成数。面板（`AccessStatAccumulator`）用 `(int)` / `(float)` 转换，
//! 节点写的虽然都是规整的数字，这里还是照 PHP 的规则来，免得两边对同一行读出不同的数。

/// PHP 认的前导空白：空格、`\t`、`\n`、`\r`、`\v`、`\f`。
fn skip_space(s: &[u8]) -> &[u8] {
    let start = s
        .iter()
        .position(|c| !matches!(c, b' ' | b'\t' | b'\n' | b'\r' | 0x0b | 0x0c))
        .unwrap_or(s.len());
    &s[start..]
}

/// 开头那段数字：`[+-]digits[.digits][(e|E)[+-]digits]`。返回（这段的长度，是不是只有整数部分）。
fn numeric_prefix(s: &[u8]) -> (usize, bool) {
    let mut i = 0;
    if matches!(s.first(), Some(b'+' | b'-')) {
        i += 1;
    }
    let int_start = i;
    while i < s.len() && s[i].is_ascii_digit() {
        i += 1;
    }
    let int_digits = i - int_start;
    let mut frac_digits = 0;
    let mut integer = true;
    if i < s.len() && s[i] == b'.' {
        let mut j = i + 1;
        while j < s.len() && s[j].is_ascii_digit() {
            j += 1;
        }
        frac_digits = j - i - 1;
        if int_digits > 0 || frac_digits > 0 {
            i = j;
            integer = false;
        }
    }
    if int_digits == 0 && frac_digits == 0 {
        return (0, true);
    }
    if i < s.len() && matches!(s[i], b'e' | b'E') {
        let mut j = i + 1;
        if j < s.len() && matches!(s[j], b'+' | b'-') {
            j += 1;
        }
        let exp_start = j;
        while j < s.len() && s[j].is_ascii_digit() {
            j += 1;
        }
        if j > exp_start {
            i = j;
            integer = false;
        }
    }
    (i, integer)
}

/// PHP 的 `(int) $string`：前导空白、开头的数字，后面的杂字忽略；整数溢出按上下限截，非有限的浮点是 0。
pub fn int(s: &[u8]) -> i64 {
    let s = skip_space(s);
    let (len, integer) = numeric_prefix(s);
    if len == 0 {
        return 0;
    }
    // 只有 ASCII 数字和符号，一定是合法的 UTF-8
    let text = std::str::from_utf8(&s[..len]).unwrap_or("0");
    if integer && let Ok(v) = text.parse::<i64>() {
        return v;
    }
    let d: f64 = text.parse().unwrap_or(0.0);
    if !d.is_finite() {
        return 0;
    }
    // `as` 按上下限截断、向零取整，和 PHP 的 zend_dval_to_lval_cap 一样
    d as i64
}

/// PHP 的 `(float) $string`。
pub fn float(s: &[u8]) -> f64 {
    let s = skip_space(s);
    let (len, _) = numeric_prefix(s);
    if len == 0 {
        return 0.0;
    }
    std::str::from_utf8(&s[..len])
        .ok()
        .and_then(|t| t.parse().ok())
        .unwrap_or(0.0)
}

/// PHP 的 `round($x)`（取整、一半时远离零），再 `(int)`。
pub fn round_int(x: f64) -> i64 {
    if !x.is_finite() {
        return 0;
    }
    x.round() as i64
}

/// PHP 的 `mb_substr($s, 0, $n)`（UTF-8，按字符数）。
pub fn truncate_chars(s: &str, n: usize) -> String {
    match s.char_indices().nth(n) {
        Some((at, _)) => s[..at].to_string(),
        None => s.to_string(),
    }
}

/// 字节转成字符串：合法的 UTF-8 原样，不合法的字节换成 U+FFFD（PHP 那边写 JSON 时会直接失败，实际不会出现）。
pub fn text(bytes: &[u8]) -> String {
    String::from_utf8_lossy(bytes).into_owned()
}

#[cfg(test)]
mod tests {
    use super::*;

    /// 期望值是在 PHP 8.3 上跑 `(int)` / `(float)` 得到的。
    #[test]
    fn casts_match_php() {
        let cases: &[(&str, i64, f64)] = &[
            (" 1.5", 1, 1.5),
            ("1.5abc", 1, 1.5),
            (".5", 0, 0.5),
            ("5.", 5, 5.0),
            ("1e3", 1000, 1000.0),
            ("1e", 1, 1.0),
            ("-0", 0, 0.0),
            ("abc", 0, 0.0),
            ("", 0, 0.0),
            ("  12", 12, 12.0),
            ("12  ", 12, 12.0),
            ("+3", 3, 3.0),
            ("0x1A", 0, 0.0),
            ("inf", 0, 0.0),
            ("NAN", 0, 0.0),
            ("1_000", 1, 1.0),
            ("\t7", 7, 7.0),
            ("\n8", 8, 8.0),
            ("\u{b}9", 9, 9.0),
            ("\u{c}10", 10, 10.0),
            ("007", 7, 7.0),
            ("-12.9", -12, -12.9),
            ("9223372036854775808", i64::MAX, 9.223372036854776e18),
            ("-9223372036854775809", i64::MIN, -9.223372036854776e18),
            ("1e400", 0, f64::INFINITY),
            ("4.9e-324", 0, 5e-324),
            ("0.1", 0, 0.1),
        ];
        for (input, i, f) in cases {
            assert_eq!(int(input.as_bytes()), *i, "(int) {input:?}");
            assert_eq!(float(input.as_bytes()), *f, "(float) {input:?}");
        }
    }

    #[test]
    fn rounding() {
        assert_eq!(round_int(2.5), 3);
        assert_eq!(round_int(-2.5), -3);
        assert_eq!(round_int(2.4999), 2);
    }

    #[test]
    fn truncates_by_characters() {
        assert_eq!(truncate_chars("日本語abc", 4), "日本語a");
        assert_eq!(truncate_chars("ab", 5), "ab");
    }
}
