@extends('codeweaver::layouts.auth')

@section('title', 'Two-factor authentication — CodeWeaver Studio')
@section('subtitle', 'Two-factor authentication')

@section('content')
    <form method="POST" action="{{ route('codeweaver.2fa.verify') }}" class="space-y-4">
        @csrf
        <p style="font-size:.8125rem;color:#6b7280;margin-bottom:1rem;">
            Enter the 6-digit code from your authenticator app, or one of your recovery codes.
        </p>
        <div>
            <label class="cw-label">Authentication code</label>
            <input type="text" name="code" required autofocus autocomplete="one-time-code"
                   class="cw-input cw-code">
        </div>
        <button type="submit" class="cw-btn" style="margin-top:1rem;">Verify</button>
    </form>
    <div class="cw-links" style="justify-content:center;">
        <form method="POST" action="{{ route('codeweaver.2fa.cancel') }}">
            @csrf
            <a href="#" onclick="this.closest('form').submit();return false;">Cancel and go back</a>
        </form>
    </div>
@endsection
