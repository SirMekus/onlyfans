<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>@yield('title', 'Profiles')</title>
    <style>
        body { font: 14px/1.45 system-ui, sans-serif; margin: 2rem auto; max-width: 1100px; padding: 0 1rem; color: #1f2328; }
        table { border-collapse: collapse; width: 100%; } th, td { text-align: left; padding: .35rem .5rem; border-bottom: 1px solid #d0d7de; }
        th { font-weight: 600; background: #f6f8fa; } .num { text-align: right; font-variant-numeric: tabular-nums; }
        .bad { color: #b42318; } .ok { color: #1a7f37; } .muted { color: #656d76; } a { color: #0969da; }
        pre { background: #f6f8fa; padding: .75rem; overflow: auto; } dl { display: grid; grid-template-columns: 14rem 1fr; gap: .25rem 1rem; }
        nav { display: flex; gap: 1rem; padding-bottom: .75rem; margin-bottom: 1rem; border-bottom: 1px solid #d0d7de; }
        nav a { text-decoration: none; } nav a.active { font-weight: 600; color: #1f2328; }
    </style>
</head>
<body>
<nav>
    <a href="{{ route('profiles.index') }}" @class(['active' => request()->routeIs('profiles.*')])>Profiles</a>
    @if (Route::has('log-viewer.index'))
        <a href="{{ route('log-viewer.index') }}">Logs</a>
    @endif
    @if (Route::has('iwu.index'))
        <a href="{{ route('iwu.index') }}">Commands</a>
    @endif
</nav>
@yield('content')
</body>
</html>
