# 自助退款（限时全额退款）

用户付款后在限定时间内、用量不超过阈值，可以在订单页申请全额退款。申请先过一段冷静期，之后订单号推送到支付商所在的 Telegram 群，支付商原路退款后在群里点确认（也可以在后台「自助退款」页处理），全程有邮件通知和 Stripe 式的退款凭证。

功能默认关闭。开通快照从这次更新部署起就开始记（与开关无关），所以只有**部署之后开通的订单**能自助退款，更早的订单没有快照，仍由客服人工处理。

## 流程

| 步骤 | 谁 | 结果 |
|---|---|---|
| 申请 | 用户（订单页） | 退款单 `pending`；套餐立刻停用，账户回到这张订单开通前；发「已收到退款申请」邮件（写明撤销的截止时间）。这时只有后台看得到 |
| 撤销 | 用户（冷静期内，且还没被认领） | `cancelled`；套餐照申请前恢复；可以重新申请。支付商从头到尾没见过这张单 |
| 交群 | 系统（冷静期 `refund_cancel_minutes` 到点） | 仍是 `pending`，写入 `locked_at`；机器人把卡片发到群里。**从这一刻起用户不能再撤销** |
| 认领 | 群里的人或后台 | `processing`，卡片写上处理人。冷静期内在后台认领同样立刻关闭用户的撤销 |
| 完成 | 群里的人或后台（钱已经原路退回之后点确认） | `refunded`；订单改为已取消（保留网关交易号）；余额抵扣的部分退回余额；该单佣金作废或扣回；发「退款已完成」邮件，附退款凭证 PDF |
| 拒绝 | 只能在后台（选理由或自己写） | `rejected`；套餐照申请前恢复；发「退款申请未通过」邮件；这张订单不能再申请。已经在群里的卡片改成「已撤回，不用退款」 |

网关实付的钱由支付商（或你自己在商户后台）原路退回，面板不调网关的退款接口（各家易支付没有统一的退款 API）。「完成」的含义是「钱已经退了」。

### 撤销和退款互斥

「用户撤销了申请，钱却照退」是纯损失：钱没了，套餐还在。所以这两件事在任何时刻只允许其中一件发生：

- 支付商看到订单号就可能去退款，所以订单号只在撤销通道关闭之后才发到群里。冷静期内的申请机器人查不到、也点不了（`RefundRequest::forGroup()`）。
- 用户的撤销只在冷静期内、且还没被认领时有效（`RefundRequest::canCancel()`）；过了就拿到 `cancel_locked`。
- 「确认已退款」只在撤销通道关闭之后才接受；冷静期内想提前处理要先认领，否则拿到 `claim_first`。
- 交群（`RefundService::lockDue()`）和撤销抢同一把行锁：卡在最后一秒的撤销先拿到锁，这张单就是 `cancelled`，不会交出去。

冷静期设为 0 表示提交即发群、用户不能撤销；前端会在确认框里照实写。

### 群里只有付款信息

群是发给支付商的。机器人拿到的卡片（`RefundPresenter::groupCard()`）只有：退款单号、订单号、网关交易号、支付方式、要退的金额、订单实付金额、付款时间、谁在处理、退款流水号。**套餐名、周期、用量、用户邮箱、退款原因、拒绝理由、佣金、核验结论一律不下发**，不是机器人不显示，而是接口就不给。

相应地：

- 纯余额支付的订单（没有网关实付）不进群，只在后台处理，确认后钱回到用户余额；
- 群里不能拒绝，拒绝是商户自己的决定；
- 退款规则和统计只给面板管理员，机器人只在私聊里回。

处理期间用户不能下新单（`OrderService::createFromRequest` 会拒绝），否则新订单会开通在已停用的账户上。

## 资格

`RefundEligibility::check()`，全部满足才能申请：

- 功能已打开；订单是已完成的**新购**（可在设置里把续费也放开）。套餐变更、流量重置、流量加购、按量套餐、后台手工开通的订单不支持自助退款；
- 实付金额大于 0，且在付款后 `refund_window_hours` 小时内；
- 付款之后的已用流量不超过 `refund_traffic_limit_mb`；
- 账户没被封禁；没有另一笔处理中的退款；已退款次数没到 `refund_max_per_user`；
- 这张订单之后没有别的订单（未支付的要先取消，已生效的不能退）；
- 这笔付款在网关核验里没有异常。

**用量怎么算**：订单开通时记下那一刻的 `u + d`（`v2_order_open_state.traffic_baseline`）和最新一条流量重置记录的 id；之后的用量 = 现在的 `u + d` − 基线，开通后发生过的重置把重置前的量加回来。与用户在面板里看到的已用流量同口径（含节点倍率）。

**账户怎么恢复**：同一张表还存了开通前的用户状态（套餐、到期日、额度、已用、重置日…）。申请时照它恢复（付款后用掉的流量记到已用里），同时把申请前的状态存进退款单的 `freeze_snapshot`；拒绝 / 撤销时照 `freeze_snapshot` 恢复。

## 设置

后台「自助退款」页，或面板管理员私聊机器人发 `/settings`（只开放规则部分；群里不回）。全部存于 `v2_settings`。

