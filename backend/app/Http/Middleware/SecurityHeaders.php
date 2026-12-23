<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $resp = $next($request);
        $resp->headers->set('X-Frame-Options', 'DENY');
        $resp->headers->set('X-Content-Type-Options', 'nosniff');
        $resp->headers->set('Referrer-Policy', 'no-referrer');
        $resp->headers->set('X-XSS-Protection', '1; mode=block');
        $resp->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        // 私有站点：禁止搜索引擎缓存与索引
        $resp->headers->set('X-Robots-Tag', 'noindex, nofollow');
        if ($request->secure()) {
            $resp->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        return $resp;
    }
}
