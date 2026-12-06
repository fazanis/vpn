@extends('layouts.admin')

@section('content')
    <div class="card">
        <div class="card-header">
            <h1 class="h4 mb-0">Подключения</h1>
        </div>
        <div class="card-body">
            @if(session('success'))
                <div class="alert alert-success" role="status">{{ session('success') }}</div>
            @endif
            @error('order')
                <div class="alert alert-danger" role="alert">{{ $message }}</div>
            @enderror
            @error('order.*')
                <div class="alert alert-danger" role="alert">{{ $message }}</div>
            @enderror

            <form action="{{ route('admin.connections.update') }}" method="POST">
                @csrf
                @method('PATCH')
                <div id="connection-order" data-connections="{{ $connections->toJson() }}"></div>
            </form>
        </div>
    </div>
@endsection
