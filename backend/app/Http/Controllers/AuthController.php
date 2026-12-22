<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Models\User;
use App\Security\AuthenticatedSession;
use App\Security\AuthenticationRateLimiter;
use App\Security\PrivateMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public static function profile(User $user): array
    {
        return [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'avatar_url' => $user->avatar_path ? '/api/v1/me/avatar?v='.$user->updated_at->timestamp : null,
        ];
    }

    public function register(RegisterRequest $request)
    {
        $data = $request->validated();
        // Treat even a hash-shaped password as plaintext supplied by the user.
        $data['password'] = Hash::make($data['password']);
        $user = User::create($data);
        Auth::login($user);
        AuthenticatedSession::begin($request);

        return response()->json(['data' => self::profile($user)], 201);
    }

    public function login(LoginRequest $request, AuthenticationRateLimiter $limiter)
    {
        $credentials = $request->validated();
        $ip = $request->ip() ?? 'unknown';
        $limiter->reserve($credentials['email'], $ip);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['email' => 'Invalid email or password.']);
        }
        $limiter->clearAfterSuccess($credentials['email'], $ip);
        AuthenticatedSession::begin($request);

        return ['data' => self::profile($request->user())];
    }

    public function logout(Request $request)
    {
        AuthenticatedSession::end($request);

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return ['data' => self::profile($request->user())];
    }

    public function update(UpdateProfileRequest $request, PrivateMedia $media)
    {
        $data = $request->validated();
        $path = null;
        $previous = null;
        try {
            $user = DB::transaction(function () use ($request, $data, $media, &$path, &$previous) {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->getKey());
                if ($request->hasFile('avatar')) {
                    $previous = $user->avatar_path;
                    $stored = $media->store($request->file('avatar'), 'avatars', 'avatar', (int) config('media.avatar_bytes'));
                    $path = $stored['path'];
                    $user->update(['name' => $data['name'], 'avatar_path' => $path]);
                } else {
                    $user->update(['name' => $data['name']]);
                }

                return $user;
            });
        } catch (Throwable $error) {
            if ($path) {
                $media->remove($path, 'avatars');
            }
            throw $error;
        }
        if ($previous) {
            $media->remove($previous, 'avatars');
        }

        return ['data' => self::profile($user)];
    }

    public function avatar(Request $request, PrivateMedia $media)
    {
        return $media->response($request->user()->avatar_path, 'avatars');
    }
}
