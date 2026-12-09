#!/usr/bin/env bash
# 把 access-lake 装到 /opt/access-lake，并装上每晚运行的定时器。
# 在解压出来的发布目录里以 root 运行：sudo ./install.sh
# 重复运行是升级：换程序和定时器，不动 /etc/access-lake 里的配置。
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "请用 root 运行：sudo $0" >&2
    exit 1
fi

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
prefix=/opt/access-lake
etc=/etc/access-lake
state=/var/lib/access-lake

for file in access-lake libduckdb.so; do
    if [[ ! -f "$here/$file" ]]; then
        echo "这个目录里没有 $file。请在解压出来的发布目录里运行。" >&2
        exit 1
    fi
done

install -d -m 0755 "$prefix"
install -d -m 0700 "$etc" "$state"
# 先写到旁边再改名：正在跑的任务不会读到半个文件。
for file in access-lake libduckdb.so; do
    install -m 0755 "$here/$file" "$prefix/.$file.new"
    mv -f "$prefix/.$file.new" "$prefix/$file"
done
install -m 0644 "$here/services.csv" "$prefix/services.csv"
install -m 0644 "$here/config.example.toml" "$prefix/config.example.toml"
ln -sf "$prefix/access-lake" /usr/local/bin/access-lake

if [[ ! -f "$etc/config.toml" ]]; then
    install -m 0600 "$here/config.example.toml" "$etc/config.toml"
    echo "已放好配置样例：$etc/config.toml，填上桶名和密钥。"
fi

install -m 0644 "$here/systemd/access-lake.service" /etc/systemd/system/access-lake.service
install -m 0644 "$here/systemd/access-lake.timer" /etc/systemd/system/access-lake.timer
systemctl daemon-reload

cat <<MSG

装好了：$("$prefix/access-lake" --version)

接下来：
  1. 编辑 $etc/config.toml
  2. access-lake check                         检查配置、两边存储和 DuckDB
  3. access-lake compact                       手动合并一次，看看结果
  4. systemctl enable --now access-lake.timer  打开每晚的定时任务

定时器现在的状态：$(systemctl is-enabled access-lake.timer 2>/dev/null || true)
MSG
