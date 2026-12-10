------------------------------- MODULE Refund -------------------------------
(***************************************************************************)
(* 自助退款单的状态机，对照 app/Services/Refund/RefundService.php。          *)
(*                                                                         *)
(* 一张退款单，几方并发：用户（撤销）、管理员或群里的支付商（认领 / 释放 /   *)
(* 确认已退款）、管理员（拒绝、撤回拒绝只在后台）、支付商（确认撤回、退回）、 *)
(* 定时任务（冷静期到点交给群）、机器人（把卡片异步同步到群里，可能落后）。   *)
(* 支付商照群里「看到的」卡片退钱，这一步在系统之外，系统没法撤回。          *)
(*                                                                         *)
(* 所以已经交给群的单，后台不能直接拒绝：只能发起撤回，卡片改成「先别退」，   *)
(* 由支付商在群里确认没退过才算拒绝（已经退了的点「已退款」）。               *)
(* 支付商自己在群里退回（这笔钱打不出去）不用绕这一圈：点的人就是打款的人。   *)
(*                                                                         *)
(* Refund.cfg 是必须成立的性质，CI 每次都查。以后发现新的、暂时堵不上的情形， *)
(* 可以像原来的 NeverPaidAndRestored 那样另放一份 cfg，让 CI 要求 TLC 仍能找到 *)
(* 反例，堵上后再挪进 Refund.cfg（见 README）。                                *)
(*                                                                         *)
(* 改了 RefundService 的状态迁移，先改这里，再按 specs/tla/README.md 跑一遍。 *)
(***************************************************************************)
EXTENDS Naturals

\* 群里的卡片显示「待退款」的状态
Open == {"pending", "processing"}
\* 还没了结的状态（RefundRequest::OPEN）：多了「撤回待确认」，期间套餐仍冻结
Active == Open \cup {"withdrawing"}
Statuses == Active \cup {"refunded", "rejected", "cancelled"}

VARIABLES
    status,     \* RefundRequest.status
    cash,       \* amount_cash > 0：有网关实付，要支付商原路退；为假时只退余额，不进群
    coolOver,   \* time() >= cancel_until：冷静期过了（只会由假变真）
    locked,     \* locked_at 已写入：认领过或已交给群（只会由假变真，撤回拒绝也保留）
    frozen,     \* 账户处于申请后的冻结状态（套餐已停用）
    shownOpen,  \* 群里那张卡片此刻显示「待退款」
    shownHold,  \* 群里那张卡片此刻显示「商户要撤回 · 先别退」（带「没退，确认撤回」按钮）
    paid,       \* 支付商已经把钱原路退给用户
    gaveUp      \* 支付商在群里点了「退回」：声明这笔没退、也不退了（撤回拒绝后重新算）

vars == <<status, cash, coolOver, locked, frozen, shownOpen, shownHold, paid, gaveUp>>

TypeOK ==
    /\ status \in Statuses
    /\ cash \in BOOLEAN
    /\ coolOver \in BOOLEAN
    /\ locked \in BOOLEAN
    /\ frozen \in BOOLEAN
    /\ shownOpen \in BOOLEAN
    /\ shownHold \in BOOLEAN
    /\ paid \in BOOLEAN
    /\ gaveUp \in BOOLEAN

\* RefundService::request：申请即冻结套餐
Init ==
    /\ status = "pending"
    /\ cash \in BOOLEAN
    /\ coolOver = FALSE
    /\ locked = FALSE
    /\ frozen = TRUE
    /\ shownOpen = FALSE
    /\ shownHold = FALSE
    /\ paid = FALSE
    /\ gaveUp = FALSE

\* RefundRequest::isLocked()：用户不能再撤销
Uncancellable == locked \/ coolOver
\* RefundRequest::visibleToGroup()
InGroup == cash /\ locked

-----------------------------------------------------------------------------
\* 时间流逝：冷静期到点
Tick ==
    /\ ~coolOver
    /\ coolOver' = TRUE
    /\ UNCHANGED <<status, cash, locked, frozen, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::cancel —— 用户，只在冷静期内且没被认领 / 交给群
