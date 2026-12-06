<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\DeviseSincJob;
use App\Models\Devise;
use App\Models\Server;
use App\Models\ServerInbound;
use App\Services\Xui\DTO\InboundsDTO;
use App\Services\Xui\Services\ClientService;
use App\Services\Xui\Xui;
use App\Services\Xui\XuiFactory;
use App\Services\XuiServices;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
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

    public function store(Request $request)
    {
        $this->validate($request,[
            'name'=>'required',
            'ip'=>'required',
            'port'=>'required',
            'folder'=>'required',
            'imbound'=>['required','integer']
        ]);
        $server = Server::query()->create($request->all());

        $this->updateconnect($server);

        DeviseSincJob::dispatch($server)->onQueue('low');

        return redirect()->route('admin.servers.index');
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
            'imbound'=>['required','integer']
        ]);

        $server->update($request->all());

        return redirect()->route('admin.servers.index');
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
            $xui = XuiFactory::make($server);
            $inbounds = $xui->getInbounds($server);

            if ($inbounds === null) {
                $server->update(['status' => 'inactive']);
                return back()->with('error', 'Сервер не доступен '.$server->name);
            }
            if (!$inbounds->json('obj')) {
                return back()->with('error', 'Настройте входящие подключения в панели 3x-ui для сервера '.$server->name);
            }

            $templates = $xui->subTemplate($server);
        } catch (ConnectionException $exception) {
            report($exception);
            return back()->with('error', 'Не удалось обновить подключения сервера '.$server->name);
        }

        if (!$templates) {
            return back()->with('error', 'Не удалось получить шаблоны подключений сервера '.$server->name);
        }

        $this->syncConnectionTemplates($server, $templates);

        return back()->with('success', 'Подключения успешно обновлены '.$server->name);
    }

    private function syncConnectionTemplates(Server $server, array $templates): void
    {
        DB::transaction(function () use ($server, $templates) {
            $server = Server::query()->lockForUpdate()->findOrFail($server->id);
            $existing = $server->inbounds()->orderBy('id')->lockForUpdate()->get()->groupBy('sub_template');
            $retainedIds = [];

            foreach ($templates as $template) {
                $connection = $existing->get($template)?->shift()
                    ?? $server->inbounds()->create(['sub_template' => $template]);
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

    public function addInbound(Server $server,XuiFactory $xuiFactory)
    {
        $xui = $xuiFactory->make($server);
        $xui->createInbound($server);
        DeviseSincJob::dispatch($server)->onQueue('low');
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
