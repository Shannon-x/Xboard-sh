<?php

namespace App\Console\Commands;

use App\Models\Server;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 临时措施：平滑更换 REALITY 节点的目标站，事后整套撤回。
 *
 * 三步，每步只改 reality_settings 和订阅端口 port，写一份备份到 storage/app/reality-transition/：
 *
 *   apply   订阅改发新名字 + 新端口；旧名字放进 extra_names，节点继续按旧目标站服务没刷新订阅的人。
 *   revert  订阅改回旧名字 + 旧端口；新名字放进 extra_names，已刷新订阅的人继续能用。
 *           这是对客户无感的撤回，中转的新端口规则要等 cleanup 之后再删。
 *   cleanup 过渡期结束（客户端都刷新过订阅）后去掉 extra_names，节点回到只认一个名字。
 *
 * 前提：所有承载这些节点的 gemini / V2bX 已升级到认 extra_names 的版本，否则节点拒绝配置。
 * 默认只预览，加 --apply 才写库。
 */
class RealityTransition extends Command
{
    protected $signature = 'reality:transition
        {action : apply | revert | cleanup}
        {--ports= : apply 用：JSON 文件，{"旧名字": 新订阅端口, ...}，只处理名字在表里的节点}
        {--new-name= : apply 用：新的 REALITY 名字（目标站），例如 d1.awsstatic.com}
        {--new-dest-port=443 : apply 用：新目标站端口}
        {--from= : revert / cleanup 用：apply 那一步的备份文件}
        {--apply : 真的写库；不加只预览}';

    protected $description = '临时更换 REALITY 目标站：apply / revert / cleanup（默认只预览）';

