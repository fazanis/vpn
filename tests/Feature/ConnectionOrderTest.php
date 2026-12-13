<?php

use App\Models\Devise;
use App\Models\Server;
use App\Models\ServerInbound;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Xui\Xui2\Xuiv2Service;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;

function connectionOrderPayload(string $html): array
{
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $mount = $document->getElementById('connection-order');

    return json_decode($mount->getAttribute('data-connections'), true, flags: JSON_THROW_ON_ERROR);
}

it('uses server priority before a custom order is saved', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $laterServer = Server::factory()->create(['name' => 'Later region', 'priority' => 20]);
    $firstServer = Server::factory()->create(['name' => 'First region', 'priority' => 10]);
    $later = ServerInbound::factory()->for($laterServer)->create();
    $first = ServerInbound::factory()->for($firstServer)->create();
    $second = ServerInbound::factory()->for($firstServer)->create();

    $response = $this->withoutVite()->actingAs($admin)->get(route('admin.connections.index'))
        ->assertOk();
    $payload = connectionOrderPayload($response->getContent());

    expect(array_column($payload, 'id'))->toBe([(string) $first->id, (string) $second->id, (string) $later->id])
        ->and($payload[0]['serverName'])->toContain('First region')
        ->and($payload[0])->not->toHaveKey('sub_template');
});

it('renders the mobile sidebar inside the body that AdminLTE toggles', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $page = $this->withoutVite()->actingAs($admin)->get(route('admin.connections.index'))->assertOk();

    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">'.$page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $body = $document->getElementsByTagName('body')->item(0);
    $xpath = new DOMXPath($document);

    expect(explode(' ', $body->getAttribute('class')))->toContain('sidebar-expand-lg', 'layout-fixed')
        ->and($xpath->query('.//*[@data-lte-toggle="sidebar"]', $body)->length)->toBe(1)
        ->and($xpath->query('.//aside[contains(@class, "app-sidebar")]', $body)->length)->toBe(1);
});

it('publishes the saved cross-server order and appends new connections', function (string $client) {
    $admin = User::factory()->create(['is_admin' => true]);
    $user = User::factory()->create(['is_admin' => false, 'referred_by' => null]);
    Subscription::factory()->create([
        'user_id' => $user->id,
        'status' => Subscription::STATUS_ACTIVE,
        'expires_at' => now()->addMonth(),
    ]);
    $device = Devise::factory()->create(['user_id' => $user->id]);
    $firstServer = Server::factory()->create(['priority' => 10, 'status' => 'active']);
    $secondServer = Server::factory()->create(['priority' => 20, 'status' => 'active']);
    $inactiveServer = Server::factory()->create(['status' => 'inactive']);

    [$first, $second, $third, $hidden] = collect([
        [$firstServer, 'first.example'],
        [$secondServer, 'second.example'],
        [$firstServer, 'third.example'],
        [$inactiveServer, 'hidden.example'],
    ])->map(fn (array $entry) => ServerInbound::factory()->for($entry[0])->create([
        'sub_template' => 'vless://{uiid}@'.$entry[1].':443',
    ]))->all();

    $this->actingAs($admin)->patch(route('admin.connections.update'), [
        'order' => json_encode([$third->id, $hidden->id, $second->id, $first->id]),
    ])->assertRedirect(route('admin.connections.index'))->assertSessionHasNoErrors();

    $new = ServerInbound::factory()->for($firstServer)->create([
        'sub_template' => 'vless://{uiid}@new.example:443',
    ]);

    $page = $this->withoutVite()->get(route('admin.connections.index'))->assertOk();
    expect(array_column(connectionOrderPayload($page->getContent()), 'id'))->toBe(
        array_map(fn (ServerInbound $connection) => (string) $connection->id, [$third, $hidden, $second, $first, $new]),
    );

    $this->get('/sub/'.$device->ui_id, ['User-Agent' => $client])
        ->assertOk()
        ->assertSeeInOrder([
            'happ://routing/off',
            'vless://'.$device->ui_id.'@third.example:443',
            'vless://'.$device->ui_id.'@second.example:443',
            'vless://'.$device->ui_id.'@first.example:443',
            'vless://'.$device->ui_id.'@new.example:443',
        ], false)
        ->assertDontSee('hidden.example');
})->with(['Happ', 'V2Ray']);

it('rejects duplicate, missing and unknown connections without changing the order', function (string $invalidOrder) {
    $admin = User::factory()->create(['is_admin' => true]);
    $server = Server::factory()->create();
    $first = ServerInbound::factory()->for($server)->create(['position' => 1]);
    $second = ServerInbound::factory()->for($server)->create(['position' => 2]);
    $order = match ($invalidOrder) {
        'duplicate' => [$second->id, $second->id],
        'missing' => [$second->id],
        'unknown' => [$second->id, $second->id + 1],
    };

    $this->actingAs($admin)->from(route('admin.connections.index'))
        ->patch(route('admin.connections.update'), ['order' => json_encode($order)])
        ->assertRedirect(route('admin.connections.index'))
        ->assertSessionHasErrors();

    expect($first->fresh()->position)->toBe(1)
        ->and($second->fresh()->position)->toBe(2);
})->with(['duplicate', 'missing', 'unknown']);

it('restricts viewing and changing the connection order to administrators', function () {
    $user = User::factory()->create(['is_admin' => false]);

    $this->actingAs($user)->get(route('admin.connections.index'))->assertRedirect(route('admin.login'));
    $this->patch(route('admin.connections.update'), ['order' => '[]'])->assertRedirect(route('admin.login'));
});

it('keeps the saved positions of matching templates when refreshing a server', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $server = Server::factory()->create(['token' => null]);
    $retained = ServerInbound::factory()->for($server)->create([
        'sub_template' => 'vless://{uiid}@retained.example:443',
        'position' => 4,
    ]);
    $obsolete = ServerInbound::factory()->for($server)->create([
        'sub_template' => 'vless://{uiid}@obsolete.example:443',
        'position' => 7,
    ]);
    $newTemplate = 'vless://{uiid}@new.example:443';
    $this->mock(Xuiv2Service::class, function ($service) use ($retained, $newTemplate) {
        $service->shouldReceive('getInbounds')->once()->andReturn(
            new Response(new PsrResponse(200, [], '{"obj":[{"id":1}]}'))
        );
        $service->shouldReceive('subTemplate')->once()->andReturn([$newTemplate, $retained->sub_template]);
    });

    $this->actingAs($admin)->get(route('admin.server.updateconnect', $server))
        ->assertSessionHas('success');

    expect($retained->fresh()->position)->toBe(4)
        ->and($obsolete->fresh())->toBeNull()
        ->and($server->inbounds()->where('sub_template', $newTemplate)->sole()->position)->toBeNull();
});

it('preserves saved connections if the panel returns no templates', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $server = Server::factory()->create(['token' => null]);
    $connection = ServerInbound::factory()->for($server)->create(['position' => 3]);
    $this->mock(Xuiv2Service::class, function ($service) {
        $service->shouldReceive('getInbounds')->once()->andReturn(
            new Response(new PsrResponse(200, [], '{"obj":[{"id":1}]}'))
        );
        $service->shouldReceive('subTemplate')->once()->andReturn([]);
    });

    $this->actingAs($admin)->get(route('admin.server.updateconnect', $server))
        ->assertSessionHas('error');

    expect($connection->fresh()->position)->toBe(3);
});
