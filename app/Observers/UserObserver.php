<?php

namespace App\Observers;

use App\Jobs\NodeUserSyncJob;
use App\Models\User;
use App\Services\PlanCustomizationService;
use App\Services\TrafficResetService;
use App\Support\NodeUserListCache;

class UserObserver
{
  public function __construct(
    private readonly TrafficResetService $trafficResetService
  ) {
  }

  public function updated(User $user): void
  {
    if ($user->isDirty(['plan_options', 'admin_group_ids'])) {
      PlanCustomizationService::forgetAddonMembershipCache();
    }
    // 当 plan_id 或 expired_at 发生变化时按月度规则重算 next_reset_at —— 但前提是
    // 调用方**没有自己显式设置** next_reset_at。
    //
    // 反例（曾真实发生）：AdvanceCycleService::advance() 在同一次 save() 里
    // forceFill([expired_at=新值, next_reset_at=min(now+30d, 新值)])。若 Observer
    // 检测到 expired_at dirty 就盲目重算，会用月度锚点静默覆盖 advance 算的"30 天后"值。
    // 后果：用户既减了到期日 30 天又能在被覆盖的 next_reset_at 到来时被 cron
    // 重置流量，等价免费获得整月流量配额，构成套利。
    //
    // 守卫语义：「调用方已显式写入 next_reset_at → 尊重调用方意图，不要覆盖」。
    // 当前全仓只有 AdvanceCycleService 同时 dirty expired_at + next_reset_at；
    // 其它路径（OrderService 续费/新购、Admin 改 expired_at、GiftCard 加 expire_days）
    // 都只动 expired_at 不动 next_reset_at，重算行为不受影响。
    //
    // 未来如有新增"合成写 expired_at + next_reset_at + save()"需求，请审视是否真的
    // 需要绕过 Observer，必要时通过 TrafficResetService 的显式 API 推动，不要在此处放宽守卫。
    // 重算 next_reset_at 会 refresh() 再 save()，用户的 dirty 状态在那之后就清空了，
    // 所以要不要下发、下发什么，必须在重算之前定下来。否则续费、换套餐（改 expired_at /
    // plan_id）都不会推到节点，只能等节点下一次全量拉取。
    $resetNextResetAt = $user->isDirty(['plan_id', 'expired_at']) && !$user->isDirty('next_reset_at');

    // NodeUserSyncJob 派发独立分支，不受上面守卫影响 —— 节点端依赖
    // expired_at / transfer_enable / banned 等字段变化做下发，必须照常 dispatch。
    // plan_options / admin_group_ids / plan_id 也要触发：客户加购或退掉增值节点组、管理员手动
    // 授予或撤销、换到包含组不同的套餐后，生效的增值组变了，增值节点的名单必须跟着变，
    // 否则要等下一次全量同步才生效（或永远不失效）。
    if ($user->isDirty(['group_id', 'uuid', 'speed_limit', 'device_limit', 'banned', 'expired_at', 'transfer_enable', 'u', 'd', 'plan_id', 'plan_options', 'admin_group_ids'])) {
      NodeUserListCache::invalidateAfterCommit();
      $oldGroupId = $user->isDirty('group_id') ? $user->getOriginal('group_id') : null;
      $lostAddonGroups = [];
      if ($user->isDirty(['plan_options', 'admin_group_ids', 'plan_id'])) {
        $before = PlanCustomizationService::effectiveAddonGroupIds(
          $user->getOriginal('plan_id') ? (int) $user->getOriginal('plan_id') : null,
          $user->getOriginal('plan_options'),
          $user->getOriginal('admin_group_ids')
        );
        $lostAddonGroups = array_values(array_diff($before, $user->addonGroupIds()));
      }
      $sync = [$oldGroupId, $lostAddonGroups];
    }

    if ($resetNextResetAt) {
      $this->recalculateNextResetAt($user);
    }
    if (isset($sync)) {
      // afterCommit：续费 / 换套餐在 OrderHandleJob 的事务里改用户，事务没提交前 worker 读到的还是旧行
      // （已过期），会给节点推 remove。等事务提交再入队；不在事务里时立即入队，和以前一样
      NodeUserSyncJob::dispatch($user->id, 'updated', ...$sync)->afterCommit();
    }
  }

  public function created(User $user): void
  {
    if ($user->addonGroupIds() !== []) {
      PlanCustomizationService::forgetAddonMembershipCache();
    }
    $this->recalculateNextResetAt($user);
    NodeUserListCache::invalidateAfterCommit();
    NodeUserSyncJob::dispatch($user->id, 'created')->afterCommit();
  }

  public function deleted(User $user): void
  {
    NodeUserListCache::invalidateAfterCommit();
    // 增值节点的名单也要把他清掉，不能只清基础组。
    $addonGroups = $user->addonGroupIds();
    if ($addonGroups !== []) {
      PlanCustomizationService::forgetAddonMembershipCache();
    }
    if ($user->group_id || $addonGroups !== []) {
      NodeUserSyncJob::dispatch($user->id, 'deleted', $user->group_id ?: null, $addonGroups)->afterCommit();
    }
  }

  /**
   * 根据当前用户状态重新计算 next_reset_at
   */
  private function recalculateNextResetAt(User $user): void
  {
    $user->refresh();
    User::withoutEvents(function () use ($user) {
      $nextResetTime = $this->trafficResetService->calculateNextResetTime($user);
      $user->next_reset_at = $nextResetTime?->timestamp;
      $user->save();
    });
  }
}
