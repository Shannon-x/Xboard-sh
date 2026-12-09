# 自助退款状态机模型（TLA+）

`Refund.tla` 把 `app/Services/Refund/RefundService.php` 里一张退款单的状态迁移写成 TLA+，
用 TLC 穷举用户撤销、认领 / 释放、确认已退款、拒绝、撤回拒绝、冷静期到点交给群、机器人异步同步卡片、
支付商照卡片退钱这些动作的所有交错顺序，检查「钱退了套餐却恢复」这类只在特定先后顺序下才出现的问题。

## 文件

| 文件 | 作用 |
|---|---|
| `Refund.tla` | 模型和要检查的性质 |
| `Refund.cfg` | 必须成立的性质，CI 每次都查，任何一条被违反都失败 |
| `RefundKnownGaps.cfg` | 已知还堵不上的情形。CI 要求 TLC **仍能**找到反例；哪天改代码堵上了，CI 会失败提醒把它挪进 `Refund.cfg` |

## 本地运行

需要 Java 11+ 和 TLA+ 工具（`tla2tools.jar`，版本和校验值见 `.github/workflows/refund-model.yml`）：

```bash
cd specs/tla
java -cp tla2tools.jar tlc2.TLC -deadlock -config Refund.cfg Refund.tla          # 应输出 No error has been found
java -cp tla2tools.jar tlc2.TLC -deadlock -config RefundKnownGaps.cfg Refund.tla # 应报 NeverPaidAndRestored is violated
```

`-deadlock` 关掉死锁检查：已退款 / 已撤销是终态，停在那里是正常的。

## 必须成立的性质

- **NoCancelAfterGroup**：认领过或交给过群的单，用户不能再撤销。
- **RefundedOnlyWhenUncancellable**：「确认已退款」只在用户已经不能撤销之后。
- **NeverPaidAndCancelled**：不会出现支付商退了钱、用户又撤销拿回套餐。
- **ShownImpliesLocked**：群里显示待退款的卡片，对应的单一定已锁定。
- **FrozenMatchesStatus**：处理中、已退款时套餐冻结；拒绝、撤销后恢复。
- **BalanceOnlyNeverShown**：纯余额支付的单从不进群。
- **RejectedCardWithdrawn / RefundedCardClosed**（活性）：拒绝、退款后，群里的卡片迟早改掉。

## 已知缺口：NeverPaidAndRestored

TLC 给出的反例（5 步）：

1. 用户申请（`pending`）
2. 支付商在群里认领（`processing`，锁定）
3. 机器人把卡片同步成「待退款」
4. 管理员在后台拒绝（`rejected`，套餐恢复）
5. 支付商照卡片退了钱（卡片还没同步成「不用退款」，或者认领后就已经在转账）

结果是钱退了、套餐也恢复了。转账发生在系统之外，后端没法拦。目前的补救是管理员「撤回拒绝」
把单子拉回待处理（仍锁定，用户撤不回来），再确认已退款。要从流程上堵住，可以考虑：单子交给群之后，
后台拒绝前先要求在群里确认支付商还没退款，或者只允许拒绝没被认领的单。
