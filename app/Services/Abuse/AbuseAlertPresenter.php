<?php

namespace App\Services\Abuse;

use App\Models\AbuseAlert;
use App\Models\Server;
use Carbon\Carbon;

/** 把一条预警写成给人看的几行字，Telegram、每日邮件和命令行输出共用。 */
final class AbuseAlertPresenter
{
    /** @var array<int,string> */
    private array $nodeNames = [];

    /** 命中的主要判定，一句话 */
    public static function summary(AbuseAlert $alert): string
    {
        return self::metricLine($alert->metric, (int) $alert->value, (int) $alert->threshold);
    }

    public static function metricLine(string $metric, int $value, int $threshold): string
    {
        return sprintf(
            '%s %s（阈值 %s）',
            AbuseRule::metricLabel($metric),
            AbuseRule::format($metric, $value),
            AbuseRule::format($metric, $threshold)
        );
    }

    /**
     * 证据和时间，每项一行。
     *
     * @return string[]
     */
    public function lines(AbuseAlert $alert): array
    {
        $detail = (array) $alert->detail;
        $lines = [self::summary($alert)];
        foreach ((array) ($detail['metrics'] ?? []) as $metric => $m) {
            if ($metric !== $alert->metric) {
                $lines[] = '另有：' . self::metricLine($metric, (int) $m['value'], (int) $m['threshold']);
            }
        }
        if (!empty($detail['note'])) {
            $lines[] = (string) $detail['note'];
        }
        $lines[] = '时间：' . self::when($alert);
        $nodes = $this->nodes((array) ($detail['nodes'] ?? []));
        if ($nodes !== []) {
            $lines[] = '节点：' . implode('、', $nodes);
        }
        foreach (['ports' => '端口', 'targets' => '目标'] as $kind => $label) {
            $items = [];
            foreach (array_slice((array) ($detail[$kind] ?? []), 0, 5, true) as $name => $count) {
                $items[] = "{$name}（" . number_format((int) $count) . ' 次）';
            }
            if ($items !== []) {
                $lines[] = "{$label}：" . implode('、', $items);
            }
        }
        $sources = array_slice(array_keys((array) ($detail['sources'] ?? [])), 0, 6);
        if ($sources !== []) {
            $lines[] = '来源 IP：' . implode('、', $sources);
        }
        return $lines;
    }

    /** 这条预警说的是什么时候 */
    public static function when(AbuseAlert $alert): string
    {
        $window = AbuseRule::METRICS[$alert->metric][1] ?? 'day';
        if ($window === 'day') {
            return (string) $alert->dt;
        }
        $windows = (array) (((array) $alert->detail)['windows'] ?? []);
        $at = (int) (((array) $alert->detail)['metrics'][$alert->metric]['at'] ?? ($windows[0] ?? $alert->first_at));
        $hour = Carbon::createFromTimestamp($at, config('app.timezone'))->format('m-d H:00');
        return count($windows) > 1 ? "{$hour} 最高，当天共 " . count($windows) . ' 个小时命中' : "{$hour} 起的一小时";
    }

    /**
     * 证据里的节点（"vless-12" 或 "#12"）换成节点名。
     *
     * @param string[] $nodes
     * @return string[]
     */
    public function nodes(array $nodes): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            if (preg_match('/(\d+)$/', (string) $node, $m)) {
                $ids[(string) $node] = (int) $m[1];
            }
        }
        $missing = array_diff($ids, array_keys($this->nodeNames));
        if ($missing !== []) {
            $this->nodeNames += Server::query()->whereIn('id', array_unique($missing))->pluck('name', 'id')->all();
        }
        return array_map(
            fn(string $node) => isset($ids[$node], $this->nodeNames[$ids[$node]])
                ? $this->nodeNames[$ids[$node]] . "（#{$ids[$node]}）"
                : $node,
            array_map('strval', $nodes)
        );
    }
}
