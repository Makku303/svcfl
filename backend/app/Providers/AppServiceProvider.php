<?php

namespace App\Providers;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Policies\ExaminationPolicy;
use App\Modules\Catalog\Policies\PackagePolicy;
use App\Modules\IdentityAccess\Listeners\RecordIdentityAccessAuditEvent;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Policies\UserPolicy;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Policies\PaymentPolicy;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\PatientRegistry\Policies\PatientPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Patient::class, PatientPolicy::class);
        Gate::policy(Examination::class, ExaminationPolicy::class);
        Gate::policy(Package::class, PackagePolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);

        // B1-T3: persist append-only audit events for identity/access
        // changes. Synchronous by design so audit writes share the
        // service transaction (see RecordIdentityAccessAuditEvent).
        Event::subscribe(RecordIdentityAccessAuditEvent::class);

        $this->configureRateLimiters();
        $this->configurePasswordResetUrl();
    }

    /**
     * Rate limiters for sensitive authentication entry points (B1-T2).
     *
     * These are technical controls against credential stuffing and
     * reset-token abuse, not clinic policy; values are tunable
     * operational settings recorded in the B1-T2 document.
     */
    protected function configureRateLimiters(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $key = strtolower((string) $request->input('email')).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        RateLimiter::for('password-reset', function (Request $request) {
            $key = strtolower((string) $request->input('email')).'|'.$request->ip();

            return Limit::perMinute(3)->by($key);
        });
    }

    /**
     * Point password-reset notifications at the SPA (B1-T2).
     *
     * The default notification builds a /password/reset/{token} URL for
     * a web route that does not exist in this API application. The SPA
     * reset page lives under FRONTEND_URL.
     */
    protected function configurePasswordResetUrl(): void
    {
        ResetPassword::createUrlUsing(function ($user, string $token) {
            return rtrim((string) config('app.frontend_url'), '/')
                .'/reset-password?token='.urlencode($token)
                .'&email='.urlencode($user->getEmailForPasswordReset());
        });
    }
}
