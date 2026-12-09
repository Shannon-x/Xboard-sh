# 自助退款状态机模型（TLA+）

`Refund.tla` 把 `app/Services/Refund/RefundService.php` 里一张退款单的状态迁移写成 TLA+，
用 TLC 穷举用户撤销、认领 / 释放、确认已退款、拒绝、撤回、支付商确认撤回、撤回拒绝、冷静期到点交给群、
机器人异步同步卡片、支付商照卡片退钱这些动作的所有交错顺序，检查「钱退了套餐却恢复」这类只在特定先后顺序下才出现的问题。

## 文件

| 文件 | 作用 |
|---|---|
| `Refund.tla` | 模型和要检查的性质 |
| `Refund.cfg` | 必须成立的性质，CI 每次都查，任何一条被违反都失败 |

## 本地运行

需要 Java 11+ 和 TLA+ 工具（`tla2tools.jar`，版本和校验值见 `.github/workflows/refund-model.yml`）：

```bash
cd specs/tla
java -cp tla2tools.jar tlc2.TLC -deadlock -config Refund.cfg Refund.tla   # 应输出 No error has been found
```

`-deadlock` 关掉死锁检查：已退款 / 已撤销是终态，停在那里是正常的。

## 必须成立的性质

- **NoCancelAfterGroup**：认领过或交给过群的单，用户不能再撤销。
- **RefundedOnlyWhenUncancellable**：「确认已退款」只在用户已经不能撤销之后。
- **NeverPaidAndCancelled**：不会出现支付商退了钱、用户又撤销拿回套餐。
- **NeverPaidAndRestored**：不会出现支付商退了钱、单子又被拒绝（套餐恢复）。见下一节。
- **ShownImpliesLocked**：群里有这张单的卡片（待退款或先别退），对应的单一定已锁定。
- **WithdrawOnlyInGroup**：「撤回待确认」只出现在已经交给群的单上。
- **FrozenMatchesStatus**：待处理、处理中、撤回待确认、已退款时套餐冻结；拒绝、撤销后恢复。
- **BalanceOnlyNeverShown**：纯余额支付的单从不进群。
- **RejectedCardWithdrawn / RefundedCardClosed / WithdrawCardShown**（活性）：拒绝、退款后，群里的卡片迟早改掉；
  发起撤回后，群里迟早看到「先别退」。

## 交给群之后的拒绝：要支付商确认没退过

转账发生在系统之外，后端没法拦。以前后台可以随时拒绝，TLC 找到过这个 5 步反例（当时作为已知缺口放在
`RefundKnownGaps.cfg`，CI 要求它仍能复现）：

1. 用户申请（`pending`）
2. 支付商在群里认领（`processing`，锁定）——不认领也一样：冷静期一过单子就交给群，支付商可以直接照卡片退
3. 机器人把卡片同步成「待退款」
4. 管理员在后台拒绝（`rejected`，套餐恢复）
5. 支付商照卡片退了钱（卡片还没同步成「不用退款」，或者认领后就已经在转账）

结果是钱退了、套餐也恢复了。只挡住「已认领」的单堵不住：第 2 步换成冷静期到点交给群（`LockDue`）同样成立。

现在的做法（`Withdraw` / `ConfirmWithdraw`）：

- 还没交给群的单（冷静期里、纯余额支付）照旧在后台直接拒绝。
- 已经交给群的单，后台点「拒绝」只是发起撤回：状态变成 `withdrawing`（撤回待确认），套餐仍冻结，
  群里的卡片改成「商户要撤回 · 先别退」。
- 支付商没退过，就在卡片上点「没退，确认撤回」，这时才算拒绝、恢复套餐、给用户发拒绝邮件；
  已经退了，就点「已退款」，按退款了结。
- 对群里的人只有一条假设：没退过才点「确认撤回」。按钮只在已经同步成「先别退」的卡片上，
  所以不会有人照着还没同步的旧卡片点。

## 以后再发现堵不上的情形

把那条性质单独放进一份 cfg（比如 `RefundKnownGaps.cfg`），在 CI 里加一步要求 TLC **仍能**找到反例
（参考这个文件的 git 历史里的写法）；哪天改代码堵上了，CI 会失败，提醒把它挪进 `Refund.cfg`。