    public function handle(): int
    {
        try {
            $action = $this->argument('action');
            $changes = match ($action) {
                'apply' => $this->planApply(),
                'revert' => $this->planRevert(),
                'cleanup' => $this->planCleanup(),
                default => throw new \RuntimeException('action 只能是 apply、revert 或 cleanup'),
            };
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        if ($changes === []) {
            $this->warn('没有要改的节点');
            return self::SUCCESS;
        }
        $this->table(['id', 'name', 'port', 'server_name', 'dest port', 'extra_names'], array_map(fn ($c) => [
            $c['id'],
            $c['name'],
            $c['before']['port'] . ' → ' . $c['after']['port'],
            ($c['before']['reality']['server_name'] ?? '') . ' → ' . ($c['after']['reality']['server_name'] ?? ''),
            ($c['before']['reality']['server_port'] ?? '') . ' → ' . ($c['after']['reality']['server_port'] ?? ''),
            json_encode($c['after']['reality']['extra_names'] ?? null, JSON_UNESCAPED_SLASHES),
        ], $changes));

        if (!$this->option('apply')) {
            $this->info(count($changes) . ' 个节点，预览，没有写库。加 --apply 执行。');
            return self::SUCCESS;
        }

        $file = $this->writeBackup($action, $changes);
        DB::transaction(function () use ($changes) {
            foreach ($changes as $c) {
                $server = Server::lockForUpdate()->findOrFail($c['id']);
                $current = $this->snapshot($server);
                if ($current != $c['before']) {
                    throw new \RuntimeException("节点 {$c['id']} 在预览之后被改过，已全部放弃，请重跑");
                }
                $settings = $server->protocol_settings;
                $settings['reality_settings'] = $c['after']['reality'];
                $server->protocol_settings = $settings;
                $server->port = $c['after']['port'];
                $server->save();
            }
        });
        $this->info(count($changes) . " 个节点已改。备份：{$file}");
        return self::SUCCESS;
    }

    private function planApply(): array
    {
        $newName = strtolower(trim((string) $this->option('new-name')));
        $destPort = (string) (int) $this->option('new-dest-port');
        if ($newName === '' || !$this->option('ports') || (int) $destPort <= 0) {
            throw new \RuntimeException('apply 需要 --new-name 和 --ports');
        }
        $ports = $this->readJson($this->option('ports'));
        $ports = array_change_key_case($ports, CASE_LOWER);

        $changes = [];
        foreach ($this->realityServers() as $server) {
            $before = $this->snapshot($server);
            $old = strtolower((string) ($before['reality']['server_name'] ?? ''));
            foreach ($before['reality']['extra_names'] ?? [] as $extra) {
                if (isset($ports[$extra['server_name']]) || isset($ports[$old])) {
                    throw new \RuntimeException("节点 {$server->id} 已有 extra_names，已在过渡中，不能再 apply");
                }
            }
            if (!isset($ports[$old])) {
                continue;
            }
            $newPort = (int) $ports[$old];
            if ($newPort <= 0 || $newPort > 65535) {
                throw new \RuntimeException("{$old} 的新端口不对");
            }
            $oldDestPort = (string) ($before['reality']['server_port'] ?: '443');
            $after = $before;
            $after['port'] = (string) $newPort;
            $after['reality']['server_name'] = $newName;
            $after['reality']['server_port'] = $destPort;
            $after['reality']['extra_names'] = [['server_name' => $old, 'dest' => "{$old}:{$oldDestPort}"]];
            $changes[] = $this->change($server, $before, $after);
        }
        return $changes;
    }

    private function planRevert(): array
    {
        $changes = [];
        foreach ($this->appliedFrom() as [$server, $applied]) {
            $before = $this->snapshot($server);
            $orig = $applied['before'];
            $now = $applied['after'];
            if (($before['reality']['server_name'] ?? null) !== $now['reality']['server_name']) {
                throw new \RuntimeException("节点 {$server->id} 当前名字不是 apply 后的名字，不动它，请先查清");
            }
            $after = $before;
            $after['port'] = $orig['port'];
            $after['reality']['server_name'] = $orig['reality']['server_name'];
            $after['reality']['server_port'] = $orig['reality']['server_port'];
            $after['reality']['extra_names'] = [[
                'server_name' => $now['reality']['server_name'],
                'dest' => $now['reality']['server_name'] . ':' . $now['reality']['server_port'],
            ]];
            $changes[] = $this->change($server, $before, $after);
        }
        return $changes;
    }

    private function planCleanup(): array
    {
        $changes = [];
        foreach ($this->appliedFrom() as [$server, $applied]) {
            $before = $this->snapshot($server);
            if (empty($before['reality']['extra_names'])) {
                continue;
            }
            $after = $before;
            $after['reality']['extra_names'] = null;
            $changes[] = $this->change($server, $before, $after);
        }
        return $changes;
    }

    /** @return array<int, array{0: Server, 1: array}> */
    private function appliedFrom(): array
    {
        if (!$this->option('from')) {
            throw new \RuntimeException('需要 --from=apply 那一步的备份文件');
        }
        $backup = $this->readJson($this->option('from'));
        if (($backup['action'] ?? null) !== 'apply' || !is_array($backup['changes'] ?? null)) {
            throw new \RuntimeException('--from 不是 apply 的备份文件');
        }
        $out = [];
        foreach ($backup['changes'] as $c) {
            $server = Server::find($c['id']);
            if (!$server) {
                $this->warn("节点 {$c['id']} 已不存在，跳过");
                continue;
            }
            $out[] = [$server, $c];
        }
        return $out;
    }

    private function realityServers()
    {
        return Server::whereIn('type', [Server::TYPE_VLESS, Server::TYPE_TROJAN])->orderBy('id')->get()
            ->filter(fn (Server $s) => (int) data_get($s->protocol_settings, 'tls') === 2);
    }

    private function snapshot(Server $server): array
    {
        return [
            'port' => (string) $server->port,
            'reality' => data_get($server->protocol_settings, 'reality_settings') ?? [],
        ];
    }

    private function change(Server $server, array $before, array $after): array
    {
        $after['reality']['extra_names'] = Server::normalizeRealityExtraNames(
            $after['reality']['extra_names'] ?? null,
            (string) ($after['reality']['server_name'] ?? '')
        );
        return ['id' => $server->id, 'name' => $server->name, 'before' => $before, 'after' => $after];
    }

    private function readJson(string $path): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException("找不到文件 {$path}");
        }
        $data = json_decode(file_get_contents($path), true);
        if (!is_array($data)) {
            throw new \RuntimeException("{$path} 不是 JSON 对象");
        }
        return $data;
    }

    private function writeBackup(string $action, array $changes): string
    {
        $dir = storage_path('app/reality-transition');
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $file = $dir . '/' . $action . '-' . date('Ymd-His') . '.json';
        file_put_contents($file, json_encode(
            ['action' => $action, 'at' => date(DATE_ATOM), 'changes' => $changes],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));
        chmod($file, 0600); // 里面有节点的 REALITY 私钥
        return $file;
    }
}
