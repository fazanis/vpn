<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ServerInbound;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ConnectionController extends Controller
{
    public function index(): View
    {
        $connections = ServerInbound::query()->inSubscriptionOrder()->with('server')->get()
            ->map(function (ServerInbound $connection) {
                $address = parse_url($connection->sub_template ?? '') ?: [];
                parse_str($address['query'] ?? '', $options);

                return [
                    'id' => (string) $connection->id,
                    'name' => $connection->panel_remark,
                    'panelInboundId' => $connection->panel_inbound_id,
                    'serverName' => trim($connection->server->flag.' '.$connection->server->name),
                    'active' => $connection->server->status === 'active',
                    'protocol' => $address['scheme'] ?? '—',
                    'transport' => is_string($options['type'] ?? null) ? $options['type'] : '',
                    'address' => ($address['host'] ?? '').(isset($address['port']) ? ':'.$address['port'] : ''),
                ];
            });

        return view('admin.connections.index', compact('connections'));
    }

    public function update(Request $request): RedirectResponse
    {
        $payload = $request->validate(['order' => ['required', 'json']]);
        $data = Validator::make(['order' => json_decode($payload['order'])], [
            'order' => ['required', 'array', 'list'],
            'order.*' => ['required', 'integer', 'distinct'],
        ])->validate();
        $order = array_map('intval', $data['order']);

        DB::transaction(function () use ($order) {
            $connections = ServerInbound::query()->whereHas('server')
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if (count($order) !== $connections->count() || array_diff($order, $connections->keys()->all())) {
                throw ValidationException::withMessages([
                    'order' => 'Список подключений изменился. Проверьте порядок и сохраните его заново.',
                ]);
            }

            foreach ($order as $index => $id) {
                $connections[$id]->position = $index + 1;
                $connections[$id]->save();
            }
        }, 3);

        return redirect()->route('admin.connections.index')->with('success', 'Порядок подключений сохранён.');
    }
}
