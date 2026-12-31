@extends('layouts.admin')
@section('content')
    <a href="{{route('admin.servers.index')}}" class="btn btn-warning">Назад</a>
    <div class="card-body">
        <form action="{{ isset($server) ? route('admin.servers.update', $server) : route('admin.servers.store') }}"
            method="post">
            @csrf

            @if(isset($server))
                @method('PUT')
            @endif

            <div class="card card-primary card-outline mb-4">
                <!--begin::Header-->
                <div class="card-header">
                    <div class="card-title">{{ isset($server) ? 'Редактировать сервер' : 'Добавить сервер' }}</div>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label">Название</label>
                        <input name="name" class="form-control" value="{{ old('name', $server->name ?? '') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Тип</label>
                        <select name="type" class="form-control">
                            <option value="https" {{ isset($server->type) && $server->type === 'https' ? 'selected' : '' }}>
                                https
                            </option>
                            <option value="http" {{ isset($server->type) && $server->type === 'http' ? 'selected' : '' }}>http
                            </option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">ip</label>
                        <input name="ip" class="form-control" value="{{ old('ip', $server->ip ?? '') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">port</label>
                        <input name="port" class="form-control" value="{{ old('port', $server->port ?? '') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">folder</label>
                        <input name="folder" class="form-control" value="{{ old('folder', $server->folder ?? '') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">priority</label>
                        <input name="priority" class="form-control" value="{{ old('priority', $server->priority ?? '') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Флаг</label>
                        <input name="flag" class="form-control" value="{{ old('flag', $server->flag ?? '') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">login</label>
                        <input name="login" class="form-control" value="{{ old('login', $server->login ?? '') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">password</label>
                        <input name="password" type="password" class="form-control"
                            value="{{ old('password', $server->password ?? '') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Токен 3X-UI v3 (при добавлении подключения настроятся автоматически)</label>
                        <input id="panel-token" name="token" type="text" class="form-control"
                            value="{{ old('token', $server->token ?? '') }}">
                    </div>
                    @if(!isset($server) || $server->token)
                        <fieldset id="reality-targets" data-url="{{ route('admin.servers.targets', [], false) }}">
                            <legend class="fs-6">Подключения REALITY (3X-UI v3)</legend>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-outline-primary" data-source="panel">Загрузить из панели</button>
                                <button type="button" class="btn btn-outline-primary" data-source="recommended">Подобрать Target</button>
                            </div>
                            <p class="form-text" role="status" id="target-status"></p>
                            <div class="row">
                                @foreach(config('xui.profiles') as $network => $profile)
                                    <div class="col-md-6 mb-3">
                                        <div class="fw-semibold mb-2">
                                            {{ strtoupper($network) }} @unless(isset($server)) · {{ $profile['port'] ?? 'случайный порт' }} @endunless
                                        </div>
                                        @isset($server)
                                            @php $listeners = session('target_inbounds_'.$server->id, [])[$network] ?? []; @endphp
                                                <select data-listener="{{ $network }}" @if(!$listeners) hidden @endif class="form-select mb-2" aria-label="Подключение {{ strtoupper($network) }}" name="target_inbounds[{{ $network }}]">
                                                    <option value="">Выберите подключение</option>
                                                    @foreach($listeners as $id => $listener)
                                                        <option value="{{ $id }}" @selected((string) old("target_inbounds.$network") === (string) $id)>
                                                            {{ $listener['remark'] }} · порт {{ $listener['port'] }} · №{{ $id }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                        @endisset
                                        <label class="form-label" for="remark-{{ $network }}">Название подключения {{ strtoupper($network) }}</label>
                                        <input type="text" class="form-control mb-2" id="remark-{{ $network }}"
                                               name="inbound_names[{{ $network }}]" maxlength="128"
                                               value="{{ old("inbound_names.$network") }}"
                                               placeholder="{{ isset($server) ? 'Оставить текущее название' : 'VLESS '.strtoupper($network) }}">
                                        @error("inbound_names.$network")
                                            <div class="text-danger">{{ $message }}</div>
                                        @enderror
                                        <label class="form-label" for="target-{{ $network }}">Target</label>
                                        <select required id="target-{{ $network }}" name="reality_targets[{{ $network }}]" class="form-select">
                                            @isset($server)
                                                @php
                                                    $saved = $server->reality_targets[$network] ?? null;
                                                    $current = is_array($saved) ? $saved['target'] : $saved;
                                                @endphp
                                                <option value="keep" @selected(old("reality_targets.$network", 'keep') === 'keep')>
                                                    Оставить без изменений{{ $current ? ' · '.$current : '' }}
                                                </option>
                                            @endisset
                                            @if(str_starts_with((string) old("reality_targets.$network", ''), 'choice:'))
                                                <option value="" selected disabled>Загрузите варианты заново</option>
                                            @endif
                                            @foreach(config('xui.targets') as $target => $names)
                                                <option value="{{ $target }}" @selected(old("reality_targets.$network", isset($server) ? 'keep' : $profile['target']) === $target)>{{ $target }}</option>
                                            @endforeach
                                            <option value="custom" @selected(old("reality_targets.$network") === 'custom')>Свой Target</option>
                                        </select>
                                        <div class="mt-2" data-custom-target>
                                            <label class="form-label" for="custom-{{ $network }}">Домен и порт (по умолчанию 443)</label>
                                            <input id="custom-{{ $network }}" name="custom_targets[{{ $network }}]"
                                                value="{{ old("custom_targets.$network") }}" class="form-control"
                                                placeholder="example.org:443" maxlength="259">
                                            @error("custom_targets.$network")
                                                <div class="text-danger">{{ $message }}</div>
                                            @enderror
                                        </div>
                                        @error("reality_targets.$network")
                                            <div class="text-danger">{{ $message }}</div>
                                        @enderror
                                    </div>
                                @endforeach
                            </div>
                            @error('source')
                                <div class="text-danger">{{ $message }}</div>
                            @enderror
                            @error('reality_targets')
                                <div class="text-danger">{{ $message }}</div>
                            @enderror
                            @isset($server)
                                <div class="form-text">Пустое название сохранит текущее имя. Название и Target можно изменить независимо. После этого обновите подписку в клиенте.</div>
                            @else
                            <div class="form-text">Свой домен проверяется панелью при добавлении по токену. SNI подставляется автоматически. Без токена импортируются подключения панели.</div>
                            @endisset
                        </fieldset>
                        <script>
                            document.querySelectorAll('#reality-targets select[id^="target-"]').forEach(select => {
                                const block = select.parentElement.querySelector('[data-custom-target]');
                                const input = block.querySelector('input');
                                const token = document.getElementById('panel-token');
                                function refresh() {
                                    block.hidden = select.value !== 'custom';
                                    input.disabled = block.hidden;
                                    input.required = !block.hidden && token.value.trim() !== '';
                                }
                                select.addEventListener('change', refresh);
                                token.addEventListener('input', refresh);
                                refresh();
                            });
                        </script>
                        @include('admin.servers.target-picker')
                    @endif
                </div>
                <div class="card-footer">
                    <button type="submit" class="btn btn-primary">{{isset($server) ? 'Изменить' : 'Добавить'}}</button>
                </div>
            </div>
        </form>
    </div>
@endsection
