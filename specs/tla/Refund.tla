------------------------------- MODULE Refund -------------------------------
(***************************************************************************)
(* 自助退款单的状态机，对照 app/Services/Refund/RefundService.php。          *)
(*                                                                         *)
(* 一张退款单，四方并发：用户（撤销）、管理员或群里的支付商（认领 / 释放 /   *)
(* 确认已退款，拒绝和撤回拒绝只在后台）、定时任务（冷静期到点交给群）、     *)
(* 机器人（把卡片异步同步到群里，可能落后）。支付商照群里「看到的」卡片退钱， *)
(* 这一步在系统之外，系统没法撤回。                                          *)
(*                                                                         *)
(* Refund.cfg 是必须成立的性质，CI 每次都查。RefundKnownGaps.cfg 是已知还    *)
(* 堵不上的情形，CI 要求 TLC 仍能找到反例：哪天改代码把它堵上了，CI 会提醒   *)
(* 把它挪进 Refund.cfg（只进不退的棘轮）。                                    *)
(*                                                                         *)
(* 改了 RefundService 的状态迁移，先改这里，再按 specs/tla/README.md 跑一遍。 *)
(***************************************************************************)
EXTENDS Naturals

Open == {"pending", "processing"}
Statuses == {"pending", "processing", "refunded", "rejected", "cancelled"}

VARIABLES
    status,     \* RefundRequest.status
    cash,       \* amount_cash > 0：有网关实付，要支付商原路退；为假时只退余额，不进群
    coolOver,   \* time() >= cancel_until：冷静期过了（只会由假变真）
    locked,     \* locked_at 已写入：认领过或已交给群（只会由假变真，撤回拒绝也保留）
    frozen,     \* 账户处于申请后的冻结状态（套餐已停用）
    shownOpen,  \* 群里那张卡片此刻显示「待退款」
    paid        \* 支付商已经把钱原路退给用户

vars == <<status, cash, coolOver, locked, frozen, shownOpen, paid>>

TypeOK ==
    /\ status \in Statuses
    /\ cash \in BOOLEAN
    /\ coolOver \in BOOLEAN
    /\ locked \in BOOLEAN
    /\ frozen \in BOOLEAN
    /\ shownOpen \in BOOLEAN
    /\ paid \in BOOLEAN

\* RefundService::request：申请即冻结套餐
Init ==
    /\ status = "pending"
    /\ cash \in BOOLEAN
    /\ coolOver = FALSE
    /\ locked = FALSE
    /\ frozen = TRUE
    /\ shownOpen = FALSE
    /\ paid = FALSE

\* RefundRequest::isLocked()：用户不能再撤销
Uncancellable == locked \/ coolOver
\* RefundRequest::visibleToGroup()
InGroup == cash /\ locked

-----------------------------------------------------------------------------
\* 时间流逝：冷静期到点
Tick ==
    /\ ~coolOver
    /\ coolOver' = TRUE
    /\ UNCHANGED <<status, cash, locked, frozen, shownOpen, paid>>

\* RefundService::cancel —— 用户，只在冷静期内且没被认领 / 交给群
Cancel ==
    /\ status = "pending"
    /\ ~Uncancellable
    /\ status' = "cancelled"
    /\ frozen' = FALSE
    /\ UNCHANGED <<cash, coolOver, locked, shownOpen, paid>>

\* RefundService::lockDue —— 定时任务，冷静期过了的网关实付单交给群
LockDue ==
    /\ status = "pending"
    /\ ~locked
    /\ cash
    /\ coolOver
    /\ locked' = TRUE
    /\ UNCHANGED <<status, cash, coolOver, frozen, shownOpen, paid>>

\* RefundService::claim —— 认领即关闭撤销
Claim ==
    /\ status = "pending"
    /\ status' = "processing"
    /\ locked' = TRUE
    /\ UNCHANGED <<cash, coolOver, frozen, shownOpen, paid>>

