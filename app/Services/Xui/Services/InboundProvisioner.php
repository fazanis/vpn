<?php

namespace App\Services\Xui\Services;

use App\Models\Server;
use App\Services\Xui\Xui3\Xuiv3Service;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class InboundProvisioner
{
    public function __construct(private Xuiv3Service $panel) {}

    public function provision(Server $server, callable $save): void
    {
        Log::debug('Starting inbound provisioning', ['server_id' => $server->id]);
        $endpoint = strtolower($server->ip).':'.$server->port.'/'.trim($server->folder, '/');
        $lock = Cache::lock('xui:setup:'.hash('sha256', $endpoint), 600);
        if (!$lock->get()) {
            throw new RuntimeException('Настройка панели уже выполняется.');
        }
        try {
            $server->refresh();
            if (!$server->token || $server->imbound !== null) {
                throw new RuntimeException('Повторная настройка недоступна.');
            }
            $rows = $this->read($server);
            $ids = $this->match($rows, $server);
            foreach (config('xui.profiles') as $network => $profile) {
                $attempted = [];
                while (!isset($ids[$network])) {
                    $port = $profile['port'] ?? $this->choosePort($rows, $server, $attempted);
                    $attempted[] = $port;
                    $response = $this->panel->createInbound($server, $network, $port);
                    // Even a lost response may have applied the write.
                    $rows = $this->read($server);
                    $ids = $this->match($rows, $server);
                    if (isset($ids[$network])) {
                        Log::info('Inbound confirmed', ['server_id' => $server->id, 'id' => $ids[$network], 'port' => $port]);
                        break;
                    }
                    $rejected = $response?->json('success') === false;
                    $occupied = in_array($port, array_column($rows, 'port'), true)
                        || preg_match('/port.*(used|occupied|exist|in use)|порт.*занят/iu', (string) $response?->json('msg'));
                    if ($network !== 'tcp' || !$rejected || !$occupied || count($attempted) >= 5) {
                        throw new RuntimeException("Панель не подтвердила подключение $network на порту $port.");
                    }
                    Log::warning('Retrying occupied inbound port', ['port' => $port]);
                }
            }
            if (count($ids) !== count(config('xui.profiles'))) {
                throw new RuntimeException('Панель вернула неполный список подключений.');
            }
            $save($rows, $ids);
        } finally {
            $lock->release();
            Log::debug('Released panel lock', ['server_id' => $server->id]);
        }
    }

    private function read(Server $server): array
    {
        Log::debug('Reading panel listeners', ['server_id' => $server->id]);
        $response = $this->panel->getInbounds($server);
        $rows = $response?->json('obj');
        if (!$response?->successful() || $response->json('success') !== true || !is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Не удалось получить список подключений.');
        }
        $seen = [];
        foreach ($rows as $row) {
            if (!is_int($row['id'] ?? null) || $row['id'] < 1 || isset($seen[$row['id']])
                || !is_int($row['port'] ?? null) || $row['port'] < 0 || $row['port'] > 65535
                || !is_bool($row['enable'] ?? null) || empty($row['protocol'])) {
                throw new RuntimeException('Некорректные данные подключения в панели.');
            }
            $seen[$row['id']] = true;
        }
        return $rows;
    }

    private function choosePort(array $rows, Server $server, array $attempted): int
    {
        $min = config('xui.port_min');
        $max = config('xui.port_max');
        if ($min < 1024 || $max > 65535 || $min > $max) {
            throw new RuntimeException('Проверьте диапазон XUI_PORT_MIN и XUI_PORT_MAX.');
        }
        $taken = array_flip([...array_column($rows, 'port'), ...$attempted, (int) $server->port, 12374, 443]);
        $start = random_int($min, $max);
        $port = $start;
        do {
            if (!isset($taken[$port])) {
                return $port;
            }
            $port = $port === $max ? $min : $port + 1;
        } while ($port !== $start);
        throw new RuntimeException('В заданном диапазоне нет свободных портов.');
    }

    private function decode(mixed $value): array
    {
        $data = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($data)) {
            throw new RuntimeException('Панель вернула некорректные настройки.');
        }
        return $data;
    }

    private function match(array $rows, Server $server): array
    {
        $ids = [];
        $ports = array_count_values(array_column($rows, 'port'));
        if ((int) $server->port === 443) {
            throw new RuntimeException('Порт 443 занят панелью.');
        }
        foreach ($rows as $row) {
            $port = $row['port'];
            if ($port !== 443 && $row['protocol'] !== 'vless') {
                continue;
            }
            $stream = $this->decode($row['streamSettings'] ?? null);
            $reality = $stream['realitySettings'] ?? [];
            $network = $port === 443 ? 'xhttp' : 'tcp';
            $profile = $server->inboundProfile($network);
            if ($network === 'tcp' && (($stream['network'] ?? '') !== 'tcp'
                || ($reality['target'] ?? '') !== $profile['target'])) {
                continue;
            }
            $settings = $this->decode($row['settings'] ?? null);
            $sniffing = $this->decode($row['sniffing'] ?? null);
            $transport = $stream[$network.'Settings'] ?? [];
            $client = $reality['settings'] ?? [];
            if ($ports[$port] !== 1 || isset($ids[$network]) || !$row['enable'] || !$port || $port === (int) $server->port
                || $row['protocol'] !== 'vless' || ($row['listen'] ?? '') !== ''
                || ($stream['network'] ?? '') !== $network || ($stream['security'] ?? '') !== 'reality'
                || ($reality['target'] ?? '') !== $profile['target']
                || ($reality['serverNames'] ?? []) !== $profile['serverNames']
                || ($client['fingerprint'] ?? '') !== 'firefox' || ($client['spiderX'] ?? '') !== $profile['spiderX']
                || ($reality['show'] ?? false) !== false || ($reality['xver'] ?? 0) !== 0
                || ($reality['maxTimediff'] ?? 0) !== 0 || !empty($reality['minClientVer'])
                || !empty($reality['maxClientVer']) || !empty($client['serverName'])
                || !is_array($reality['shortIds'] ?? null)
                || empty($reality['privateKey']) || empty($client['publicKey']) || empty($reality['shortIds'])
                || empty($reality['mldsa65Seed']) || empty($client['mldsa65Verify'])
                || ($sniffing['enabled'] ?? null) !== false
                || ($settings['decryption'] ?? '') !== 'none' || ($settings['encryption'] ?? '') !== 'none'
                || !collect($profile['settings'] ?? [])->every(fn ($v, $k) => ($settings[$k] ?? null) === $v)
                || !collect($profile['transport'])->every(fn ($v, $k) => ($transport[$k] ?? null) === $v)) {
                Log::warning('Conflicting inbound', ['port' => $port, 'id' => $row['id']]);
                throw new RuntimeException("Конфликт настроек на порту $port. Проверьте подключение в панели.");
            }
            if (isset($server->reality_targets['remarks'][$network]) && ($row['remark'] ?? '') !== $profile['remark']) {
                Log::warning('Inbound name mismatch', ['id' => $row['id'], 'port' => $port]);
                throw new RuntimeException("Название подключения на порту $port отличается. Проверьте его в панели.");
            }
            $ids[$network] = $row['id'];
            Log::info('Matched inbound', ['port' => $port, 'id' => $row['id']]);
        }
        return $ids;
    }
}
