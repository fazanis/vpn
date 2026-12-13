<?php

use App\Models\TelegramProxy;
use App\Models\User;
use App\Telegram\Bot\Bot;
use Illuminate\Support\Facades\Http;

it('sends directly until a proxy is configured', function () {
    config(['app.telegram.token' => 'fake']);
    $requests = [];
    Http::fake(function ($request, $options) use (&$requests) {
        $requests[] = $options;
        return Http::response(['ok' => true]);
    });

    Bot::sendMessage(42, 'hello')->throw();
    TelegramProxy::create(['scheme' => 'socks5h', 'host' => '::1', 'port' => 1080,
        'username' => 'user', 'password' => 'a@b:c']);
    Bot::sendMessage(42, 'hello')->throw();

    expect($requests[0]['proxy'] ?? null)->toBeNull()
        ->and($requests[1]['proxy'])->toBe('socks5h://[::1]:1080')
        ->and($requests[1]['curl'][CURLOPT_PROXYUSERNAME])->toBe('user')
        ->and($requests[1]['curl'][CURLOPT_PROXYPASSWORD])->toBe('a@b:c');
    Http::assertSentCount(2);
});

it('lets admins manage proxies without exposing passwords', function () {
    $url = route('admin.telegram-proxies.index');
    $this->withoutVite()->get($url)->assertRedirect();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $data = ['scheme' => 'http', 'host' => 'proxy.example', 'port' => 8080, 'username' => 'admin', 'password' => 'secret123'];
    $this->post($url, ['host' => 'a/b', 'port' => 65536] + $data)->assertSessionHasErrors(['host', 'port']);
    $this->post($url, $data)->assertRedirect($url);
    $proxy = TelegramProxy::sole();
    expect($proxy->getRawOriginal('password'))->not->toBe('secret123');
    $this->get($url)->assertOk()->assertSee('proxy.example')->assertDontSee('secret123');
    $this->get(route('admin.telegram-proxies.edit', $proxy))->assertOk()->assertDontSee('secret123');
    $update = route('admin.telegram-proxies.update', $proxy);
    $this->put($update, ['port' => 9090, 'password' => ''] + $data)->assertRedirect($url);
    expect($proxy->refresh()->port)->toBe(9090)->and($proxy->password)->toBe('secret123');
    $this->put($update, ['username' => '', 'password' => ''] + $data)->assertRedirect($url);
    expect($proxy->refresh()->password)->toBeNull();
    $this->delete(route('admin.telegram-proxies.destroy', $proxy))->assertRedirect($url);
    expect(TelegramProxy::count())->toBe(0);
});
