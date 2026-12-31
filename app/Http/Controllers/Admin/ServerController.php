<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Xui\Services\InboundProvisioner;
use App\Services\Xui\Services\RealityTargets;
use Illuminate\Support\Facades\Log;
use App\Jobs\DeviseSincJob;
use App\Models\Devise;
use App\Models\Server;
use App\Models\ServerInbound;
use App\Services\Xui\DTO\InboundsDTO;
use App\Services\Xui\Services\ClientService;
use App\Services\Xui\Xui;
use App\Services\Xui\XuiFactory;
use App\Services\Xui\Xui3\Xuiv3Service;
use App\Services\XuiServices;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ServerController extends Controller
{
    public function index()
    {
        $servers = Server::query()->with('inbounds')->orderBy('priority')->paginate(15);
        return view('admin.servers.index',compact('servers'));
    }

    public function create()
    {
        return view('admin.servers.create');
    }

    public function targets(Request $request, RealityTargets $targets)
    {
        $data = $request->validate([
            'source' => ['required', 'in:panel,recommended'],
            'type' => ['required', 'in:https,http'],
            'ip' => ['required', 'string', 'max:253', 'regex:/^[a-zA-Z0-9.-]+$/D'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'folder' => ['required', 'string', 'max:255', 'regex:~^[a-zA-Z0-9_/-]+$~D'],
            'token' => ['required', 'string', 'not_in:0', 'max:2048'],
        ]);
        $server = new Server($request->only('type', 'ip', 'port', 'folder', 'token'));
        return response()->json($targets->choices($server, $data['source']))->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $this->validate($request,[
            'name'=>'required',
            'ip'=>['required', 'string', 'unique:servers,ip'],
            'port'=>'required',
            'folder'=>'required',
            'token' => ['nullable', 'string', 'not_in:0'],
        ]);
        $data = $request->except(['status', 'imbound', 'reality_targets', 'custom_targets', 'inbound_names', 'target_inbounds']);
        $data['flag'] ??= '';
        $data['priority'] ??= 0;
        if ($request->filled('token')) {
            $names = $this->inboundNames($request);
            $data['reality_targets'] = $this->resolveTargets($request, new Server($data));
            if ($names) {
                $data['reality_targets']['remarks'] = $names;
            }
            $data['login'] ??= '';
            $data['password'] ??= '';
            $data['status'] = 'inactive';
            return $this->setup(Server::query()->create($data));
        }
        $server = Server::query()->create($data);

        return $this->updateconnect($server)->setTargetUrl(route('admin.servers.index'));
    }

    private function inboundNames(Request $request): array
    {
        $inputs = $request->validate([
            'inbound_names' => ['sometimes', 'array:xhttp,tcp'],
            'inbound_names.*' => ['nullable', 'string', 'max:128', 'not_regex:/[\x00-\x1F\x7F]/'],
        ]);
        $names = array_filter($inputs['inbound_names'] ?? [], fn ($name) => filled($name));
        Log::debug('Validated inbound names', ['profiles' => array_keys($names)]);
        return $names;
    }

    private function resolveTargets(Request $request, Server $server): array
    {
        $inputs = $request->validate([
            'reality_targets' => ['sometimes', 'array:xhttp,tcp'],
            'reality_targets.*' => ['required', 'string', 'max:259'],
            'custom_targets' => ['sometimes', 'array:xhttp,tcp'],
            'custom_targets.*' => ['nullable', 'string', 'max:259'],
        ]);
        $targets = $inputs['reality_targets'] ?? [];
        if ($server->exists) {
            $targets = array_filter($targets, fn ($value) => $value !== 'keep');
        } else {
            $targets += collect(config('xui.profiles'))->map(fn ($profile) => $profile['target'])->all();
        }
        $verified = [];
        foreach ($targets as $network => $selection) {
            if (isset(config('xui.targets')[$selection])) {
                continue;
            }
            if ($selection !== 'custom') {
                $targets[$network] = app(RealityTargets::class)->resolve($server, $selection);
                if (!$targets[$network]) {
                    throw ValidationException::withMessages(["reality_targets.$network" =>
                        'Выбор устарел или изменились данные панели. Загрузите варианты заново.',
                    ]);
                }
                continue;
            }
            $raw = strtolower(trim($inputs['custom_targets'][$network] ?? ''));
            [$host, $port] = array_pad(explode(':', $raw, 2), 2, '443');
            $field = "custom_targets.$network";
            if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || !preg_match('/\.[a-z][a-z0-9-]+$/D', $host)
                || preg_match('/\.(local|internal|localhost|lan)$/D', $host)
                || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                throw ValidationException::withMessages([$field => 'Укажите публичный домен без https:// и пути, например example.org:443.']);
            }
            $target = $host.':'.(int) $port;
            $verified[$target] ??= app(RealityTargets::class)->verifyRealityTarget($server, $target);
            if (!$verified[$target]) {
                throw ValidationException::withMessages([$field =>
                    'Панель не подтвердила совместимость Target с REALITY. Проверьте домен, доступ к API и поддержку scanRealityTarget или выберите готовый вариант.',
                ]);
            }
            $targets[$network] = $verified[$target];
        }
        return $targets;
    }

    private function setup(Server $server)
    {
        $stage = 'provision';
        try {
            Log::debug('Starting panel setup', ['server_id' => $server->id]);
            app(InboundProvisioner::class)->provision($server, function ($rows, $ids) use ($server, &$stage) {
                $stage = 'links';
                Log::debug('Importing panel links', ['server_id' => $server->id]);
                $templates = XuiFactory::make($server)->connectionTemplates($server, $rows);
                if (!$templates || array_diff($ids, array_column($templates, 'panel_inbound_id'))) {
                    throw new \RuntimeException('Не удалось получить ссылки для обоих подключений.');
                }
                $stage = 'save';
                DB::transaction(function () use ($server, $templates, $ids) {
                    $current = Server::query()->lockForUpdate()->findOrFail($server->id);
                    foreach (['type', 'ip', 'port', 'folder', 'token', 'imbound'] as $field) {
                        if ($current->$field !== $server->$field) {
                            throw new \RuntimeException('Данные сервера изменились. Повторите настройку.');
                        }
                    }
                    $this->syncConnectionTemplates($current, $templates);
                    $current->update(['imbound' => $ids['xhttp'], 'status' => 'active']);
                }, 3);
            });
            $stage = 'queue';
            DeviseSincJob::dispatch($server->refresh())->onQueue('low')->afterCommit();
            Log::info('Panel setup complete', ['server_id' => $server->id]);
            return redirect()->route('admin.servers.index')->with('success', 'Оба подключения настроены.');
        } catch (\Throwable $e) {
            Log::error('Panel setup failed', ['server_id' => $server->id, 'stage' => $stage, 'exception' => $e::class]);
            $message = match (true) {
                $stage === 'queue' => 'Подключения сохранены. Повторите синхронизацию пользователей.',
                $e::class === \RuntimeException::class => $e->getMessage(),
                default => 'Проверьте доступ к панели и повторите настройку.',
            };
            return redirect()->route('admin.servers.index')->with('error', $message);
        }
    }

    public function edit(Server $server)
    {
        return view('admin.servers.create',compact('server'));
    }

    public function update(Request $request, Server $server)
    {
        $this->validate($request,[
            'name'=>'required',
            'ip'=>'required',
            'port'=>'required',
            'folder'=>'required',
            'token' => ['nullable', 'string', 'not_in:0'],
        ]);

        $data = $request->except(['status', 'imbound', 'reality_targets', 'custom_targets', 'inbound_names', 'target_inbounds']);
        if ($request->filled('token')) {
            $data['flag'] ??= '';
            $data['priority'] ??= 0;
            $data['login'] ??= '';
            $data['password'] ??= '';
        }
        $names = $this->inboundNames($request);
        $selections = $request->input('reality_targets', []);
        if (!$server->token || (!$names && is_array($selections) && collect($selections)->every(fn ($value) => $value === 'keep'))) {
            $server->update($data);
            return redirect()->route('admin.servers.index');
        }
        if (!$request->filled('token')) {
            throw ValidationException::withMessages(['reality_targets' => 'Для изменения подключения нужен токен панели.']);
        }
        $candidate = (clone $server)->fill($data);
        if ($candidate->isDirty(['ip', 'port', 'folder', 'type'])) {
            throw ValidationException::withMessages(['reality_targets' => 'Сначала сохраните новый адрес панели отдельно от настроек подключения.']);
        }
        $request->validate([
            'target_inbounds' => ['sometimes', 'array:xhttp,tcp'],
            'target_inbounds.*' => ['nullable', 'integer', 'min:1'],
        ]);
        $changes = $this->resolveTargets($request, $candidate);
        $candidate->reality_targets = $changes + ($server->reality_targets ?? []);
        app(RealityTargets::class)->apply($candidate, array_keys($changes), $request->input('target_inbounds', []), $names);
        if ($candidate->imbound === null && $names) {
            $targets = $candidate->reality_targets;
            $targets['remarks'] = $names + ($targets['remarks'] ?? []);
            $candidate->reality_targets = $targets;
        }
        $candidate->save();
        if ($candidate->imbound === null) {
            return $this->setup($candidate);
        }
        return $this->updateconnect($candidate)->setTargetUrl(route('admin.servers.index'));
    }

    public function destroy(Server $server)
    {
        DB::transaction(function () use ($server) {
            $server = Server::query()->lockForUpdate()->findOrFail($server->id);
            $server->inbounds()->delete();
            $server->delete();
        }, 3);
        return back();
    }

    public function show(Server $server)
    {
        return view('admin.servers.show',compact('server'));
    }
    public function deactivated(Server $server)
    {
        if ($server->imbound === null) {
            return back()->with('error', 'Сначала завершите настройку подключений.');
        }
        if($server->status=='active'){
            $server->update(['status'=>'inactive']);
        }else{
            $server->update(['status'=>'active']);
        }

        return redirect()->route('admin.servers.index');
    }

    public function updateconnect(Server $server)
    {
        try {
            $primary = null;
            $xui = XuiFactory::make($server);
            $inbounds = $xui->getInbounds($server);

            if ($inbounds === null) {
                $server->update(['status' => 'inactive']);
                return back()->with('error', 'Сервер не доступен '.$server->name);
            }
            $panelInbounds = $inbounds->json('obj');
            if (!$inbounds->successful() || !is_array($panelInbounds) || !$panelInbounds) {
                return back()->with('error', 'Не удалось получить входящие подключения сервера '.$server->name);
            }

            if ($xui instanceof Xuiv3Service) {
                $templates = $inbounds->json('success') === true
                    ? $xui->connectionTemplates($server, $panelInbounds)
                    : null;
            } else {
                $primary = collect($panelInbounds)->first(fn ($row) =>
                    ($row['enable'] ?? true) && filter_var($row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                );
                if (!$primary || $inbounds->json('success') === false) {
                    return back()->with('error', 'В панели нет доступного включённого подключения.');
                }
                $links = $xui->subTemplate($server, $panelInbounds);
                $templates = $links
                    ? array_map(fn (string $link) => ['sub_template' => $link], $links)
                    : null;
            }
        } catch (ConnectionException $exception) {
            report($exception);
            return back()->with('error', 'Не удалось обновить подключения сервера '.$server->name);
        }

        if ($templates === null) {
            return back()->with('error', 'Не удалось получить шаблоны подключений сервера '.$server->name);
        }

        if ($primary && $server->imbound === null) {
            DB::transaction(function () use ($server, $templates, $primary) {
                $current = Server::query()->lockForUpdate()->findOrFail($server->id);
                if ($current->imbound === null && !$current->token) {
                    $this->syncConnectionTemplates($current, $templates);
                    $current->update(['imbound' => $primary['id']]);
                    DeviseSincJob::dispatch($current)->onQueue('low')->afterCommit();
                }
            });
        } else {
            $this->syncConnectionTemplates($server, $templates);
        }

        return back()->with('success', 'Подключения успешно обновлены '.$server->name);
    }

    private function syncConnectionTemplates(Server $server, array $templates): void
    {
        DB::transaction(function () use ($server, $templates) {
            $server = Server::query()->lockForUpdate()->findOrFail($server->id);
            $existing = $server->inbounds()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $retainedIds = [];
            $byInbound = collect($templates)->countBy(fn (array $attributes) => $attributes['panel_inbound_id'] ?? '');
            $byTemplate = collect($templates)->countBy('sub_template');

            foreach ($templates as $attributes) {
                $inboundId = $attributes['panel_inbound_id'] ?? null;
                $template = $attributes['sub_template'];
                $sameInbound = $existing->where('panel_inbound_id', $inboundId);
                $connection = $sameInbound->firstWhere('sub_template', '===', $template);

                if (!$connection && $inboundId !== null) {
                    if ($byInbound[$inboundId] === 1 && $sameInbound->count() === 1) {
                        $connection = $sameInbound->first();
                    } elseif ($byTemplate[$template] === 1) {
                        $legacyMatches = $existing->whereNull('panel_inbound_id')->where('sub_template', '===', $template);
                        $connection = $legacyMatches->count() === 1 ? $legacyMatches->first() : null;
                    }
                }

                if ($connection) {
                    $connection->update($attributes);
                    $existing->forget($connection->id);
                } else {
                    $connection = $server->inbounds()->create($attributes);
                }
                $retainedIds[] = $connection->id;
            }

            $server->inbounds()->whereNotIn('id', $retainedIds)->delete();
        }, 3);
    }

    public function resyncuser(Server $server)
    {
        DeviseSincJob::dispatch($server)->onQueue('low');
        return back();

    }

    public function addInbound(Server $server)
    {
        abort_unless($server->token && $server->imbound === null, 409);
        Log::warning('Retrying panel setup', ['server_id' => $server->id]);
        return $this->setup($server);
    }

    public function resetTraffik(ClientService $clientService)
    {
        $servers= Server::query()->get();
        $clientService->resetAllTraffics($servers);
        Devise::query()->update(['trafik' => 0]);
        return back();
    }

    public function list()
    {
        $myServers = Server::query()->with('inbounds')
            ->activate()
            ->orderBy('priority')->get();
        $servers=[];
        foreach($myServers as $server) {
            $xui = XuiFactory::make($server);
            $servers[] = $xui->status($server)->toArray();

        }
        return response()->json($servers);
    }
}
