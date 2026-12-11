<?php

namespace App\Http\Middleware;

use App\Exceptions\InvalidTokenException;
use App\Models\User;
use App\Services\JwtTokenService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateJwt
{
    public function __construct(private readonly JwtTokenService $tokens)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $token = $request->bearerToken();
            if (!$token) {
                throw new InvalidTokenException('Falta el token.');
            }
            $user = User::find($this->tokens->subject($token));
            if (!$user || !$user->is_active) {
                throw new InvalidTokenException('Cuenta inactiva o inexistente.');
            }
        } catch (InvalidTokenException $exception) {
            Log::warning('JWT rechazado', ['reason' => $exception->getMessage(), 'path' => $request->path()]);
            return response()->json(['code' => 'UNAUTHENTICATED', 'message' => 'Token inválido, vencido o ausente.'], 401);
        }

        $request->setUserResolver(fn () => $user);
        return $next($request);
    }
}
