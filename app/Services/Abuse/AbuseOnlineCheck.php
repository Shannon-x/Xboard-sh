<?php

namespace App\Services\Abuse;

use App\Models\User;
use App\Services\DeviceStateService;

/**
 * 账号共享（全部节点都覆盖）：同一时刻从很多个不同的来源网段在线，并且持续了一段时间。
 *
 * 数据是节点每分钟上报的在线 IP（DeviceStateService），Go 版 V2bX 和 Rust 节点都报。
 * 按网段数而不是 IP 数：一部手机同时有 IPv4 和 IPv6、家里几台设备各有各的 IPv6，都只算一两个网段。
 * 「持续」靠每次检查时记下「从什么时候起一直在阈值以上」；中途掉下去就重新算。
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
        $threshold = $this->config->threshold('share_online');
        if ($threshold <= 0) {
            return [];
        }
        // 在线设备数不小于来源网段数，先用它从库里筛一遍，免得把所有在线用户都读出来
        $floor = max(2, intdiv($threshold + 3, 4));
        $userIds = User::query()->where('online_count', '>=', $floor)->limit(self::MAX_USERS)->pluck('id')->all();
        $online = $this->devices->getOnlineIps($userIds);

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
            $prefixes = [];
            foreach (array_keys($ips) as $ip) {
                $prefixes[AbuseBatchScan::prefix((string) $ip)] = true;
            }
            $count = count($prefixes);
            $this->features->notePeak($dt, 'share_online', $userId, $count);
            if ($count < $threshold) {
                continue;
            }
            $since[$userId] = (int) ($previous[$userId] ?? $now);
            if ($now - $since[$userId] < $this->config->shareOnlineMinutes * 60) {
                continue;
            }
            $nodes = [];
            foreach ($ips as $nodeIds) {
                foreach ($nodeIds as $nodeId) {
                    $nodes[$nodeId] = true;
                }
            }
            $hits[] = new AbuseHit($userId, 'share_online', $count, $threshold, $hourAt, [
                'sources' => array_fill_keys(array_slice(array_map('strval', array_keys($ips)), 0, self::EVIDENCE), 1),
                'nodes' => array_map(static fn(int $id) => "#{$id}", array_slice(array_keys($nodes), 0, self::EVIDENCE)),
                'note' => '已持续 ' . intdiv($now - $since[$userId], 60) . ' 分钟',
            ]);
        }
        $this->state->forget(self::STREAK_KEY);
        $this->state->hashSet(self::STREAK_KEY, $since, self::STREAK_TTL);
        return $hits;
    }
}
