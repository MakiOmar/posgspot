<?php

namespace App\Services;

use App\User;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FAQRCode\Google2FA;
use PragmaRX\Google2FAQRCode\QRCode\Chillerlan;

/**
 * Google Authenticator (TOTP) step for staff web login.
 * The secret stays encrypted on the user. A code can be used once.
 */
class StaffLoginTotpService
{
    private const SESSION_KEY = 'staff_totp';

    private ?Google2FA $engine = null;

    public function required(): bool
    {
        return (bool) config('auth_otp.totp_required', true);
    }

    public function rememberPending(User $user): void
    {
        session()->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'expires_at' => now()->addMinutes($this->pendingMinutes())->getTimestamp(),
            'failures' => 0,
        ]);
    }

    public function clearPending(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    public function pendingUser(): ?User
    {
        $pending = session(self::SESSION_KEY);
        if (! is_array($pending) || empty($pending['user_id']) || empty($pending['expires_at'])) {
            return null;
        }

        if ((int) $pending['expires_at'] < now()->getTimestamp()) {
            $this->clearPending();

            return null;
        }

        $user = User::query()->with('business')->find((int) $pending['user_id']);
        if ($user === null || ! $this->eligible($user)) {
            $this->clearPending();

            return null;
        }

        return $user;
    }

    public function recordFailure(): int
    {
        $pending = session(self::SESSION_KEY);
        if (! is_array($pending)) {
            return 0;
        }

        $pending['failures'] = (int) ($pending['failures'] ?? 0) + 1;
        session()->put(self::SESSION_KEY, $pending);

        return (int) $pending['failures'];
    }

    public function maxAttempts(): int
    {
        return max(1, (int) config('auth_otp.totp_max_attempts', 5));
    }

    /**
     * Keep an unconfirmed secret stable across refreshes so a scanned QR stays valid.
     */
    public function provision(User $user): string
    {
        if (filled($user->totp_secret)) {
            return (string) $user->totp_secret;
        }

        $secret = $this->engine()->generateSecretKey();
        $user->forceFill([
            'totp_secret' => $secret,
            'totp_last_timestamp' => null,
        ])->save();

        return $secret;
    }

    public function regenerate(User $user): string
    {
        $secret = $this->engine()->generateSecretKey();
        $user->forceFill([
            'totp_secret' => $secret,
            'totp_confirmed_at' => null,
            'totp_last_timestamp' => null,
        ])->save();

        return $secret;
    }

    public function formatSecret(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }

    public function qrDataUri(User $user, string $secret): string
    {
        $holder = filled($user->email)
            ? (string) $user->email
            : (string) ($user->username ?: 'staff-'.$user->id);

        return $this->engine()->getQRCodeInline($this->issuer(), $holder, $secret);
    }

    public function verify(User $user, string $code): bool
    {
        $digits = preg_replace('/\D+/', '', $code) ?? '';
        if (strlen($digits) !== 6) {
            return false;
        }

        return (bool) DB::transaction(function () use ($user, $digits) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if ($locked === null || ! filled($locked->totp_secret)) {
                return false;
            }

            try {
                $previous = $locked->totp_last_timestamp;
                $timestamp = $this->engine()->verifyKeyNewer(
                    (string) $locked->totp_secret,
                    $digits,
                    $previous === null ? 0 : (int) $previous
                );
            } catch (\Throwable $e) {
                return false;
            }

            if ($timestamp === false) {
                return false;
            }

            if ($timestamp === true) {
                $timestamp = $this->engine()->getTimestamp();
            }

            $locked->forceFill([
                'totp_last_timestamp' => (int) $timestamp,
                'totp_confirmed_at' => $locked->totp_confirmed_at ?? now(),
            ])->save();

            return true;
        });
    }

    /**
     * Clear the secret and end open web sessions. API tokens are left in place.
     */
    public function reset(User $user): void
    {
        $user->forceFill([
            'totp_secret' => null,
            'totp_confirmed_at' => null,
            'totp_last_timestamp' => null,
            'auth_revoked_at' => now(),
            'login_otp_hash' => null,
            'login_otp_expires_at' => null,
        ])->save();
    }

    public function eligible(User $user): bool
    {
        return $user->status === 'active'
            && (bool) $user->allow_login
            && $user->business
            && $user->business->is_active;
    }

    private function pendingMinutes(): int
    {
        return max(1, (int) config('auth_otp.totp_pending_minutes', 10));
    }

    private function issuer(): string
    {
        $issuer = trim((string) config('auth_otp.totp_issuer', 'Games Spot POS'));

        return $issuer !== '' ? $issuer : 'Games Spot POS';
    }

    private function engine(): Google2FA
    {
        if ($this->engine === null) {
            $this->engine = new Google2FA(new Chillerlan);
            $this->engine->setWindow(1);
        }

        return $this->engine;
    }
}
