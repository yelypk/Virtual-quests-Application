<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AuthController extends Controller
{
    public static function profile(User $user): array
    {
        return [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'avatar_url' => $user->avatar_path ? '/api/v1/me/avatar?v='.$user->updated_at->timestamp : null,
        ];
    }

    public function register(Request $request)
    {
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:50'],
            'email' => ['required', 'email', 'max:254', 'unique:users'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
        ]);
        $user = User::create($data);
        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['data' => self::profile($user)], 201);
    }

    public function login(Request $request)
    {
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string', 'max:72']]);
        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['email' => 'Invalid email or password.']);
        }
        $request->session()->regenerate();

        return ['data' => self::profile($request->user())];
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return ['data' => self::profile($request->user())];
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:50'],
            'avatar' => ['nullable', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:4096'],
        ]);
        $user = $request->user();
        if ($request->hasFile('avatar')) {
            $previous = $user->avatar_path;
            $path = $request->file('avatar')->store('avatars', 'local');
            if (! $path) {
                throw new RuntimeException('Unable to save avatar.');
            }
            try {
                $user->update(['name' => $data['name'], 'avatar_path' => $path]);
            } catch (\Throwable $error) {
                Storage::disk('local')->delete($path);
                throw $error;
            }
            if ($previous) {
                Storage::disk('local')->delete($previous);
            }
        } else {
            $user->update(['name' => $data['name']]);
        }

        return ['data' => self::profile($user)];
    }

    public function avatar(Request $request)
    {
        $path = $request->user()->avatar_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
