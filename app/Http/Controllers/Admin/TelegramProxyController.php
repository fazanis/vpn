<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TelegramProxy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TelegramProxyController extends Controller
{
    public function index(): View
    {
        return $this->edit(new TelegramProxy);
    }

    public function edit(TelegramProxy $telegramProxy): View
    {
        return view('admin.telegram-proxies.index', [
            'proxy' => $telegramProxy,
            'proxies' => TelegramProxy::orderBy('id')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->update($request, new TelegramProxy);
    }

    public function update(Request $request, TelegramProxy $telegramProxy): RedirectResponse
    {
        $data = $request->validate([
            'scheme' => ['required', Rule::in(array_keys(TelegramProxy::SCHEMES))],
            'host' => ['required', 'string', 'max:253', function ($attribute, $value, $fail) {
                if (!filter_var($value, FILTER_VALIDATE_IP)
                    && !filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                    $fail('Введите IP-адрес или доменное имя без протокола и порта.');
                }
            }],
            'port' => ['required', 'integer', 'between:1,65535'],
            'username' => ['present', 'nullable', 'string', 'max:255', 'required_with:password'],
            'password' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data['username'] === null) {
            $data['password'] = null;
        } elseif (!$request->filled('password')) {
            unset($data['password']);
        }

        $telegramProxy->fill($data)->save();

        return to_route('admin.telegram-proxies.index')->with('success', 'Прокси сохранён.');
    }

    public function destroy(TelegramProxy $telegramProxy): RedirectResponse
    {
        $telegramProxy->delete();

        return to_route('admin.telegram-proxies.index')->with('success', 'Прокси удалён.');
    }
}
