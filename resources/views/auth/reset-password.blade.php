@extends('codeweaver::layouts.auth')

@section('title', 'Reset password — CodeWeaver Studio')
@section('subtitle', 'Choose a new password')

@section('content')
    <form method="POST" action="{{ route('codeweaver.password.update') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div>
            <label class="cw-label">Email</label>
            <input type="email" name="email" value="{{ old('email', $email) }}" required class="cw-input">
        </div>
        <div>
            <label class="cw-label">New password</label>
            <input type="password" name="password" required autofocus class="cw-input">
        </div>
        <div>
            <label class="cw-label">Confirm new password</label>
            <input type="password" name="password_confirmation" required class="cw-input">
        </div>
        <button type="submit" class="cw-btn" style="margin-top:1rem;">Reset password</button>
    </form>
@endsection
