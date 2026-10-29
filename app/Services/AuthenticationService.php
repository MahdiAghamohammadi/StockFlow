<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;

class AuthenticationService
{
    /** @param array{name: string, email: string, password: string} $data */
    public function register(array $data): NewAccessToken
    {
        try {
            return DB::transaction(function () use ($data): NewAccessToken {
                $data['password'] = Hash::make($data['password']);
                $user = User::create($data);

                return $user->createToken('api');
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }
    }

    public function login(string $email, string $password): NewAccessToken
    {
        return DB::transaction(function () use ($email, $password): NewAccessToken {
            $user = User::where('email', $email)->lockForUpdate()->first();

            if (! $user || ! Hash::check($password, $user->password) || ! $user->is_active) {
                throw new AuthenticationException('The provided credentials are incorrect.');
            }

            if (Hash::needsRehash($user->password)) {
                $user->password = Hash::make($password);
                $user->save();
            }

            return $user->createToken('api');
        });
    }
}
