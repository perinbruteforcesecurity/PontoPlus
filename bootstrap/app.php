<?php

use App\Exceptions\StaffAccessDeniedException;
use App\Http\Middleware\AgentRateLimiter;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Middleware\AuthenticateAdminApi;
use App\Http\Middleware\AuthenticateAgent;
use App\Http\Middleware\AuthenticateAnonymousMember;
use App\Http\Middleware\AuthenticateMember;
use App\Http\Middleware\AuthenticateMemberApi;
use App\Http\Middleware\AuthenticatePartner;
use App\Http\Middleware\AuthenticatePartnerApi;
use App\Http\Middleware\AuthenticateStaff;
use App\Http\Middleware\AutoAuthenticateAnonymousMember;
use App\Http\Middleware\CheckAdminRole;
use App\Http\Middleware\CheckIfInstalled;
use App\Http\Middleware\CheckIfNotInstalled;
use App\Http\Middleware\CheckMemberRole;
use App\Http\Middleware\CheckPartnerRole;
use App\Http\Middleware\CheckStaffRole;
use App\Http\Middleware\Dummy;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\EnforceAgentRole;
use App\Http\Middleware\EnsurePartnerAgentApiEnabled;
use App\Http\Middleware\I18nMiddleware;
use App\Http\Middleware\LogAgentActivity;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\PreventRequestsDuringMaintenance;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\SetAgentLocale;
use App\Http\Middleware\SetDefaultCookie;
use App\Http\Middleware\SetDefaultLocaleForUrls;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TriggerScheduledFallbacks;
use App\Http\Middleware\TrimStrings;
use App\Http\Middleware\TrustProxies;
use App\Http\Middleware\ValidateSignature;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\File;
use Illuminate\View\Middleware\ShareErrorsFromSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Global middleware applied to all requests
        $middleware->use([
            TrustProxies::class,
            HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
            SetDefaultLocaleForUrls::class,
        ]);

        // Web middleware group
        $middleware->group('web', [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            PreventRequestForgery::class,
            SubstituteBindings::class,
            SetLocale::class,
            I18nMiddleware::class,
            SetDefaultCookie::class,
            TriggerScheduledFallbacks::class,
        ]);

        // API middleware group
        // Note: No session/CSRF middleware - API uses pure token authentication
        $middleware->group('api', [
            'throttle:api',
            SubstituteBindings::class,
            I18nMiddleware::class,
        ]);

        // Middleware aliases organized by domain
        $middleware->alias([
            // Authentication core
            'auth' => Authenticate::class,
            'guest' => RedirectIfAuthenticated::class,
            'verified' => EnsureEmailIsVerified::class,

            // Security & rate limiting
            'signed' => ValidateSignature::class,
            'throttle' => ThrottleRequests::class,

            // Admin domain
            'admin.auth' => AuthenticateAdmin::class,
            'admin.auth.api' => AuthenticateAdminApi::class,
            'admin.role' => CheckAdminRole::class,

            // Partner domain
            'partner.auth' => AuthenticatePartner::class,
            'partner.auth.api' => AuthenticatePartnerApi::class,
            'partner.role' => CheckPartnerRole::class,

            // Staff domain
            'staff.auth' => AuthenticateStaff::class,
            'staff.role' => CheckStaffRole::class,

            // Member domain
            'member.auth' => AuthenticateMember::class,
            'member.auth.anonymous' => AuthenticateAnonymousMember::class,
            'member.auth.auto' => AutoAuthenticateAnonymousMember::class,
            'member.auth.api' => AuthenticateMemberApi::class,
            'member.role' => CheckMemberRole::class,

            // Installation checks
            'installed' => CheckIfInstalled::class,
            'not.installed' => CheckIfNotInstalled::class,

            // Development utilities
            'dummy' => Dummy::class,

            // Agent API domain
            'agent.auth' => AuthenticateAgent::class,
            'agent.role' => EnforceAgentRole::class,
            'agent.partner_enabled' => EnsurePartnerAgentApiEnabled::class,
            'agent.locale' => SetAgentLocale::class,
            'agent.rate' => AgentRateLimiter::class,
            'agent.log' => LogAgentActivity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Staff-specific access denied → tailored error page or JSON 403
        $exceptions->renderable(function (StaffAccessDeniedException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => trans('common.staff_access_denied_title'),
                ], 403);
            }

            return response()
                ->view('staff.errors.access-denied', [], 403);
        });

        // Locale handling from URL segment (important for error messages)
        // Guard: In Laravel 13 this callback fires before the translator
        // service provider boots, so setLocale() would crash. Only set
        // the locale here if the translator is already registered;
        // otherwise the SetLocale middleware handles it during the request.
        if (! app()->runningInConsole() && app()->bound('translator') && $request = request()) {
            $locales = explode('-', $request->segment(1));
            $locale = isset($locales[1])
                ? $locales[0].'_'.strtoupper($locales[1])
                : config('app.locale');

            if (! File::exists(lang_path($locale))) {
                $locale = config('app.locale');
            }

            app()->setLocale($locale);
        }
    })
    ->create();
