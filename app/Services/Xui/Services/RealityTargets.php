<?php

namespace App\Services\Xui\Services;

use App\Models\Server;
use App\Services\Xui\HttpClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class RealityTargets
{
    public function __construct(private HttpClient $http) {}

    private function cacheKey(Server $server, string $batch): string
    {
        $scope = [auth()->id(), $server->type, $server->ip, (int) $server->port, $server->folder, $server->token, $batch];
        return 'reality:'.hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
    }

    public function choices(Server $server, string $source): array
    {
        $inbounds = [];
        $message = null;
        if ($source === 'panel') {
            $rows = $this->rows($server, 'inbounds/list/slim');
            $inbounds = $this->listeners($rows);
            $options = $this->existing($rows);
        } else {
            [$options, $message] = $this->recommended($server);
        }
        if (!$options) {
            return compact('options', 'inbounds', 'message');
        }
        $batch = bin2hex(random_bytes(16));
        foreach ($options as $index => $option) {
            $options[$index]['value'] = "choice:$batch:$index";
        }
        Cache::put($this->cacheKey($server, $batch), $options, now()->addMinutes(15));
        return compact('options', 'inbounds', 'message');
    }

    public function resolve(Server $server, string $value): ?array
    {
        if (!preg_match('/^choice:([a-f0-9]{32}):([0-9]+)$/D', $value, $match)) {
            return null;
        }
        $options = Cache::get($this->cacheKey($server, $match[1]), []);
        $option = $options[$match[2]] ?? null;
        if (!$option) {
            return null;
        }
        Log::debug('Resolved cached REALITY selection');
        return ['target' => $option['target'], 'serverNames' => $option['serverNames']];
    }

    private function transport(mixed $network): ?string
    {
        return match (is_string($network) ? strtolower($network) : null) {
            'xhttp', 'splithttp' => 'xhttp',
            'tcp', 'raw' => 'tcp',
            default => null,
        };
    }

    private function stream(array $row): array
    {
        $stream = $row['streamSettings'] ?? null;
        if (is_string($stream)) {
            $stream = json_decode($stream, true);
        }
        return is_array($stream) ? $stream : [];
    }

    private function listeners(array $rows): array
    {
        $listeners = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $port = filter_var($row['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            $stream = $this->stream($row);
            $network = $this->transport($stream['network'] ?? null);
            if (!$id || !$port || !$network) {
                continue;
            }
            $reason = match (true) {
                ($row['enable'] ?? false) !== true => 'выключено',
                ($row['protocol'] ?? '') !== 'vless' => 'не VLESS',
                ($stream['security'] ?? '') !== 'reality' => 'без REALITY',
                default => null,
            };
            $settings = $stream['realitySettings'] ?? [];
            $target = $settings['target'] ?? $settings['dest'] ?? null;
            $listeners[$id] = [
                'id' => $id,
                'network' => $network,
                'port' => $port,
                'remark' => is_string($row['remark'] ?? null) ? $row['remark'] : '',
                'target' => is_string($target) ? $target : null,
                'reason' => $reason,
            ];
        }
        return array_values($listeners);
    }

    private function candidates(Server $server, array $rows): array
    {
        $byNetwork = [];
        $byId = collect($rows)->keyBy('id');
        foreach ($this->listeners($rows) as $listener) {
            if ($listener['reason'] !== null) {
                continue;
            }
            ['id' => $id, 'network' => $network, 'port' => $port] = $listener;
            $row = $byId[$id];
            $stream = $this->stream($row);
            // Incomplete setup must not adopt a pre-existing, unrelated listener.
            if ($server->imbound === null && (
                ($stream['realitySettings']['settings']['spiderX'] ?? null) !== config("xui.profiles.$network.spiderX")
                || ($row['remark'] ?? '') !== $server->inboundProfile($network)['remark']
                || ($network === 'xhttp') !== ($port === 443)
            )) {
                continue;
            }
            $byNetwork[$network][$id] = [
                'port' => $port,
                'remark' => is_string($row['remark'] ?? null) ? $row['remark'] : '',
            ];
        }
        return $byNetwork;
    }

    public function apply(Server $server, array $networks, array $selected = [], array $names = []): void
    {
        $endpoint = strtolower($server->ip).':'.$server->port.'/'.trim($server->folder, '/');
        $lock = Cache::lock('xui:setup:'.hash('sha256', $endpoint), 120);
        if (!$lock->get()) {
            throw ValidationException::withMessages(['reality_targets' => 'Панель уже настраивается. Повторите позже.']);
        }
        try {
            $rows = $this->rows($server, 'inbounds/list');
            $candidates = $this->candidates($server, $rows);
            $updates = [];
            $errors = [];
            foreach (array_unique(array_merge($networks, array_keys($names))) as $network) {
                $matches = $candidates[$network] ?? [];
                $field = "reality_targets.$network";
                $label = strtoupper($network);
                if (!$matches) {
                    if ($server->imbound !== null) {
                        $errors[$field] = "В панели нет включённого подключения VLESS + $label + REALITY.";
                    }
                    continue;
                }
                $id = $selected[$network] ?? (count($matches) === 1 ? array_key_first($matches) : null);
                if (!isset($matches[$id])) {
                    $errors[$field] = "Выберите подключение $label по названию и порту.";
                    continue;
                }
                $id = (int) $id;
                $response = $this->http->request('get', $server, "panel/api/inbounds/get/$id");
                $inbound = $response?->object()?->obj ?? null;
                $stream = $inbound->streamSettings ?? null;
                $encoded = is_string($stream);
                if ($encoded) {
                    $stream = json_decode($stream);
                }
                $reality = $stream->realitySettings ?? null;
                if (!$response?->successful() || $response->json('success') !== true
                    || (int) ($inbound->id ?? 0) !== $id || (int) ($inbound->port ?? 0) !== $matches[$id]['port']
                    || ($inbound->protocol ?? null) !== 'vless' || ($inbound->enable ?? false) !== true
                    || $this->transport($stream->network ?? null) !== $network || ($stream->security ?? '') !== 'reality'
                    || !isset($inbound->settings, $inbound->sniffing) || empty($reality->privateKey)) {
                    throw ValidationException::withMessages([$field => 'Не удалось прочитать полные настройки подключения.']);
                }
                $rename = isset($names[$network]) && $names[$network] !== ($inbound->remark ?? '');
                $profile = in_array($network, $networks, true) ? $server->inboundProfile($network) : null;
                $retarget = $profile && (($reality->target ?? $reality->dest ?? null) !== $profile['target']
                    || ($reality->serverNames ?? null) !== $profile['serverNames']);
                if (!$rename && !$retarget) {
                    continue;
                }
                if ($rename) {
                    $inbound->remark = $names[$network];
                }
                if ($retarget) {
                    if (isset($reality->dest)) {
                        $reality->dest = $profile['target'];
                    }
                    if (!isset($reality->dest) || isset($reality->target)) {
                        $reality->target = $profile['target'];
                    }
                    $reality->serverNames = $profile['serverNames'];
                    if (!empty($reality->settings->serverName) && !in_array($reality->settings->serverName, $profile['serverNames'], true)) {
                        $reality->settings->serverName = $profile['serverNames'][0];
                    }
                    $inbound->streamSettings = $encoded ? json_encode($stream, JSON_THROW_ON_ERROR) : $stream;
                }
                Log::debug('Prepared inbound changes', ['inbound_id' => $id, 'rename' => $rename, 'retarget' => $retarget]);
                unset($inbound->clientStats, $inbound->clearFallbacks);
                $updates[$id] = (array) $inbound;
            }
            if ($errors) {
                Log::warning('REALITY inbound selection required', ['server_id' => $server->id, 'counts' => array_map('count', $candidates)]);
                session()->flash('target_inbounds_'.$server->id, $candidates);
                throw ValidationException::withMessages($errors);
            }
            foreach ($updates as $id => $payload) {
                Log::debug('Updating REALITY inbound', ['server_id' => $server->id, 'inbound_id' => $id]);
                $response = $this->http->request('post', $server, "panel/api/inbounds/update/$id", $payload);
                if (!$response?->successful() || $response->json('success') !== true) {
                    Log::warning('REALITY inbound update unconfirmed', ['inbound_id' => $id]);
                    throw ValidationException::withMessages(['reality_targets' =>
                        "Панель не подтвердила изменение подключения №$id. Часть изменений могла примениться. Повторите сохранение.",
                    ]);
                }
                Log::info('Panel confirmed inbound update', ['server_id' => $server->id, 'inbound_id' => $id]);
            }
        } finally {
            $lock->release();
        }
    }

    private function existing(array $rows): array
    {
        $options = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $stream = $this->stream($row);
            if (($row['enable'] ?? true) !== true || ($stream['security'] ?? null) !== 'reality') {
                continue;
            }
            $settings = $stream['realitySettings'] ?? [];
            $options[] = [
                'target' => $settings['target'] ?? $settings['dest'] ?? null,
                'serverNames' => $settings['serverNames'] ?? [],
                'network' => $this->transport($stream['network'] ?? null),
                'inboundId' => (int) ($row['id'] ?? 0),
                'port' => (int) ($row['port'] ?? 0),
            ];
        }
        Log::debug('Read panel targets', ['count' => count($options)]);
        return $this->normalize($options);
    }

    private function recommended(Server $server): array
    {
        Log::debug('Requesting default REALITY candidates');
        $rows = $this->rows($server, 'server/scanRealityTargets');
        $options = [];
        $rejected = ['incompatible' => 0, 'certificate' => 0, 'invalid' => 0];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['privateTarget'] ?? false) !== false) {
                $rejected['invalid']++;
                continue;
            }
            if (($row['feasible'] ?? null) !== true) {
                $rejected['incompatible']++;
                continue;
            }
            if (($row['certValid'] ?? false) !== true || ($row['certChainValid'] ?? true) !== true) {
                $rejected['certificate']++;
                continue;
            }
            $option = $this->verifiedTarget($row);
            if (!$option) {
                $rejected['invalid']++;
                continue;
            }
            $latency = $row['latencyMs'] ?? null;
            $option['latencyMs'] = is_numeric($latency) && $latency >= 0 ? (int) round((float) $latency) : null;
            $key = $option['target'];
            if (!isset($options[$key]) || ($option['latencyMs'] ?? PHP_INT_MAX) < ($options[$key]['latencyMs'] ?? PHP_INT_MAX)) {
                $options[$key] = $option;
            }
        }
        $options = collect($options)->sortBy(fn ($item) => $item['latencyMs'] ?? PHP_INT_MAX)->values()->all();
        Log::debug('Processed REALITY results', ['received' => count($rows), 'accepted' => count($options)] + $rejected);
        $message = null;
        if (!$rows) {
            $message = 'Панель вернула пустой список. Проверьте список кандидатов REALITY в настройках 3X-UI.';
        } elseif (!$options) {
            $message = sprintf('Получено от панели: %d. Не прошли проверку REALITY: %d, проверку сертификата: %d, нет подходящего публичного адреса или данных: %d.',
                count($rows), $rejected['incompatible'], $rejected['certificate'], $rejected['invalid']);
        }
        return [$options, $message];
    }

    public function verifyRealityTarget(Server $server, string $target): ?array
    {
        Log::debug('Checking custom REALITY target');
        $response = $this->http->request('post', $server, 'panel/api/server/scanRealityTarget',
            ['target' => $target], asForm: true);
        $row = $response?->json('obj');
        $option = $response?->successful() && $response->json('success') === true && is_array($row)
            ? $this->verifiedTarget($row) : null;
        if (!$option || $option['target'] !== $target) {
            Log::warning('REALITY target verification failed', ['status' => $response?->status()]);
            return null;
        }
        return $option;
    }

    private function verifiedTarget(array $row): ?array
    {
        if (($row['feasible'] ?? null) !== true || ($row['privateTarget'] ?? false) !== false
            || ($row['certValid'] ?? false) !== true || ($row['certChainValid'] ?? true) !== true) {
            return null;
        }
        $target = $row['target'] ?? $row['host'] ?? null;
        if (!is_string($target)) {
            return null;
        }
        [$host, $port] = array_pad(explode(':', strtolower(trim($target)), 2), 2, null);
        $port ??= $row['port'] ?? 443;
        if (!$this->domain($host) || (!is_int($port) && !is_string($port))
            || !ctype_digit((string) $port) || (int) $port < 1 || (int) $port > 65535
            || (isset($row['port']) && (string) $row['port'] !== (string) $port)) {
            return null;
        }

        // 3X-UI omits wildcard SANs even after verifying the concrete host.
        if (isset($row['host'])) {
            if (!is_string($row['host']) || strtolower(trim($row['host'])) !== $host) {
                return null;
            }
        } else {
            $names = $row['serverNames'] ?? [];
            $wildcard = '*.'.explode('.', $host, 2)[1];
            if (!is_array($names) || !collect($names)->contains(fn ($name) =>
                is_string($name) && in_array(strtolower(trim($name)), [$host, $wildcard], true))) {
                return null;
            }
        }
        return ['target' => $host.':'.(int) $port, 'serverNames' => [$host]];
    }

    private function domain(mixed $host): bool
    {
        return is_string($host) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && preg_match('/\.[a-z][a-z0-9-]+$/iD', $host)
            && !preg_match('/\.(local|internal|localhost|lan)$/iD', $host);
    }

    private function normalize(array $options): array
    {
        $unique = [];
        foreach ($options as $option) {
            if (!is_string($option['target']) || !is_array($option['serverNames'])) {
                continue;
            }
            [$host, $port] = array_pad(explode(':', strtolower(trim($option['target'])), 2), 2, '443');
            if (!$this->domain($host) || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                continue;
            }
            $names = [];
            foreach ($option['serverNames'] as $name) {
                if (!is_string($name)) {
                    continue;
                }
                $name = strtolower(trim($name));
                if ($this->domain($name)) {
                    $names[$name] = $name;
                }
            }
            if (!$names) {
                continue;
            }
            $option['target'] = $host.':'.(int) $port;
            $option['serverNames'] = array_values($names);
            if (!in_array($option['network'], ['xhttp', 'tcp'], true)) {
                $option['network'] = null;
            }
            $key = $option['target'].'|'.implode(',', $names);
            $unique[$key.'|'.$option['network'].'|'.$option['inboundId'].'|'.$option['port']] = $option;
        }
        return array_values($unique);
    }

    private function rows(Server $server, string $path): array
    {
        $scan = $path === 'server/scanRealityTargets';
        $response = $this->http->request($scan ? 'post' : 'get', $server, 'panel/api/'.$path,
            asForm: $scan, timeout: $scan ? 35 : 10);
        if ($path === 'inbounds/list/slim' && $response && !in_array($response->status(), [401, 403], true)
            && (!$response->successful() || $response->json('success') !== true || !is_array($response->json('obj')))) {
            return $this->rows($server, 'inbounds/list');
        }
        $rows = $response?->json('obj');
        if (!$response?->successful() || $response->json('success') !== true || !is_array($rows) || !array_is_list($rows)) {
            Log::warning('Target lookup failed', ['operation' => $path, 'status' => $response?->status()]);
            $message = match (true) {
                in_array($response?->status(), [401, 403], true) => 'Панель отклонила токен. Проверьте права доступа.',
                $scan => 'Подбор недоступен. Попробуйте загрузить Target из панели или выберите готовый вариант.',
                default => 'Не удалось получить данные. Проверьте адрес панели и токен.',
            };
            throw ValidationException::withMessages(['source' => $message]);
        }
        return $rows;
    }
}
