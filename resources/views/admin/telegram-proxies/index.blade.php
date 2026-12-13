@extends('layouts.admin')

@section('content')
    <h1 class="h4">Прокси Telegram</h1>
    <p>Для каждого сообщения выбирается случайный прокси. Если список пуст, сообщения отправляются напрямую.</p>
    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    <div class="card mb-3">
        <div class="card-header">{{ $proxy->exists ? 'Редактирование прокси' : 'Новый прокси' }}</div>
        <div class="card-body">
            @foreach($errors->all() as $error)
                <div class="text-danger" role="alert">{{ $error }}</div>
            @endforeach
            <form method="POST" action="{{ $proxy->exists ? route('admin.telegram-proxies.update', $proxy) : route('admin.telegram-proxies.store') }}">
                @csrf
                @if($proxy->exists)
                    @method('PUT')
                @endif
                <div class="row g-3">
                    <label class="col-md-2">Протокол
                        <select name="scheme" class="form-select">
                            @foreach($proxy::SCHEMES as $scheme => $label)
                                <option value="{{ $scheme }}" @selected(old('scheme', $proxy->scheme) === $scheme)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="col-md-4">IP-адрес или домен
                        <input required name="host" class="form-control" value="{{ old('host', $proxy->host) }}">
                    </label>
                    <label class="col-md-2">Порт
                        <input required name="port" type="number" min="1" max="65535" class="form-control" value="{{ old('port', $proxy->port) }}">
                    </label>
                    <label class="col-md-2">Логин
                        <input name="username" class="form-control" value="{{ old('username', $proxy->username) }}">
                    </label>
                    <label class="col-md-2">Пароль
                        <input name="password" type="password" autocomplete="new-password" class="form-control">
                    </label>
                </div>
                @if($proxy->exists)
                    <p class="form-text">Оставьте пароль пустым, чтобы сохранить текущий. Очистите логин и пароль, чтобы отключить авторизацию.</p>
                @endif
                <button class="btn btn-primary mt-3">{{ $proxy->exists ? 'Сохранить' : 'Добавить' }}</button>
                @if($proxy->exists)
                    <a class="btn btn-secondary mt-3" href="{{ route('admin.telegram-proxies.index') }}">Отмена</a>
                @endif
            </form>
        </div>
    </div>
    <div class="card table-responsive">
        <table class="table align-middle mb-0">
            <thead><tr><th>Протокол</th><th>Адрес</th><th>Порт</th><th>Логин</th><th>Действия</th></tr></thead>
            <tbody>
            @forelse($proxies as $item)
                <tr>
                    <td>{{ $item::SCHEMES[$item->scheme] }}</td>
                    <td>{{ $item->host }}</td>
                    <td>{{ $item->port }}</td>
                    <td>{{ $item->username ?? '—' }}</td>
                    <td>
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.telegram-proxies.edit', $item) }}">Изменить</a>
                        <form class="d-inline" method="POST" action="{{ route('admin.telegram-proxies.destroy', $item) }}" onsubmit="return confirm('Удалить прокси?')">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-outline-danger btn-sm">Удалить</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center">Прокси пока нет</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection
