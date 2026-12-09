# 用真实的 V2bX 客户端核对面板

线上大多数节点还是 Go 版 V2bX。面板给节点的接口只要有一个字段换了类型（比如端口从数字变成字符串），
V2bX 解析就会失败：拉不到配置的节点起不来，拉不到用户的节点没人能连。这种改动在 PHP 这边的测试里是看不出来的，
因为 PHP 不在乎 `443` 和 `"443"` 的区别，Go 在乎。

所以这里不模仿 V2bX，而是直接用它自己的面板客户端（`github.com/Shannon-x/V2bX` 的 `api/panel` 包，版本锁在 `go.mod`）
去连一个真的面板：

1. `run.sh` 迁移出一个空库，`panel.php seed` 放进 8 个节点（VLESS REALITY、VLESS WS + 加密 + 证书配置、VMess、Trojan、
   Shadowsocks 2022、Hysteria2、TUIC、AnyTLS）、一组路由规则和 7 个用户（3 个该下发，4 个不该：过期、封禁、流量用完、不在权限组）。
2. 起面板（`php artisan serve`，缓存和在线设备用真的 Redis）。
3. `main.go` 对每个节点做 V2bX 平时做的事：拉配置、拉用户（各拉两次，第二次必须得到「没变」）、报流量、报在线设备、
   读设备数；令牌不对、类型不对、不存在的节点必须什么都拿不到。
4. V2bX 解析出来的结果和 `expected.json` 逐字比对。
5. `panel.php billed` 核对库里记下的流量：按节点倍率入账，V2bX 连报两次相同的数字要记两笔。

## 运行

需要 PHP（含 redis 扩展）、`redis-server` 和 Go（`go.mod` 里写的版本，本机较旧时 Go 会自己下载）。

```bash
composer install
tests/v2bx-client/run.sh
```

不动现有的库和 Redis：默认用临时的 sqlite 文件和自己起的临时 Redis。CI（`compatibility.yml` 的 `v2bx-client`）用 MySQL 8.4 跑，和线上一样。

## 比对不上时

先看 `diff`：`-` 是 V2bX 以前读到的，`+` 是现在读到的。

- 不是有意的：改动影响到了 V2bX，改回去。
- 有意的（比如新加了一个 V2bX 认识的字段）：确认线上在跑的 V2bX 版本读了没问题，然后

  ```bash
  UPDATE_EXPECTED=1 tests/v2bx-client/run.sh
  ```

  把 `expected.json` 的变化和代码一起提交，审查的人就能看到节点那边会有什么不同。

V2bX 解析直接报错（`cannot unmarshal string into Go struct field ...`）时没有 `diff`，报错里写着是哪个字段。

## 换 V2bX 版本

线上节点升级 V2bX 之后，把 `go.mod` 里 `replace` 那一行的版本号改成新的，`cd tests/v2bx-client && GOEXPERIMENT=jsonv2 go mod tidy`，再跑一遍。
