<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\User;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::where('email', $data['email'])->first();

        if (! $user || ! $user->is_active || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Email or password is incorrect.'], 422);
        }
        $plain = Str::random(64);
        ApiToken::where('user_id', $user->id)->where('expires_at', '<', now())->delete();
        ApiToken::create(['user_id' => $user->id, 'token' => hash('sha256', $plain), 'expires_at' => now()->addHours(12)]);

        return ['token' => $plain, 'user' => $this->profile($user)];
    }

    public function me(Request $request)
    {
        return $this->profile($request->user());
    }

    public function logout(Request $request)
    {
        ApiToken::where('token', hash('sha256', (string) $request->bearerToken()))->delete();

        return response()->noContent();
    }

    public function password(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required',
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);
        $user = $request->user();
        abort_unless(Hash::check($data['current_password'], $user->password), 422, 'Current password is incorrect.');
        $user->update(['password' => $data['password']]);
        ApiToken::where('user_id', $user->id)->where('token', '!=', hash('sha256', $request->bearerToken()))->delete();
        Audit::log('password.change');

        return ['message' => 'Password changed.'];
    }

    private function profile(User $user): array
    {
        return [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role,
            'employee_id' => $user->employeeId(),
            'company' => Settings::get('company_name'), 'currency' => Settings::get('currency'),
        ];
    }
}
