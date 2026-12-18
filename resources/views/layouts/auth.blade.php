<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'CodeWeaver Studio')</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
        .cw-page { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #111827; padding: 1.5rem; }
        .cw-box { width: 100%; max-width: 24rem; }
        .cw-brand { text-align: center; margin-bottom: 2rem; }
        .cw-brand h1 { font-size: 1.5rem; font-weight: 700; color: #ffffff; letter-spacing: -0.025em; }
        .cw-brand h1 span { color: #818cf8; }
        .cw-brand p { margin-top: .25rem; font-size: .875rem; color: #9ca3af; }
        .cw-card { background: #ffffff; border-radius: .5rem; box-shadow: 0 20px 25px -5px rgba(0,0,0,.3); padding: 2rem; }
        .cw-error { margin-bottom: 1rem; padding: .75rem 1rem; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-size: .875rem; border-radius: .375rem; }
        .cw-status { margin-bottom: 1rem; padding: .75rem 1rem; background: #f0fdf4; border: 1px solid #bbf7d0; color: #15803d; font-size: .875rem; border-radius: .375rem; }
        .cw-label { display: block; font-size: .75rem; font-weight: 700; color: #6b7280; text-transform: uppercase; letter-spacing: .1em; margin-bottom: .25rem; }
        .cw-input { width: 100%; border: 1px solid #d1d5db; border-radius: .375rem; padding: .5rem .75rem; font-size: .875rem; color: #111827; }
        .cw-input:focus { outline: 2px solid transparent; outline-offset: 2px; box-shadow: 0 0 0 2px #6366f1; border-color: #6366f1; }
        .cw-btn { width: 100%; background: #4f46e5; color: #ffffff; padding: .625rem; border: 0; border-radius: .375rem; font-size: .875rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; cursor: pointer; }
        .cw-btn:hover { background: #4338ca; }
        .cw-btn:disabled { opacity: .5; cursor: wait; }
        .cw-btn-ghost { background: transparent; color: #6b7280; border: 1px solid #d1d5db; font-weight: 600; }
        .cw-btn-ghost:hover { background: #f9fafb; }
        .cw-links { margin-top: 1.25rem; display: flex; justify-content: space-between; font-size: .8125rem; }
        .cw-links a { color: #4f46e5; text-decoration: none; }
        .cw-links a:hover { text-decoration: underline; }
        .cw-tabs { display: flex; margin-bottom: 1.5rem; border-bottom: 1px solid #e5e7eb; }
        .cw-tab { flex: 1; text-align: center; padding: .5rem .25rem; font-size: .8125rem; font-weight: 600; color: #6b7280; text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px; }
        .cw-tab.active { color: #4f46e5; border-bottom-color: #4f46e5; }
        .cw-code { font-size: 1.5rem; letter-spacing: .5em; text-align: center; font-weight: 700; }
        .cw-help { margin-top: 1rem; font-size: .75rem; color: #9ca3af; text-align: center; }
    </style>
</head>
<body class="h-full">
<div class="cw-page">
    <div class="cw-box">
        <div class="cw-brand">
            <h1>CodeWeaver <span>Studio</span></h1>
            <p>@yield('subtitle', 'Sign in to continue')</p>
        </div>
        <div class="cw-card">
            @if ($errors->any())
                <div class="cw-error">{{ $errors->first() }}</div>
            @endif
            @if (session('status'))
                <div class="cw-status">{{ session('status') }}</div>
            @endif
            @yield('content')
        </div>
    </div>
</div>
</body>
</html>
