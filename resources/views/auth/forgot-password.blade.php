@extends('codeweaver::layouts.auth')

@section('title', 'Forgot password — CodeWeaver Studio')
@section('subtitle', 'Reset your password')

@section('content')
    <form method="POST" action="{{ route('codeweaver.password.email') }}" class="space-y-4">
        @csrf
        <p style="font-size:.8125rem;color:#6b7280;margin-bottom:1rem;">
            Enter your e-mail address and we will send you a reset link.
        </p>
        <div>
            <label class="cw-label">Email</label>
            <input type="email" name="email" value="{{ old('email') }}" required autofocus class="cw-input">
        </div>
        <button type="submit" class="cw-btn" style="margin-top:1rem;">Send reset link</button>
    </form>
    <div class="cw-links" style="justify-content:center;">
        <a href="{{ route('codeweaver.login') }}">Back to sign in</a>
    </div>
@endsection
