<?php

namespace WildFoundry\CodeWeaver\Http\Controllers\Auth;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use WildFoundry\CodeWeaver\Mail\LoginCodeMail;
use WildFoundry\CodeWeaver\Mail\ResetPasswordMail;
use WildFoundry\CodeWeaver\Services\AuthCodeManager;
use WildFoundry\CodeWeaver\Services\TwoFactorManager;

class LoginController extends Controller
{
    private const PENDING_2FA = 'codeweaver.2fa.pending';
    private const PENDING_CODE_EMAIL = 'codeweaver.code.email';

    public function __construct(
        private AuthCodeManager $codes,
        private TwoFactorManager $twoFactor,
    ) {
    }

    // -------------------------------------------------------------------------
    // Password login
    // -------------------------------------------------------------------------

    public function showLoginForm(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('codeweaver.studio.dashboard');
        }

        return view('codeweaver::auth.login', ['mode' => 'password']);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required'],
        ]);

        $user = $this->userModel()::where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'These credentials do not match our records.']);
        }

        if ($this->twoFactor->isEnabled($user)) {
            session()->put(self::PENDING_2FA, [
                'id'       => $user->getAuthIdentifier(),
                'remember' => $request->boolean('remember'),
            ]);

            return redirect()->route('codeweaver.2fa');
        }

        $this->completeLogin($request, $user, $request->boolean('remember'));

        return redirect()->intended(route('codeweaver.studio.dashboard'));
    }

    // -------------------------------------------------------------------------
    // Two-factor challenge (after password login)
    // -------------------------------------------------------------------------

    public function showTwoFactor(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('codeweaver.studio.dashboard');
        }

        if (! session()->has(self::PENDING_2FA)) {
            return redirect()->route('codeweaver.login');
        }

        return view('codeweaver::auth.two-factor');
    }

    public function verifyTwoFactor(Request $request): RedirectResponse
    {
        $pending = session()->get(self::PENDING_2FA);

        if (! $pending) {
            return redirect()->route('codeweaver.login');
        }

        $user = $this->userModel()::find($pending['id']);

        if (! $user || ! $this->twoFactor->isEnabled($user)) {
            session()->forget(self::PENDING_2FA);

            return redirect()->route('codeweaver.login');
        }

        $request->validate([
            'code' => ['required', 'string'],
        ]);

        $code = $request->input('code');

        if (
            ! $this->twoFactor->verify($user, $code)
            && ! $this->twoFactor->verifyRecoveryCode($user, $code)
        ) {
            return back()->withErrors(['code' => 'Invalid authentication code.']);
        }

        $this->completeLogin($request, $user, (bool) $pending['remember']);

        return redirect()->intended(route('codeweaver.studio.dashboard'));
    }

    public function cancelTwoFactor(Request $request): RedirectResponse
    {
        session()->forget(self::PENDING_2FA);

        return redirect()->route('codeweaver.login');
    }

    // -------------------------------------------------------------------------
    // Passwordless login by e-mail code
    // -------------------------------------------------------------------------

    public function showCodeLoginForm(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('codeweaver.studio.dashboard');
        }

        return view('codeweaver::auth.login', [
            'mode'        => 'code',
            'pendingMail' => session()->get(self::PENDING_CODE_EMAIL),
        ]);
    }

    public function sendLoginCode(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower($validated['email']);
        $user  = $this->userModel()::where('email', $email)->first();

        if ($user) {
            $code = $this->codes->issueLoginCode($email);

            if ($code === null) {
                return back()
                    ->withInput($request->only('email'))
                    ->withErrors(['email' => 'A code was just sent — please wait a minute before requesting another one.']);
            }

            Mail::to($user->email)->send(new LoginCodeMail($code));
        }

        session()->put(self::PENDING_CODE_EMAIL, $email);

        return redirect()->route('codeweaver.code.form')
            ->with('status', 'If an account exists for this address, a login code has been sent.');
    }

    public function verifyLoginCode(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'code'  => ['required', 'string'],
        ]);

        $email = strtolower($validated['email']);

        if (! $this->codes->verifyLoginCode($email, $validated['code'])) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['code' => 'Invalid or expired code.']);
        }

        $user = $this->userModel()::where('email', $email)->first();

        if (! $user) {
            return redirect()->route('codeweaver.login');
        }

        session()->forget(self::PENDING_CODE_EMAIL);

        if ($this->twoFactor->isEnabled($user)) {
            session()->put(self::PENDING_2FA, ['id' => $user->getAuthIdentifier(), 'remember' => false]);

            return redirect()->route('codeweaver.2fa');
        }

        $this->completeLogin($request, $user, false);

        return redirect()->intended(route('codeweaver.studio.dashboard'));
    }

    // -------------------------------------------------------------------------
    // Forgot / reset password
    // -------------------------------------------------------------------------

    public function showForgotPassword(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('codeweaver.studio.dashboard');
        }

        return view('codeweaver::auth.forgot-password');
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower($validated['email']);
        $user  = $this->userModel()::where('email', $email)->first();

        if ($user) {
            $token = $this->codes->issueResetToken($email);

            $resetUrl = route('codeweaver.password.reset', [
                'token' => $token,
                'email' => $email,
            ]);

            Mail::to($user->email)->send(new ResetPasswordMail($resetUrl));
        }

        return back()->with('status', 'If an account exists for this address, a reset link has been sent.');
    }

    public function showResetForm(Request $request, string $token): View|RedirectResponse
    {
        if (! $this->codes->emailForResetToken($token)) {
            return redirect()->route('codeweaver.password.forgot')
                ->withErrors(['email' => 'This password reset link is invalid or has expired.']);
        }

        return view('codeweaver::auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email', ''),
        ]);
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token'    => ['required', 'string'],
            'email'    => ['required', 'email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $email = strtolower($validated['email']);

        if ($this->codes->emailForResetToken($validated['token']) !== $email) {
            return back()->withErrors(['email' => 'This password reset link is invalid or has expired.']);
        }

        $user = $this->userModel()::where('email', $email)->first();

        if (! $user) {
            return back()->withErrors(['email' => 'This password reset link is invalid or has expired.']);
        }

        $user->forceFill(['password' => Hash::make($validated['password'])])->save();

        $this->codes->consumeResetToken($validated['token']);

        return redirect()->route('codeweaver.login')->with('status', 'Your password has been reset. You can now sign in.');
    }

    // -------------------------------------------------------------------------
    // Logout
    // -------------------------------------------------------------------------

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('codeweaver.login');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function completeLogin(Request $request, $user, bool $remember): void
    {
        Auth::login($user, $remember);

        $request->session()->regenerate();
    }

    private function userModel(): string
    {
        return config('auth.providers.users.model', \App\Models\User::class);
    }
}
