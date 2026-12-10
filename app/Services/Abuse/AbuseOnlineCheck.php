<?php

namespace App\Services\Abuse;

use App\Models\User;
use App\Services\DeviceStateService;

/**
 * 账号共享（全部节点都覆盖）：同一时刻从很多个不同的来源网段在线，并且持续了一段时间。两条判定：
 *
 * - share_online：来源网段数到了一个固定的数（可以按套餐单独设）；
 * - share_devices：来源网段数比这个用户自己的设备上限（device_limit）多出几个。没有设备上限的用户不看。
 *
 * 数据是节点每分钟上报的在线 IP（DeviceStateService），Go 版 V2bX 和 Rust 节点都报。
 * 按网段数而不是 IP 数：一部手机同时有 IPv4 和 IPv6、家里几台设备各有各的 IPv6，都只算一两个网段。
 * 所以「超出设备上限」要留一点余量：默认多出 2 个网段才算，单设备套餐的手机开着双栈不会被冤枉。
 * 「持续」靠每次检查时记下「从什么时候起一直在阈值以上」；中途掉下去就重新算。
 * 只在豁免了账号共享的节点上出现的 IP 不算。
 */
final class AbuseOnlineCheck
{
    private const STREAK_KEY = 'online:since';
    private const STREAK_TTL = 3600;
    /** 两次检查隔了这么久，中间发生了什么不知道，之前的「持续」不算数 */
    private const MAX_GAP = 900;
    /** 一次最多看多少个在线设备数达标的用户 */
    private const MAX_USERS = 5000;
    private const EVIDENCE = 10;

    public function __construct(
        private readonly DeviceStateService $devices,
        private readonly AbuseState $state,
        private readonly AbuseConfig $config,
        private readonly AbuseFeatures $features,
    ) {
    }

    /** @return AbuseHit[] */
    public function run(?int $now = null): array
    {
        $now ??= now()->getTimestamp();
        $lowest = $this->config->minThreshold('share_online');
        $excess = $this->config->minThreshold('share_devices');
        if ($lowest <= 0 && $excess <= 0) {
            return [];
        }
        // 在线设备数不小于来源网段数，先用它从库里筛一遍，免得把所有在线用户都读出来
        $floor = max(2, intdiv($lowest + 3, 4));
        $users = User::query()
            ->where(function ($q) use ($lowest, $excess, $floor) {
                if ($lowest > 0) {
                    $q->orWhere('online_count', '>=', $floor);
                }
                if ($excess > 0) {
                    $q->orWhere(fn($d) => $d->where('device_limit', '>', 0)->whereRaw('online_count >= device_limit + ?', [$excess]));
                }
            })
            ->limit(self::MAX_USERS)
            ->get(['id', 'plan_id', 'device_limit'])
            ->keyBy('id');
        $online = $this->devices->getOnlineIps($users->keys()->all());

        $previous = $this->state->hashAll(self::STREAK_KEY);
        if ($now - (int) ($previous['_at'] ?? 0) > self::MAX_GAP) {
            $previous = [];
        }
        $local = \Carbon\Carbon::createFromTimestamp($now, config('app.timezone'));
        $dt = $local->format('Y-m-d');
        $hourAt = $local->copy()->startOfHour()->getTimestamp();

        $since = ['_at' => $now];
        $hits = [];
        foreach ($online as $userId => $ips) {
            $user = $users[$userId] ?? null;
            $prefixes = [];
            $nodes = [];
            foreach ($ips as $ip => $nodeIds) {
                $counted = array_filter((array) $nodeIds, fn($id) => !$this->config->nodeExempts((int) $id, AbuseRule::SHARE));
                if ($counted === []) {
                    continue;
                }
                $prefixes[AbuseBatchScan::prefix((string) $ip)] = true;
                foreach ($counted as $nodeId) {
                    $nodes[$nodeId] = true;
                }
            }
            $count = count($prefixes);
            $planId = $user?->plan_id !== null ? (int) $user->plan_id : null;
            $limit = (int) ($user->device_limit ?? 0);
            // 字段名带前缀：两条判定各记各的「从什么时候起」
            $checks = ['share_online' => ['', $count]];
            if ($limit > 0) {
                $checks['share_devices'] = ['d', $count - $limit];
            }
            foreach ($checks as $metric => [$field, $value]) {
                $threshold = $this->config->threshold($metric, $planId);
                if ($threshold <= 0 || $value <= 0) {
                    continue;
                }
                $this->features->notePeak($dt, $metric, $userId, $value);
                if ($value < $threshold) {
                    continue;
                }
                $key = $field . $userId;
                $since[$key] = (int) ($previous[$key] ?? $now);
                if ($now - $since[$key] < $this->config->shareOnlineMinutes * 60) {
                    continue;
                }
                $note = '已持续 ' . intdiv($now - $since[$key], 60) . ' 分钟';
                if ($metric === 'share_devices') {
                    $note = "设备上限 {$limit}，同时在线 {$count} 个来源网段，" . $note;
                }
                $hits[] = new AbuseHit($userId, $metric, $value, $threshold, $hourAt, [
                    'sources' => array_fill_keys(array_slice(array_map('strval', array_keys($ips)), 0, self::EVIDENCE), 1),
                    'nodes' => array_map(static fn(int $id) => "#{$id}", array_slice(array_keys($nodes), 0, self::EVIDENCE)),
                    'note' => $note,
                ]);
            }
        }
        $this->state->forget(self::STREAK_KEY);
        $this->state->hashSet(self::STREAK_KEY, $since, self::STREAK_TTL);
        return $hits;
    }
}
