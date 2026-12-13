<?php

use App\Models\Devise;
use App\Models\Server;
use App\Models\ServerInbound;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('associates v3 links with the requested inbound and shows its remark while preserving positions', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $server = Server::factory()->create(['token' => 'panel-token', 'status' => 'active', 'flag' => '🇩🇪']);
    $legacy = ServerInbound::factory()->for($server)->create([
        'sub_template' => 'vless://{uiid}@same.example:443?type=tcp',
        'position' => 3,
    ]);
    $registered = ServerInbound::factory()->for($server)->create([
        'panel_inbound_id' => 72,
        'panel_remark' => 'Старое название',
        'sub_template' => 'vless://{uiid}@old.example:443?type=xhttp',
        'position' => 1,
    ]);
    $clients = [];
    Http::fake(function (Request $request) use (&$clients) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/inbounds/list')) {
            return Http::response(['success' => true, 'obj' => [
                ['id' => 41, 'port' => 443, 'remark' => 'Основной TCP'],
                ['id' => 72, 'port' => 443, 'remark' => 'Резерв 🇫🇮 #1'],
            ]]);
        }
        if (str_ends_with($path, '/clients/add')) {
            expect($request['inboundIds'])->toHaveCount(1);
            $clients[$request['client']['subId']] = $request['inboundIds'][0];

            return Http::response(['success' => true]);
        }
        if (str_contains($path, '/clients/subLinks/')) {
            $id = basename($path);
            $type = match ($clients[$id]) {
                41 => 'tcp',
                72 => 'xhttp',
            };

            return Http::response([
                'success' => true,
                'obj' => ["vless://{$id}@same.example:443?type={$type}#ignored"],
            ]);
        }

        expect($path)->toContain('/clients/del/settings-');

        return Http::response(['success' => true]);
    });

    $this->actingAs($admin)->get(route('admin.server.updateconnect', $server))->assertSessionHas('success');

    expect($legacy->fresh()->panel_inbound_id)->toBe(41)
        ->and($legacy->fresh()->position)->toBe(3)
        ->and($registered->fresh()->panel_remark)->toBe('Резерв 🇫🇮 #1')
        ->and($registered->fresh()->position)->toBe(1)
        ->and($registered->fresh()->sub_template)->toBe('vless://{uiid}@same.example:443?type=xhttp');
    Http::assertSentCount(7);

    $this->withoutVite()->get(route('admin.connections.index'))
        ->assertOk()->assertViewHas('connections', fn ($connections) => $connections->first()['name'] === 'Резерв 🇫🇮 #1');

    $user = User::factory()->create(['is_admin' => false, 'referred_by' => null]);
    Subscription::factory()->create([
        'user_id' => $user->id,
        'status' => Subscription::STATUS_ACTIVE,
        'expires_at' => now()->addMonth(),
    ]);
    $device = Devise::factory()->create(['user_id' => $user->id]);

    $this->get('/sub/'.$device->ui_id, ['User-Agent' => 'Happ'])->assertOk()
        ->assertSeeInOrder(['#'.rawurlencode('Резерв 🇫🇮 #1'), '#🇩🇪'.rawurlencode('Основной TCP')], false)
        ->assertDontSee('#🇩🇪'.rawurlencode('Резерв 🇫🇮 #1'), false)
        ->assertDontSee('#ignored', false);
});

it('preserves existing records and removes temporary clients when a v3 refresh is incomplete', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $server = Server::factory()->create(['token' => 'panel-token', 'status' => 'active']);
    $saved = ServerInbound::factory()->for($server)->create([
        'panel_inbound_id' => 1,
        'panel_remark' => 'Сохранённое название',
        'position' => 4,
    ]);
    $clients = [];
    $removed = [];
    Http::fake(function (Request $request) use (&$clients, &$removed) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/inbounds/list')) {
            return Http::response(['success' => true, 'obj' => [
                ['id' => 1, 'remark' => 'Новое название'],
                ['id' => 2, 'remark' => 'Второе подключение'],
            ]]);
        }
        if (str_ends_with($path, '/clients/add')) {
            $clients[$request['client']['subId']] = $request['inboundIds'][0];

            return Http::response(['success' => true]);
        }
        if (str_contains($path, '/clients/subLinks/')) {
            $id = basename($path);

            return $clients[$id] === 1
                ? Http::response(['success' => true, 'obj' => ["vless://{$id}@new.example:443"]])
                : Http::response(['success' => false], 500);
        }

        $removed[] = basename($path);

        return Http::response(['success' => true]);
    });

    $this->actingAs($admin)->get(route('admin.server.updateconnect', $server))->assertSessionHas('error');

    expect($removed)->toBe(array_map(fn (string $id) => 'settings-'.$id, array_keys($clients)))
        ->and($saved->fresh()->panel_remark)->toBe('Сохранённое название')
        ->and($saved->fresh()->position)->toBe(4)
        ->and($server->inbounds()->count())->toBe(1);
});
