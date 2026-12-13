<?php

use App\Http\Middleware\CheckRole;
use App\Http\Middleware\LogContextMiddleware;
use App\Http\Middleware\RequireGoogleAdmin;
use App\Support\ApiResponse;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: fn () => Route::middleware('web')->group(base_path('routes/spa.php')),
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('supervision:evaluate')->dailyAt('02:00')->withoutOverlapping();

        // Chỉ đồng bộ các bản chiếu. Không ghi đè ghi chú hoặc cấu hình riêng.
        $nosqlSync = fn () => (bool) config('services.nosql.sync_schedule');
        // ponytail: index-search/sync-graph dựng lại toàn bộ mỗi lần chạy nên để hourly; cần ngay thì chạy tay.
        $schedule->command('nosql:sync-roles')->everyFifteenMinutes()->withoutOverlapping()
            ->when(fn () => $nosqlSync() && config('services.nosql.role_stores'));
        $schedule->command('nosql:index-search')->hourly()->withoutOverlapping()->when($nosqlSync);
        $schedule->command('nosql:sync-graph')->hourly()->withoutOverlapping()->when($nosqlSync);
        $schedule->command('nosql:sync-cassandra')->hourly()->withoutOverlapping()->when($nosqlSync);
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(LogContextMiddleware::class);

        $middleware->redirectGuestsTo(fn (Request $request) => rtrim((string) config(
            $request->is('admin/*') || $request->is('admin') ? 'app.admin_frontend_url' : 'app.frontend_url'
        ), '/').'/login');

        $middleware->alias([
            'role' => CheckRole::class,
            'google.admin' => RequireGoogleAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(fn (ModelNotFoundException $exception, Request $request) => $request->is('api/*')
            ? ApiResponse::error('NOT_FOUND', 'The requested resource was not found.', 404)
            : null);
        $exceptions->render(fn (NotFoundHttpException $exception, Request $request) => $request->is('api/*')
            ? ApiResponse::error('NOT_FOUND', 'The requested resource was not found.', 404)
            : null);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
