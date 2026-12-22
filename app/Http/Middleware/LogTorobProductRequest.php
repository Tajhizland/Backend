<?php

namespace App\Http\Middleware;

use App\Services\RequestLog\RequestLogServiceInterface;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LogTorobProductRequest
{
    public function __construct(private readonly RequestLogServiceInterface $requestLogService) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Log before validation/controller execution, including requests that later fail.
        // The existing logger persists outside the request transaction and tolerates write failures.
        $this->requestLogService->log('torob.products.request', [
            'method' => $request->method(),
            'url' => $request->url(),
            'ip' => $request->ip(),
            'headers' => $this->redact($request->headers->all()),
            'query' => $this->redact($request->query()),
            'body' => $this->redact($request->isJson() ? $request->json()->all() : $request->request->all()),
        ]);

        return $next($request);
    }

    private function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (preg_match('/authorization|cookie|token|secret|password|api[-_]?key|php-auth/i', (string) $key)) {
                $values[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value);
            }
        }

        return $values;
    }
}
