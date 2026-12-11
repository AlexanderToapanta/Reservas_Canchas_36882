<?php

namespace App\Services;

use App\Exceptions\InvalidTokenException;
use App\Models\User;
use JsonException;

class JwtTokenService
{
    public function issue(User $user): array
    {
        $issuedAt = now()->timestamp;
        $expiresAt = $issuedAt + min(60, max(1, (int) config('jwt.ttl_minutes', 60))) * 60;
        $header = ['typ' => 'JWT', 'alg' => 'HS256'];
        $payload = [
            'iss' => (string) config('jwt.issuer'), 'sub' => (string) $user->getKey(),
            'role' => $user->role, 'iat' => $issuedAt, 'exp' => $expiresAt,
            'jti' => bin2hex(random_bytes(16)),
        ];
        $body = $this->encode($header).'.'.$this->encode($payload);
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $body, $this->secret(), true));

        return ['access_token' => $body.'.'.$signature, 'token_type' => 'Bearer', 'expires_in' => $expiresAt - $issuedAt];
    }

    public function subject(string $token): int
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || strlen($token) > 4096) {
            throw new InvalidTokenException('Token inválido.');
        }
        [$headerPart, $payloadPart, $signaturePart] = $parts;
        $expected = $this->base64UrlEncode(hash_hmac('sha256', $headerPart.'.'.$payloadPart, $this->secret(), true));
        if (!hash_equals($expected, $signaturePart)) {
            throw new InvalidTokenException('Token inválido.');
        }
        try {
            $header = json_decode($this->base64UrlDecode($headerPart), true, 8, JSON_THROW_ON_ERROR);
            $claims = json_decode($this->base64UrlDecode($payloadPart), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidTokenException('Token inválido.', previous: $exception);
        }
        $now = now()->timestamp;
        if (!is_array($header) || ($header['alg'] ?? null) !== 'HS256' || ($header['typ'] ?? null) !== 'JWT'
            || !is_array($claims) || ($claims['iss'] ?? null) !== (string) config('jwt.issuer')
            || !isset($claims['sub'], $claims['iat'], $claims['exp'])
            || !is_string($claims['sub']) || !ctype_digit($claims['sub']) || (int) $claims['sub'] < 1
            || !is_int($claims['iat']) || !is_int($claims['exp'])
            || $claims['iat'] > $now || $claims['exp'] <= $now
            || $claims['exp'] - $claims['iat'] > 3600) {
            throw new InvalidTokenException('Token inválido o vencido.');
        }
        return (int) $claims['sub'];
    }

    private function secret(): string
    {
        $secret = config('jwt.secret');
        if (!is_string($secret) || strlen($secret) < 32) {
            throw new \RuntimeException('JWT_SECRET debe contener al menos 32 caracteres.');
        }
        return $secret;
    }

    private function encode(array $data): string
    {
        return $this->base64UrlEncode(json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        if ($value === '' || preg_match('/[^A-Za-z0-9_-]/', $value)) {
            throw new InvalidTokenException('Token inválido.');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false || $this->base64UrlEncode($decoded) !== $value) {
            throw new InvalidTokenException('Token inválido.');
        }
        return $decoded;
    }
}
