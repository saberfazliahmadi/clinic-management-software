<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('global.app_name') }}</title>
    <link href="{{ url('back/vendors/bootstrap/dist/css/bootstrap.min.css') }}" rel="stylesheet">
</head>
<body>
    <div class="container text-center" style="margin-top:100px;">
        <h1>403</h1>
        <h3>{{ $exception->getMessage() ?: 'Forbidden' }}</h3>
        <br>
        <a href="{{ route('home') }}" class="btn btn-primary">Home</a>
        @auth
            {{-- A guest level account can not open any other page, so it needs a way out from here --}}
            <form method="POST" action="{{ route('logout') }}" style="display:inline-block;">
                @csrf
                <button type="submit" class="btn btn-default">Logout</button>
            </form>
        @endauth
    </div>
</body>
</html>
