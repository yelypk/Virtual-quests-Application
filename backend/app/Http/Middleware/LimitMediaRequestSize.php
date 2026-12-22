<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class LimitMediaRequestSize
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST')) {
            $limit = match ($request->path()) {
                'api/v1/me' => (int) config('media.profile_body_bytes'),
                'api/v1/quests' => (int) config('media.quest_body_bytes'),
                default => null,
            };
            if ($limit !== null && (float) $request->server('CONTENT_LENGTH', 0) > $limit) {
                throw new PostTooLargeException('Request exceeds the media upload limit.');
            }
        }

        return $next($request);
    }
}