| 键 | 默认 | 说明 |
|---|---|---|
| `refund_enable` | 0 | 总开关 |
| `refund_window_hours` | 48 | 付款后多少小时内可申请 |
| `refund_traffic_limit_mb` | 1024 | 已用流量上限（MB），0 表示一点没用才能退 |
| `refund_order_types` | `[1]` | 1 新购、2 续费 |
| `refund_max_per_user` | 1 | 每个用户最多成功退款几次，0 不限 |
| `refund_fee_refundable` | 1 | 支付手续费是否一并退 |
| `refund_cancel_minutes` | 10 | 冷静期：提交后多少分钟内用户可以撤销，期间不发群。0 表示提交即发、不能撤销 |
| `refund_remind_hours` | 6 | 交到群里多久没处理催办一次，0 不催 |
| `refund_operator_tg_ids` | 空 | 群里可以点按钮的人（支付商客服）的 Telegram ID，逗号分隔 |
| `refund_tg_chat_id` / `refund_tg_thread_id` | 空 | 通知群（和话题）。群里发 `/bind` 自动写入 |
| `refund_bot_token` | 空 | 机器人接口密钥，后台生成，明文只显示一次 |

谁能在群里点「我来处理」和「已退款」：面板里绑定了 Telegram 的管理员 / 客服账号，加上 `refund_operator_tg_ids` 里列出的 ID（支付商的客服填在这里）。看规则、看统计、改设置、绑定通知群只有面板管理员能做。权限由后端判断，机器人只转交点击者的 Telegram ID。

## 接口

用户端（`/api/v1/user/refund/*`，登录态）：

- `GET check?trade_no=` 政策（含 `cancel_minutes`）、这张订单的资格、最近一张退款单（含 `can_cancel`、`cancel_until`）
- `GET fetch` 我的退款单
- `POST apply` `{trade_no, reason?, reason_text?}`
- `POST cancel` `{id}`

失败时 `data.reason` 是原因代码（`window_passed`、`traffic_exceeded`、`in_progress`、`state_conflict`、`cancel_locked` …），前端按代码显示自己语言的文案。

公共配置（`GET /api/v1/guest/comm/config`）在功能打开时带 `refund_enable`、`refund_window_hours`、`refund_traffic_limit_bytes`、`refund_max_per_user`、`refund_order_types`，前台据此显示「N 小时内符合条件全额退款」的宣传和条款；关着的时候只有 `refund_enable: 0`。

后台（`/api/v2/{secure_path}/refund/*`）：`fetch`、`stats`、`detail`、`claim`、`release`、`complete`、`reject`、`config`、`config/save`、`config/token`。列表和详情带 `can_cancel`、`cancel_until`、`locked_at`、`goes_to_group`、`in_group`；`can_cancel` 为真时 `complete` 返回 `claim_first`。

机器人（`/api/v2/refund-bot/*`，`Authorization: Bearer <refund_bot_token>`；没生成密钥时整组 404）：

- `GET sync` 先把冷静期到点的申请交出来，再返回该发 / 该改的卡片、该催办的单、通知群设置。机器人按 `poll_seconds` 轮询
- `POST ack` `{id, version, chat_id?, message_id?}` 卡片已发出 / 已改好
- `POST reminded` `{ids}`
- `POST action` `{id, action: claim|release|complete, tg_id, tg_name, gateway_refund_no?}`
- `GET pending | lookup?q=`（订单号 / 交易号 / 退款单号，或 `?id=`）`| operator`（都带 `tg_id`）
- `GET stats | settings`、`POST settings` `{tg_id, changes}`、`POST bind` `{tg_id, chat_id, thread_id?}`（仅面板管理员）

卡片、查单、待办都只包含群里看得到的单，字段只有付款信息（见上）。

返回 `200 {"data": …}` 或 `4xx {"error": {"reason", "message"}, "card"?}`。`state_conflict`（409）时 `card` 是退款单现在的样子，机器人据此把卡片改对。

机器人自己不存状态：退款单的 `card_version` 每次变化加一，`card_synced_version` 是群里卡片已经同步到的版本，`sync` 下发两者不一致的单。所以在后台认领、确认、拒绝之后群里的卡片也会跟着变，机器人重启不丢单。

## 与现有逻辑的关系

- **网关退款自动封号**：`RefundWatchService` 发现网关上某笔订单被退款会封号。走官方流程的退款（退款单处于待处理 / 处理中 / 已退款）被排除：完成时直接把核验记录标成已退款并结束回查；工作人员已经在网关退了、还没点完成就被回查发现的，也只记录不处置。被拒绝或已撤销之后用户再去网关投诉退款，照旧封号。所以在后台拒绝一张已经发到群里的单之前，先确认支付商还没有退。
- **收入与佣金**：完成后订单是「已取消」，不计入收入统计、不参与套餐变更折抵；佣金沿用封号流程的同一套收回逻辑（没发的作废，发了的先扣佣金余额再扣账户余额）。
- **迟到的支付回调**：已取消且留有网关交易号的订单不会被重新开通。
- **票据**：退款凭证是 `v2_billing_document` 里 `kind = refund` 的一条，挂在 `refund_id` 上，随进度更新（处理中 → 已退款 / 已作废），用户和后台的票据列表都能看到、下载。

## 上线

1. 部署并执行迁移（新增两张表、一列）。此时功能关闭，对用户无影响。
2. 后台「自助退款」页生成机器人密钥，部署 AirsufeRefundBot（见该仓库 README），把机器人拉进支付商的群，管理员发 `/bind`；把支付商客服的 Telegram ID 填进处理人员名单。
3. 用户前端和中间件更新到带退款入口的版本（中间件要先于前端，否则加密通道下新接口 404）。
4. 定好流量阈值和冷静期后在后台打开开关。前台的退款宣传和条款里的退款条款跟着开关出现。
