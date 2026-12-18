<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Facades\DB;

/**
 * AuthCodeManager — one-time e-mail login codes and password reset tokens.
 *
 * Codes and tokens are only stored as SHA-256 hashes; the plaintext value
 * exists in the outgoing e-mail (and in memory) only.
 */
class AuthCodeManager
{
    private const CODE_TTL_MINUTES     = 10;
    private const CODE_RESEND_SECONDS  = 60;
    private const RESET_TTL_MINUTES    = 60;

    /**
     * Issue a one-time login code for an e-mail address.
     * Returns null when a code was issued too recently (anti-spam throttle).
     */
    public function issueLoginCode(string $email): ?string
    {
        $recent = DB::table('codeweaver_login_codes')
            ->where('email', $email)
            ->where('created_at', '>=', now()->subSeconds(self::CODE_RESEND_SECONDS))
            ->exists();

        if ($recent) {
            return null;
        }

        DB::table('codeweaver_login_codes')->where('email', $email)->delete();

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('codeweaver_login_codes')->insert([
            'email'      => $email,
            'code'       => hash('sha256', $code),
            'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
            'created_at' => now(),
        ]);

        return $code;
    }

    /**
     * Verify and consume a one-time login code.
     */
    public function verifyLoginCode(string $email, string $code): bool
    {
        $row = DB::table('codeweaver_login_codes')
            ->where('email', $email)
            ->whereNull('consumed_at')
            ->where('expires_at', '>=', now())
            ->where('code', hash('sha256', trim($code)))
            ->first();

        if (! $row) {
            return false;
        }

        DB::table('codeweaver_login_codes')->where('id', $row->id)->update([
            'consumed_at' => now(),
        ]);

        return true;
    }

    /**
     * Issue a password reset token. Returns the plaintext token for the e-mail link.
     */
    public function issueResetToken(string $email): string
    {
        DB::table('codeweaver_password_reset_tokens')->where('email', $email)->delete();

        $token = bin2hex(random_bytes(32));

        DB::table('codeweaver_password_reset_tokens')->insert([
            'email'      => $email,
            'token'      => hash('sha256', $token),
            'created_at' => now(),
        ]);

        return $token;
    }

    /**
     * Resolve a plaintext reset token to an e-mail address (null when invalid/expired).
     */
    public function emailForResetToken(string $token): ?string
    {
        $row = DB::table('codeweaver_password_reset_tokens')
            ->where('token', hash('sha256', $token))
            ->where('created_at', '>=', now()->subMinutes(self::RESET_TTL_MINUTES))
            ->first();

        return $row->email ?? null;
    }

    public function consumeResetToken(string $token): void
    {
        DB::table('codeweaver_password_reset_tokens')
            ->where('token', hash('sha256', $token))
            ->delete();
    }
}
