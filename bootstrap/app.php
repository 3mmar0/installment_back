<?php

use App\Enums\ErrorCodes;
use App\Exceptions\MailDeliveryException;
use App\Exceptions\PaymentException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'owner' => \App\Http\Middleware\EnsureOwner::class,
            'platform_admin' => \App\Http\Middleware\EnsurePlatformAdmin::class,
            'track.activity' => \App\Http\Middleware\TrackUserActivity::class,
            'vendor' => \App\Http\Middleware\EnsureVendorAccount::class,
            'client' => \App\Http\Middleware\EnsureClientAccount::class,
            'credit_score' => \App\Http\Middleware\EnsureInternalCreditScoreFeature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Framework and library messages are English; only Arabic ones reach the client.
        $arabic = fn (string $message, int $status): string => preg_match('/\p{Arabic}/u', $message)
            ? $message
            : match ($status) {
                400 => 'طلب غير صالح',
                401 => 'غير مصرح، يرجى تسجيل الدخول',
                403 => 'ليس لديك صلاحية لتنفيذ هذا الإجراء',
                404 => 'العنصر المطلوب غير موجود',
                405 => 'طريقة الطلب غير مسموحة',
                413 => 'حجم الملف أكبر من المسموح',
                419 => 'انتهت صلاحية الجلسة، يرجى المحاولة مرة أخرى',
                429 => 'محاولات كثيرة جداً، يرجى المحاولة بعد قليل',
                503 => 'الخدمة غير متاحة حالياً',
                default => $status < 500 ? 'تعذر تنفيذ الطلب' : 'حدث خطأ في الخادم، يرجى المحاولة لاحقاً',
            };

        // Handle API exceptions with consistent JSON responses
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error_code' => ErrorCodes::Unauthorized->value,
                    'success' => false,
                    'message' => 'غير مصرح، يرجى تسجيل الدخول',
                ], 401);
            }
        });

        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) use ($arabic) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error_code' => ErrorCodes::Forbidden->value,
                    'success' => false,
                    'message' => $arabic($e->getMessage(), 403),
                ], 403);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($arabic) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error_code' => ErrorCodes::NotFound->value,
                    'success' => false,
                    'message' => $arabic($e->getMessage(), 404),
                ], 404);
            }
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error_code' => ErrorCodes::ValidationFailed->value,
                    'success' => false,
                    'message' => collect($e->errors())->flatten()->first() ?: 'خطأ في التحقق من البيانات',
                    'errors' => $e->errors(),
                ], 422);
            }
        });

        $exceptions->render(function (PaymentException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error_code' => $e->errorCode->value,
                    'success' => false,
                    'message' => $e->getMessage(),
                ], $e->status);
            }
        });

        $exceptions->render(function (MailDeliveryException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error_code' => ErrorCodes::MailDeliveryFailed->value,
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 503);
            }
        });

        $exceptions->render(function (TransportExceptionInterface $e, Request $request) {
            if ($request->is('api/*')) {
                Log::error('Mail transport error', ['error' => $e->getMessage()]);

                return response()->json([
                    'error_code' => ErrorCodes::MailDeliveryFailed->value,
                    'success' => false,
                    'message' => 'تعذر إرسال البريد الإلكتروني، يرجى المحاولة لاحقاً',
                ], 503);
            }
        });

        $exceptions->render(function (\Throwable $e, Request $request) use ($arabic) {
            if ($request->is('api/*') && !$e instanceof ValidationException) {
                // Get status code from exception if it's an HTTP exception
                if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                    $statusCode = $e->getStatusCode();
                } else {
                    $statusCode = 500;
                }

                $debug = (bool) config('app.debug');
                // A raw 500 message may expose internals, so it is never shown outside debug.
                $message = $arabic($statusCode < 500 || $debug ? $e->getMessage() : '', $statusCode);

                if (! $debug) {
                    Log::error('Unhandled API exception', [
                        'exception' => get_class($e),
                        'message' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ]);
                }

                return response()->json([
                    'error_code' => ErrorCodes::InternalServerError->value,
                    'success' => false,
                    'message' => $message,
                    // Never serialise a stack trace: it leaks source paths, arguments
                    // and env values to any API caller when APP_DEBUG is left on.
                    'error' => $debug ? [
                        'exception' => get_class($e),
                        'message' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ] : null,
                ], $statusCode >= 100 && $statusCode < 600 ? $statusCode : 500);
            }
        });
    })->create();