Cancel ==
    /\ status = "pending"
    /\ ~Uncancellable
    /\ status' = "cancelled"
    /\ frozen' = FALSE
    /\ UNCHANGED <<cash, coolOver, locked, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::lockDue —— 定时任务，冷静期过了的网关实付单交给群
LockDue ==
    /\ status = "pending"
    /\ ~locked
    /\ cash
    /\ coolOver
    /\ locked' = TRUE
    /\ UNCHANGED <<status, cash, coolOver, frozen, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::claim —— 认领即关闭撤销
Claim ==
    /\ status = "pending"
    /\ status' = "processing"
    /\ locked' = TRUE
    /\ UNCHANGED <<cash, coolOver, frozen, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::release —— 退回待处理，locked 保留
Release ==
    /\ status = "processing"
    /\ status' = "pending"
    /\ UNCHANGED <<cash, coolOver, locked, frozen, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::complete —— 只在撤销通道关闭之后。撤回待确认的单也能点：
\* 支付商其实已经退了，就点「已退款」，单子按退款了结
Complete ==
    /\ status \in Active
    /\ Uncancellable
    /\ status' = "refunded"
    /\ UNCHANGED <<cash, coolOver, locked, frozen, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::reject —— 只在后台，只限还没交给群的单（冷静期里的、纯余额支付的）；账户恢复
Reject ==
    /\ status \in Open
    /\ ~InGroup
    /\ status' = "rejected"
    /\ frozen' = FALSE
    /\ UNCHANGED <<cash, coolOver, locked, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::reject 遇到已交给群的单 —— 只发起撤回：套餐仍冻结，卡片改成「先别退」
Withdraw ==
    /\ status \in Open
    /\ InGroup
    /\ status' = "withdrawing"
    /\ UNCHANGED <<cash, coolOver, locked, frozen, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::confirmWithdraw —— 支付商在群里点「没退，确认撤回」，这时才算拒绝、恢复套餐。
\* 按钮只在已经同步成「先别退」的卡片上。对群里的人只有这一条假设：没退过才点它
\* （退过的点「已退款」）。
ConfirmWithdraw ==
    /\ status = "withdrawing"
    /\ shownHold
    /\ ~paid
    /\ status' = "rejected"
    /\ frozen' = FALSE
    /\ UNCHANGED <<cash, coolOver, locked, shownOpen, shownHold, paid, gaveUp>>

\* RefundService::bounce —— 支付商在群里点「退回」：这笔钱打不出去（收款码不能用等），写明理由，
\* 直接算拒绝、恢复套餐。按钮只在显示「待退款」的卡片上；商户已经发起撤回的单没有这个按钮
\* （那时点「没退，确认撤回」）。对群里的人的假设和确认撤回是同一条：没退过才点它，
\* 而且点了就是说这笔不退了（gaveUp），不会回头再照旧卡片去退。
\* 已认领的单只有认领人或管理员能点（代码里多一道前置条件，只会减少这里的行为）。
Bounce ==
    /\ status \in Open
    /\ InGroup
    /\ shownOpen
    /\ ~paid
    /\ status' = "rejected"
    /\ frozen' = FALSE
    /\ gaveUp' = TRUE
    /\ UNCHANGED <<cash, coolOver, locked, shownOpen, shownHold, paid>>

\* RefundService::reopen —— 撤回拒绝，只在后台；重新冻结，locked 和冷静期原样。
\* 群里退回的单也能撤回（退错了）：回到待处理，另发新卡片，支付商照新卡片处理（gaveUp 重新算）。
\* 以「收款码无效」拒绝、或在群里被退回后，用户可就同一张订单重新申请，那是另一张退款单，从 Init 重新开始；
\* 之后旧的这张不能再撤回拒绝（代码里多一道前置条件，只会减少这里的行为），所以同一张订单不会同时有两张没了结的单
Reopen ==
    /\ status = "rejected"
    /\ status' = "pending"
    /\ frozen' = TRUE
    /\ gaveUp' = FALSE
    /\ UNCHANGED <<cash, coolOver, locked, shownOpen, shownHold, paid>>

