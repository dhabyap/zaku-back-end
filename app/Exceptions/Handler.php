<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        //
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Throwable  $e
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \Throwable
     */
    public function render($request, Throwable $e)
    {
        if ($e instanceof ThrottleRequestsException) {
            $headers = $e->getHeaders();
            $seconds = max(0, (int) ($headers['Retry-After'] ?? 0));

            $retryAt = \Illuminate\Support\Carbon::now()->addSeconds($seconds);

            return response()->json([
                'success' => false,
                'status' => 'error',
                'data' => null,
                'message' => "Terlalu banyak permintaan. Silakan tunggu {$seconds} detik lagi.",
                'retry_after' => $seconds,
                'retry_at' => $retryAt->toIso8601String(),
                'retry_at_local' => $retryAt->format('Y-m-d H:i:s'),
            ], 429)->withHeaders([
                'Retry-After' => $seconds,
                'X-RateLimit-Reset' => $retryAt->timestamp,
            ]);
        }

        if ($request->is('api/*')) {
            return $this->renderApi($request, $e);
        }

        return parent::render($request, $e);
    }

    /**
     * Every API error uses the same envelope. Traces, file paths and SQL go to the
     * log only, even with APP_DEBUG=true.
     */
    private function renderApi($request, Throwable $e): Response
    {
        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }

        if ($e instanceof ValidationException) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'data' => ['errors' => $e->errors()],
                'errors' => $e->errors(),
                'message' => 'Ada data yang belum sesuai. Periksa bagian yang ditandai, lalu coba lagi.',
            ], $e->status);
        }

        $e = $this->prepareException($this->mapException($e));

        $status = match (true) {
            $e instanceof AuthenticationException => 401,
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            default => 500,
        };

        $message = match ($status) {
            401 => 'Silakan masuk terlebih dahulu.',
            403 => 'Anda tidak memiliki izin untuk ini.',
            404 => 'Data tidak ditemukan atau sudah dihapus.',
            405 => 'Metode permintaan tidak didukung.',
            413 => 'Data yang dikirim terlalu besar.',
            503 => 'Zaku sedang dalam pemeliharaan. Coba lagi sebentar lagi.',
            default => $status >= 500
                ? 'Terjadi gangguan di server. Coba lagi sebentar lagi.'
                : 'Permintaan tidak dapat diproses.',
        };

        return $this->apiError($message, $status, $e instanceof HttpExceptionInterface ? $e->getHeaders() : []);
    }

    private function apiError(string $message, int $status, array $headers = []): Response
    {
        return response()->json([
            'success' => false,
            'status' => 'error',
            'data' => null,
            'message' => $message,
        ], $status, $headers);
    }
}
