<?php

namespace App\Services\Abuse;

use App\Models\AbuseAlert;
use App\Models\AbuseExemption;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * 把命中写成预警。同一用户、同一规则、同一天只有一行：再命中时累加时间窗、抬高峰值、补充证据。
 * 管理员加了豁免的用户不写。
 */
final class AbuseAlertRecorder
{
    /** 预警里每种证据最多留几条 */
    private const EVIDENCE = 10;
    /** 一条预警最多记多少个时间窗（一天 24 个小时再加一点余量） */
    private const WINDOWS = 48;

    /**
     * @param AbuseHit[] $hits
     * @return AbuseAlert[] 这一轮新建的预警（要通知的）
     */
    public function record(array $hits, ?int $now = null): array
    {
        $now ??= now()->getTimestamp();
        if ($hits === []) {
            return [];
        }
        $exempt = $this->exemptions(array_unique(array_map(static fn(AbuseHit $h) => $h->userId, $hits)));

        // 同一条预警的命中放在一起，一次读写
        $grouped = [];
        foreach ($hits as $hit) {
            $rule = $hit->rule();
            if (isset($exempt[$hit->userId]['']) || isset($exempt[$hit->userId][$rule])) {
                continue;
            }
            $dt = Carbon::createFromTimestamp($hit->windowAt, config('app.timezone'))->format('Y-m-d');
            $grouped["{$hit->userId}|{$rule}|{$dt}"][] = $hit;
        }

        $created = [];
        foreach ($grouped as $key => $group) {
            [$userId, $rule, $dt] = explode('|', $key);
            $alert = AbuseAlert::query()->where('user_id', $userId)->where('rule', $rule)->where('dt', $dt)->first();
            $fresh = $alert === null;
            $alert ??= new AbuseAlert([
                'user_id' => (int) $userId, 'rule' => $rule, 'dt' => $dt, 'status' => AbuseAlert::STATUS_NEW,
                'first_at' => $now, 'detail' => [],
            ]);
            $this->merge($alert, $group, $now);
            try {
                $alert->save();
            } catch (UniqueConstraintViolationException) {
                // 另一个进程刚建了同一条：这一轮的数下一轮还会再来，不丢
                continue;
            }
            if ($fresh) {
                $created[] = $alert;
            }
        }
        return $created;
    }

    /** @param AbuseHit[] $hits */
    private function merge(AbuseAlert $alert, array $hits, int $now): void
    {
        $detail = (array) $alert->detail;
        $metrics = (array) ($detail['metrics'] ?? []);
        $windows = array_fill_keys((array) ($detail['windows'] ?? []), true);
        foreach ($hits as $hit) {
            $windows[$hit->windowAt] = true;
            $known = $metrics[$hit->metric] ?? null;
            if ($known === null || $hit->value > (int) $known['value']) {
                $metrics[$hit->metric] = ['value' => $hit->value, 'threshold' => $hit->threshold, 'at' => $hit->windowAt];
            }
            foreach (['ports', 'targets', 'sources'] as $kind) {
                $merged = (array) ($detail[$kind] ?? []);
                foreach ((array) ($hit->evidence[$kind] ?? []) as $name => $count) {
                    $merged[$name] = max((int) ($merged[$name] ?? 0), (int) $count);
                }
                arsort($merged);
                $detail[$kind] = array_slice($merged, 0, self::EVIDENCE, true);
            }
            $nodes = array_unique(array_merge((array) ($detail['nodes'] ?? []), (array) ($hit->evidence['nodes'] ?? [])));
            sort($nodes);
            $detail['nodes'] = array_slice($nodes, 0, self::EVIDENCE);
            if (isset($hit->evidence['note'])) {
                $detail['note'] = (string) $hit->evidence['note'];
            }
        }
        ksort($windows);
        $detail['windows'] = array_slice(array_keys($windows), -self::WINDOWS);
        $detail['metrics'] = $metrics;

        // 列表里显示超出阈值最多的那条判定
        $worst = null;
        foreach ($metrics as $metric => $m) {
            $ratio = $m['threshold'] > 0 ? $m['value'] / $m['threshold'] : 0;
            if ($worst === null || $ratio > $worst[1]) {
                $worst = [$metric, $ratio];
            }
        }
        $alert->metric = $worst[0];
        $alert->value = $metrics[$worst[0]]['value'];
        $alert->threshold = $metrics[$worst[0]]['threshold'];
        $alert->hits = count($windows);
        $alert->detail = $detail;
        $alert->last_at = $now;
    }

    /**
     * @param int[] $userIds
     * @return array<int,array<string,true>> 用户 => 规则（'' = 全部）=> true
     */
    private function exemptions(array $userIds): array
    {
        $out = [];
        foreach (array_chunk($userIds, 1000) as $chunk) {
            foreach (AbuseExemption::query()->whereIn('user_id', $chunk)->get(['user_id', 'rule']) as $row) {
                $out[$row->user_id][(string) $row->rule] = true;
            }
        }
        return $out;
    }
}
