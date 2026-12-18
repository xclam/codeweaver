@extends('codeweaver::layouts.auth')

@section('title', 'Login — CodeWeaver Studio')

@section('content')
    <div class="cw-tabs">
        <a href="{{ route('codeweaver.login') }}"
           class="cw-tab {{ ($mode ?? 'password') === 'password' ? 'active' : '' }}">Password</a>
        <a href="{{ route('codeweaver.code.form') }}"
           class="cw-tab {{ ($mode ?? 'password') === 'code' ? 'active' : '' }}">E-mail code</a>
    </div>

    @if (($mode ?? 'password') === 'code')
        @if (isset($pendingMail) && $pendingMail)
            {{-- Step 2: enter the received code --}}
            <form method="POST" action="{{ route('codeweaver.code.verify') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="email" value="{{ $pendingMail }}">
                <p style="font-size:.8125rem;color:#6b7280;margin-bottom:1rem;">
                    Enter the 6-digit code sent to <strong>{{ $pendingMail }}</strong>.
                </p>
                <div>
                    <label class="cw-label">Login code</label>
                    <input type="text" name="code" required autofocus autocomplete="one-time-code"
                           inputmode="numeric" pattern="[0-9]*" maxlength="6"
                           class="cw-input cw-code">
                </div>
                <button type="submit" class="cw-btn" style="margin-top:1rem;">Sign in</button>
            </form>
            <div class="cw-links" style="justify-content:center;">
                <form method="POST" action="{{ route('codeweaver.code.request') }}">
                    @csrf
                    <input type="hidden" name="email" value="{{ $pendingMail }}">
                    <a href="#" onclick="this.closest('form').submit();return false;">Resend code</a>
                </form>
                &middot;
                <a href="{{ route('codeweaver.login') }}">Use another address</a>
            </div>
        @else
            {{-- Step 1: request a code --}}
            <form method="POST" action="{{ route('codeweaver.code.request') }}" class="space-y-4">
                @csrf
                <p style="font-size:.8125rem;color:#6b7280;margin-bottom:1rem;">
                    No password needed: we e-mail you a one-time login code.
                </p>
                <div>
                    <label class="cw-label">Email</label>
                    <input type="email" name="email" value="{{ old('email') }}" required autofocus
                           class="cw-input">
                </div>
                <button type="submit" class="cw-btn" style="margin-top:1rem;">Send me a code</button>
            </form>
        @endif
    @else
        <form method="POST" action="{{ route('codeweaver.login.post') }}" class="space-y-4">
            @csrf
            <div>
                <label class="cw-label">Email</label>
                <input type="email" name="email" value="{{ old('email') }}" required autofocus
                       class="cw-input">
            </div>
            <div>
                <label class="cw-label">Password</label>
                <input type="password" name="password" required class="cw-input">
            </div>
            <div style="display:flex;align-items:center;gap:.5rem;padding-top:.25rem;cursor:pointer;">
                <input type="checkbox" name="remember" id="remember" style="width:1rem;height:1rem;">
                <label for="remember" style="font-size:.875rem;color:#4b5563;cursor:pointer;">Remember me</label>
            </div>
            <button type="submit" class="cw-btn">Sign in</button>
        </form>
        <div class="cw-links">
            <a href="{{ route('codeweaver.password.forgot') }}">Forgot password?</a>
            <a href="{{ route('codeweaver.code.form') }}">Login by e-mail code</a>
        </div>
    @endif
@endsection
