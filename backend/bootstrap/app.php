<?php

use App\Modules\IdentityAccess\Http\Middleware\EnsureActiveAccount;
use App\Modules\Operations\Console\Commands\ImportLegacyRecordsCommand;
use App\Modules\Operations\Console\Commands\LegacyCutoverCheckCommand;
use App\Modules\Operations\Console\Commands\ReconcileLegacyImportCommand;
use App\Modules\Operations\Console\Commands\RollbackLegacyImportCommand;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        // Module commands live under app/Modules/<Module>/Console/Commands
        // (A2-T1 layout); Laravel's default discovery only scans
        // app/Console/Commands, so register them explicitly.
        ImportLegacyRecordsCommand::class,
        ReconcileLegacyImportCommand::class,
        RollbackLegacyImportCommand::class,
        LegacyCutoverCheckCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware) {
        // Sanctum stateful mode (B1-T2): SPA requests from stateful
        // domains authenticate via the session cookie and are protected
        // by CSRF validation. Bearer tokens are no longer the transport.
        $middleware->statefulApi();
        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
            StartSession::class,
            ValidateCsrfToken::class,
        ]);

        // Deny sessions belonging to accounts that are no longer active.
        $middleware->alias([
            'active_account' => EnsureActiveAccount::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
