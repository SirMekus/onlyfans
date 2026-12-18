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
    </style>
</head>
<body>
@yield('content')
</body>
</html>
