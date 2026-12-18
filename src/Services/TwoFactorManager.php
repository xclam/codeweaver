<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * TwoFactorManager — TOTP two-factor authentication on the host users table.
 *
 * Lifecycle:
 *  - start()      : store a (pending) secret on the user
 *  - confirm()    : verify the first code → enabled + recovery codes issued
 *  - isEnabled()  : secret + confirmed_at present → challenge required at login
 *  - disable()    : wipe secret, confirmation and recovery codes
 */
class TwoFactorManager
{
    public function start($user): string
    {
        if ($user->two_factor_secret) {
            return $user->two_factor_secret;
        }

        $secret = Totp::generateSecret();

        $user->forceFill(['two_factor_secret' => $secret])->save();

        return $secret;
    }

    /**
     * Confirm the pending secret with a first valid code.
     *
     * @return string[]|null plaintext recovery codes (null when confirmation failed)
     */
    public function confirm($user, string $code): ?array
    {
        if (! $user->two_factor_secret || ! Totp::verify($user->two_factor_secret, $code)) {
            return null;
        }

        $recoveryCodes = $this->freshRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at'   => now(),
            'two_factor_recovery_codes' => json_encode($recoveryCodes['hashed']),
        ])->save();

        return $recoveryCodes['plain'];
    }

    public function disable($user): void
    {
        $user->forceFill([
            'two_factor_secret'         => null,
            'two_factor_confirmed_at'   => null,
            'two_factor_recovery_codes' => null,
        ])->save();
    }

    public function isEnabled($user): bool
    {
        return $user !== null
            && $user->two_factor_secret !== null
            && $user->two_factor_confirmed_at !== null;
    }

    public function isPending($user): bool
    {
        return $user !== null
            && $user->two_factor_secret !== null
            && $user->two_factor_confirmed_at === null;
    }

    /**
     * Verify a TOTP code for an enabled user (does not consume anything).
     */
    public function verify($user, string $code): bool
    {
        return $this->isEnabled($user)
            && Totp::verify($user->two_factor_secret, $code);
    }

    /**
     * Verify and consume a recovery code (single use).
     */
    public function verifyRecoveryCode($user, string $code): bool
    {
        if (! $this->isEnabled($user) || ! $user->two_factor_recovery_codes) {
            return false;
        }

        $code   = trim($code);
        $hashed = json_decode($user->two_factor_recovery_codes, true) ?: [];

        foreach ($hashed as $index => $hash) {
            if (Hash::check($code, $hash)) {
                unset($hashed[$index]);

                $user->forceFill([
                    'two_factor_recovery_codes' => json_encode(array_values($hashed)),
                ])->save();

                return true;
            }
        }

        return false;
    }

    /**
     * @return string[] remaining plaintext recovery codes (none when exhausted)
     */
    public function regenerateRecoveryCodes($user): array
    {
        $recoveryCodes = $this->freshRecoveryCodes();

        $user->forceFill([
            'two_factor_recovery_codes' => json_encode($recoveryCodes['hashed']),
        ])->save();

        return $recoveryCodes['plain'];
    }

    private function freshRecoveryCodes(): array
    {
        $plain  = [];
        $hashed = [];

        for ($i = 0; $i < 8; $i++) {
            $code     = strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4));
            $plain[]  = $code;
            $hashed[] = Hash::make($code);
        }

        return ['plain' => $plain, 'hashed' => $hashed];
    }
}
