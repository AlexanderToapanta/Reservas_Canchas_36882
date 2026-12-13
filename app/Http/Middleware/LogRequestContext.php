<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class LogRequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->header('X-Request-Id');
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9._-]{8,80}$/', $id)) {
            $id = (string) Str::uuid();
        }
        $request->attributes->set('request_id', $id);
        Log::withContext(['request_id' => $id]);
        try {
            $response = $next($request);
            $response->headers->set('X-Request-Id', $id);
            if ($response->getStatusCode() >= 400) {
                Log::notice('http.request.rejected', ['method' => $request->method(), 'path' => $request->path(), 'status' => $response->getStatusCode(), 'user_id' => $request->user()?->id]);
            }
            return $response;
        } finally {
            Log::withoutContext();
        }
    }
}