\* 机器人（RefundQueue::outOfSync + ackCard）：把卡片改成当前状态。进过群的单
\* 拒绝、撤销、退款后卡片改成「不用退款 / 已退款」；撤回待确认时改成「先别退」；
\* 撤回拒绝后重新显示待处理。同一条消息，所以两种样子不会同时出现。
Sync ==
    /\ shownOpen' = (InGroup /\ status \in Open)
    /\ shownHold' = (InGroup /\ status = "withdrawing")
    /\ <<shownOpen', shownHold'>> # <<shownOpen, shownHold>>
    /\ UNCHANGED <<status, cash, coolOver, locked, frozen, paid, gaveUp>>

\* 支付商照群里看到的卡片退钱（系统之外，可能看的是还没同步的旧卡片）。
\* 自己点过「退回」的单不会再去退：退回就是在说这笔不退了
Pay ==
    /\ shownOpen
    /\ ~paid
    /\ ~gaveUp
    /\ paid' = TRUE
    /\ UNCHANGED <<status, cash, coolOver, locked, frozen, shownOpen, shownHold, gaveUp>>

Next ==
    \/ Tick \/ Cancel \/ LockDue
    \/ Claim \/ Release \/ Complete \/ Reject \/ Withdraw \/ ConfirmWithdraw \/ Bounce \/ Reopen
    \/ Sync \/ Pay

\* 机器人一直在跑：卡片和状态不一致时迟早会同步
Spec == Init /\ [][Next]_vars /\ WF_vars(Sync)

Shown == shownOpen \/ shownHold

-----------------------------------------------------------------------------
(* 必须成立（Refund.cfg）                                                    *)

\* 交给过群（或被认领过）的单不会再被用户撤销
NoCancelAfterGroup == status = "cancelled" => ~locked

\* 「确认已退款」只发生在用户已经不能撤销之后
RefundedOnlyWhenUncancellable == status = "refunded" => Uncancellable

\* 钱退了、单子却被用户撤销（套餐恢复）—— 不可能
NeverPaidAndCancelled == ~(paid /\ status = "cancelled")

\* 钱退了、单子却被拒绝（套餐恢复）—— 不可能。以前是已知缺口：管理员在后台拒绝时，
\* 支付商可能已经照卡片退了钱（还没点「已退款」，或者卡片还没同步成「不用退款」）。
\* 现在交给群的单只能撤回，要支付商确认没退过才算拒绝；支付商自己退回的，点的时候就没退过、之后也不退。
NeverPaidAndRestored == ~(paid /\ status = "rejected")

\* 群里退回只发生在进了群的单上：gaveUp 为真时单子一定进过群，而且要么还是「已拒绝」，
\* 要么（撤回拒绝时）已经清掉 —— 所以它不会挡住之后任何一次正常的退款
GaveUpOnlyWhenBounced == gaveUp => (InGroup /\ status = "rejected")

\* 群里有这张单的卡片（不管显示待退款还是先别退），对应的单一定已锁定，用户撤不回来
ShownImpliesLocked == Shown => locked

\* 撤回待确认只会出现在已经交给群的单上（没交给群的直接拒绝）
WithdrawOnlyInGroup == status = "withdrawing" => InGroup

\* 套餐冻结与否只看状态：待处理、处理中、撤回待确认、已退款冻结；拒绝、撤销恢复
FrozenMatchesStatus == frozen <=> (status \in Active \cup {"refunded"})

\* 纯余额支付的单从不出现在群里
BalanceOnlyNeverShown == ~cash => ~Shown

\* 被拒绝时群里还显示待退款 / 先别退的卡片，迟早会改掉（除非又被撤回拒绝）
RejectedCardWithdrawn ==
    (status = "rejected" /\ Shown) ~> (~Shown \/ status # "rejected")

\* 已退款的单，群里的卡片迟早改成「已退款」
RefundedCardClosed == (status = "refunded") ~> ~Shown

\* 发起撤回后，群里迟早看到「先别退」（除非支付商先点了已退款）
WithdrawCardShown == (status = "withdrawing") ~> (shownHold \/ status # "withdrawing")
=============================================================================
