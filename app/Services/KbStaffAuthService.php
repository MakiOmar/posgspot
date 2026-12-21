<?php

namespace App\Services;

use App\User;
use Illuminate\Support\Facades\Hash;

class KbStaffAuthService
{
    public const TOKEN_NAME = 'KB Staff';

    public const TOKEN_SCOPE = 'kb-escalations';

    public function __construct(private StaffLoginTotpService $totp)
    {
    }

    public function eligible(User $user): bool
    {
        $user->loadMissing('business');

        return $user->user_type === 'user'
            && $user->status === 'active'
            && (bool) $user->allow_login
            && $user->business
            && $user->business->is_active;
    }

    public function passwordMatches(?User $user, string $password): bool
    {
        $dummy = '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWX12';

        return Hash::check($password, $user?->password ?? $dummy);
    }

    public function totpRequired(): bool
    {
        return $this->totp->required();
    }

    public function authenticatorConfirmed(User $user): bool
    {
        return filled($user->totp_secret) && $user->totp_confirmed_at !== null;
    }

    public function verifyTotp(User $user, string $code): bool
    {
        return $this->totp->verify($user, $code);
    }

    /**
     * @return array{token: string, token_type: string, expires_at: string, user_id: int, username: string}
     */
    public function issueToken(User $user): array
    {
        $user->tokens()
            ->where('name', self::TOKEN_NAME)
            ->where('revoked', false)
            ->update(['revoked' => true]);

        $tokenResult = $user->createToken(self::TOKEN_NAME, [self::TOKEN_SCOPE]);
        $expiresAt = now()->addDays((int) config('api.token_expire_days', 7));

        return [
            'token' => $tokenResult->accessToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            'user_id' => (int) $user->id,
            'username' => (string) $user->username,
        ];
    }

    public function revokeCurrentToken(User $user): void
    {
        $token = $user->token();
        if ($token !== null) {
            $token->revoke();
        }
    }
}
