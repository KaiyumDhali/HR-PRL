<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $term = $request->query('search');

        return User::when($term, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$term%")->orWhere('email', 'like', "%$term%")))
            ->orderBy('name')->paginate($this->perPage($request));
    }

    public function store(Request $request)
    {
        $user = User::create($this->data($request, null));
        Audit::log('user.create', $user->email);

        return response()->json($user, 201);
    }

    public function update(Request $request, User $user)
    {
        $data = $this->data($request, $user);
        if ($user->id === $request->user()->id) {
            abort_if($data['role'] !== 'admin' || ! $data['is_active'], 422, 'You cannot demote or disable your own account.');
        }
        $user->update($data);
        if (! $user->is_active || (isset($data['password']) && $user->id !== $request->user()->id)) {
            ApiToken::where('user_id', $user->id)->delete();
        }
        Audit::log('user.update', $user->email);

        return $user;
    }

    private function data(Request $request, ?User $user): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => ['required', 'email', Rule::unique('users')->ignore($user)],
            'role' => ['required', Rule::in(User::ROLES)],
            'is_active' => 'required|boolean',
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:8'],
        ]);

        return array_filter($data, fn ($v) => $v !== null);
    }
}
