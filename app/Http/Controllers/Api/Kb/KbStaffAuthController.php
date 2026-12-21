<?php

namespace App\Http\Controllers\Api\Kb;

use App\Services\KbStaffAuthService;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class KbStaffAuthController extends Controller
{
    public function __construct(private KbStaffAuthService $auth)
    {
    }

    public function token(Request $request): JsonResponse
    {
        $rules = [
            'username' => 'required|string',
            'password' => 'required|string',
        ];
        if ($this->auth->totpRequired()) {
            $rules['totp_code'] = 'required|string';
        }

        $request->validate($rules);

        $username = (string) $request->input('username');
        $user = User::query()->with('business')->where('username', $username)->first();
        $passwordOk = $this->auth->passwordMatches($user, (string) $request->input('password'));

        if (! $user || ! $passwordOk) {
            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        if (! $this->auth->eligible($user)) {
            return response()->json(['message' => 'Account is not eligible'], 403);
        }

        if (! $user->can('crm.escalation.create')) {
            return response()->json(['message' => 'Missing escalation create permission'], 403);
        }

        if ($this->auth->totpRequired()) {
            if (! $this->auth->authenticatorConfirmed($user)) {
                return response()->json([
                    'message' => 'Finish Google Authenticator setup on POS first',
                ], 422);
            }

            if (! $this->auth->verifyTotp($user, (string) $request->input('totp_code'))) {
                return response()->json(['message' => 'Invalid credentials'], 401);
            }
        }

        return response()->json($this->auth->issueToken($user));
    }

    public function revoke(Request $request): JsonResponse
    {
        $this->auth->revokeCurrentToken($request->user());

        return response()->json(['revoked' => true]);
    }
}