\* RefundService::release —— 退回待处理，locked 保留
Release ==
    /\ status = "processing"
    /\ status' = "pending"
    /\ UNCHANGED <<cash, coolOver, locked, frozen, shownOpen, paid>>

\* RefundService::complete —— 只在撤销通道关闭之后
Complete ==
    /\ status \in Open
    /\ Uncancellable
    /\ status' = "refunded"
    /\ UNCHANGED <<cash, coolOver, locked, frozen, shownOpen, paid>>

\* RefundService::reject —— 只在后台；账户恢复
Reject ==
    /\ status \in Open
    /\ status' = "rejected"
    /\ frozen' = FALSE
    /\ UNCHANGED <<cash, coolOver, locked, shownOpen, paid>>

\* RefundService::reopen —— 撤回拒绝，只在后台；重新冻结，locked 和冷静期原样
Reopen ==
    /\ status = "rejected"
    /\ status' = "pending"
    /\ frozen' = TRUE
    /\ UNCHANGED <<cash, coolOver, locked, shownOpen, paid>>

\* 机器人（RefundQueue::outOfSync + ackCard）：把卡片改成当前状态。进过群的单
\* 拒绝、撤销、退款后卡片改成「不用退款 / 已退款」；撤回拒绝后重新显示待处理。
Sync ==
    /\ shownOpen' = (InGroup /\ status \in Open)
    /\ shownOpen' # shownOpen
    /\ UNCHANGED <<status, cash, coolOver, locked, frozen, paid>>

\* 支付商照群里看到的卡片退钱（系统之外，可能看的是还没同步的旧卡片）
Pay ==
    /\ shownOpen
    /\ ~paid
    /\ paid' = TRUE
    /\ UNCHANGED <<status, cash, coolOver, locked, frozen, shownOpen>>

Next ==
    \/ Tick \/ Cancel \/ LockDue
    \/ Claim \/ Release \/ Complete \/ Reject \/ Reopen
    \/ Sync \/ Pay

\* 机器人一直在跑：卡片和状态不一致时迟早会同步
Spec == Init /\ [][Next]_vars /\ WF_vars(Sync)

-----------------------------------------------------------------------------
(* 必须成立（Refund.cfg）                                                    *)

\* 交给过群（或被认领过）的单不会再被用户撤销
NoCancelAfterGroup == status = "cancelled" => ~locked

\* 「确认已退款」只发生在用户已经不能撤销之后
RefundedOnlyWhenUncancellable == status = "refunded" => Uncancellable

\* 钱退了、单子却被用户撤销（套餐恢复）—— 不可能
NeverPaidAndCancelled == ~(paid /\ status = "cancelled")

\* 群里显示待退款的卡片，对应的单一定已锁定，用户撤不回来
ShownImpliesLocked == shownOpen => locked

\* 套餐冻结与否只看状态：处理中、已退款冻结；拒绝、撤销恢复
FrozenMatchesStatus == frozen <=> (status \in Open \cup {"refunded"})

\* 纯余额支付的单从不出现在群里
BalanceOnlyNeverShown == ~cash => ~shownOpen

\* 被拒绝时群里还显示待退款的卡片，迟早会改掉（除非又被撤回拒绝）
RejectedCardWithdrawn ==
    (status = "rejected" /\ shownOpen) ~> (~shownOpen \/ status # "rejected")

\* 已退款的单，群里的卡片迟早改成「已退款」
RefundedCardClosed == (status = "refunded") ~> ~shownOpen

-----------------------------------------------------------------------------
(* 已知缺口（RefundKnownGaps.cfg，CI 要求仍能找到反例）                       *)

\* 钱退了、套餐也恢复了：单子已交给群，管理员在后台拒绝时，支付商已经照卡片
\* 退了钱（还没点「已退款」），或者卡片还没同步成「不用退款」就退了。
\* 系统拦不住群外的转账，目前靠「撤回拒绝」（Reopen）把单子拉回来再确认已退款。
NeverPaidAndRestored == ~(paid /\ status = "rejected")
=============================================================================
