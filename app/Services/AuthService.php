<?php

namespace App\Services;

use App\Exceptions\InvalidCredentialsException;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AuthService
{
    public function __construct(private readonly JwtTokenService $tokens)
    {
    }

    public function register(array $data): User
    {
        $user = User::create([
            'name' => $data['name'],
            'email' => mb_strtolower(trim($data['email'])),
            'password' => $data['password'],
            'role' => 'client',
            'is_active' => true,
        ]);
        Log::info('Usuario registrado', ['user_id' => $user->id]);
        return $user;
    }

    public function login(string $email, string $password): array
    {
        $user = User::where('email', mb_strtolower(trim($email)))->first();
        if (!$user || !$user->is_active || !Hash::check($password, $user->password)) {
            Log::warning('Inicio de sesión rechazado', ['user_id' => $user?->id]);
            throw new InvalidCredentialsException();
        }
        Log::info('Inicio de sesión correcto', ['user_id' => $user->id]);
        return $this->tokens->issue($user);
    }
}
