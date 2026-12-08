# 用户自助注销账号

用户在网站「设置」里自己注销账号。注销不是直接删掉整条记录，而是：

**申请 → 冷静期 → 期满自动执行（证据存档 + 匿名化）→ 保留期满自动清除**

全程不需要管理员确认。功能默认关闭，在后台「账号注销」页打开。

## 流程

| 阶段 | 状态 | 发生什么 |
|---|---|---|
| 申请 | `pending` | 用户输入密码或邮箱验证码确认，勾选同意注销须知（有余额 / 佣金时还要确认作废）。套餐、流量、增值组立刻清空，自动续费和按量自动补充关掉，订阅链接返回 403，节点不再下发。申请前的状态存进 `freeze_snapshot`。 |
| 冷静期 | `pending` | 默认 7 天。账号还能登录，但面板只放行注销进度、撤回、个人信息和退出登录，其余接口返回 **423**（不用 401 / 403，前端遇到那两个会清掉登录态，用户就没法撤回了）。 |
| 撤回 | `cancelled` | 用户登录后撤回：套餐照申请前原样恢复，订阅链接和 UUID 没换过，客户端不用重新导入。到期时间不顺延。冷静期里后台改过这个账号的套餐时不拿旧快照覆盖（记 `restore_skipped`）。 |
| 执行 | `completed` | 冷静期满由 `account:process-deletions`（每小时第 17 分）自动执行：先整理证据存档，再匿名化账号。 |
| 清除 | `purged` | 存档保留期满（默认 3 年）自动清除：匿名账号连同订单、工单等原始记录按后台「删除用户」的删法删掉，存档里的邮箱、IP、证据清空，只留日期。撤回过的申请记录过了保留期整行删除。 |

## 什么时候不能申请

| 代码 | 原因 |
|---|---|
| `disabled` | 功能没开 |
| `staff_account` | 管理员 / 客服账号 |
| `banned` | 已被封禁 |
| `refund_in_progress` | 有自助退款在处理 |
| `unpaid_order` | 有待支付的订单或充值单 |
| `order_processing` | 有订单正在开通 |
| `withdrawal_in_progress` | 有佣金提现在处理 |

执行时在锁内再查一遍（冷静期里后台可能替他开单、改成管理员）。拦下的这一轮不执行，下一轮再看，原因记在 `meta.last_skip`，后台列表上能看到。

## 余额和佣金

注销时**作废**：申请时确认框里写明金额，用户必须勾选确认才能提交（`meta.forfeit_confirmed` 记下当时的金额）。执行时余额清零并记一笔余额流水（类型 `account_deleted`），佣金余额清零；两项金额都记在存档的 `forfeited_balance` / `forfeited_commission`。有余额的用户可以在冷静期之前先用掉或提现。

## 匿名化做了什么

`v2_user` 这一行**留着**（订单、工单、退款单在保留期内仍挂在它下面，财务统计不变），能认出是谁的字段换掉：

- 邮箱改成 `deleted-<id>@account-deleted.invalid`，释放唯一约束：**可以用同一邮箱重新注册**
- 密码、订阅令牌、UUID 换成随机值；Telegram 解绑；登录会话、AI 助手令牌与授权全部注销
- `banned = 1`、`account_deleted_at` 记下注销时间；后台用户列表把它显示成「已注销」，编辑接口拒绝
- 他的邀请码作废（留墓碑，外流的邀请链接不会被别人抢注），被他邀请的人不再给他返佣；他自己的邀请人不动
- 保存的提现收款地址、到货提醒删掉；没关的工单关掉（内容留在原表里作证据）

付款异常自动封号满 180 天删号（`payment:purge-banned`）不再处理自助注销过的账号，它们按注销存档的保留期清除。

## 证据存档（`v2_account_deletion.evidence`）

- 账号：原邮箱（明文，另存一列可搜）、注册 / 最后登录时间、Telegram ID、邀请人、注册用的邀请码、管理员备注、作废的余额与佣金、申请前的套餐和到期时间、累计用量
- 申请：时间、IP、User-Agent、验证方式、同意的注销须知版本、注销原因
- 订单（含支付方式、网关流水号 `callback_no`）、充值单、自助退款单、工单（标题、消息数）、佣金提现、付款异常处置记录、收据 / 账单 / 退款凭证编号

每类最多 500 条。流量明细不存，只存累计用量。申请那一刻的规则（冷静期、保留期）记在 `meta.rules`。

## 用同一邮箱重新注册

允许。开关 `account_deletion_rejoin_no_newbie`（默认开）打开时，新账号不享受新人福利：

- 注册不送试用套餐
- 没有被邀请人首单折扣
- 「仅限新用户」的礼品卡不能兑换
- 「每人限用 N 次」的优惠券、自助退款的每人次数上限，把这个邮箱以前注销掉的账号一起算

以存档里的原邮箱为准，保留期满存档清除后就和新用户一样。关掉开关就完全当新用户。

## 设置（后台「账号注销」页）

| 键 | 默认 | 说明 |
|---|---|---|
| `account_deletion_enable` | 0 | 总开关。关着时设置页不显示注销入口，服务条款不显示注销条款 |
| `account_deletion_cooling_days` | 7 | 冷静期（0–90 天）。0 = 下一次定时任务（一小时内）就执行 |
| `account_deletion_retention_days` | 1095 | 存档保留期（30–3650 天）。按用户提交申请时的值算，之后改设置不影响已提交的申请 |
| `account_deletion_rejoin_no_newbie` | 1 | 重新注册不享受新人福利 |

公共配置 `/guest/comm/config` 在开着时带上 `account_deletion_cooling_days`、`account_deletion_retention_days`、`account_deletion_rejoin_no_newbie`，前台服务条款里的数字从这里取。

## 接口

用户端（四条都登记进 sufe-middleware-rs 的路径表）：

- `GET /api/v1/user/account-deletion/status`：规则、能否申请（`blockers`）、会作废的余额 / 佣金、进行中的申请
- `POST /api/v1/user/account-deletion/send-code`：给账号邮箱发 6 位验证码（5 分钟有效，60 秒冷却，每天 10 次）
- `POST /api/v1/user/account-deletion/apply`：`method`（`password` / `email_code`）、`password` 或 `email_code`、`agree_terms`、`confirm_forfeit`、`terms_version`、`reason`、`reason_text`。密码每小时错 5 次锁定
- `POST /api/v1/user/account-deletion/cancel`：撤回

`/user/info` 多一个 `deletion_due_at`：有值时前端只显示注销进度和撤回。

后台：`/account-deletion/fetch`（`status`、`keyword` 按原邮箱 / 用户 ID 搜）、`/stats`、`/detail`（含存档）、`/config`、`/config/save`。只读，没有执行 / 撤回按钮。

## 邮件

交易类邮件（不受通知偏好影响），都用 `notify` 模板：申请受理（写明执行时间和怎么撤回）、已撤回、已注销（发到原邮箱，写明存档保留到哪天）。
