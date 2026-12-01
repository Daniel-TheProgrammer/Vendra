<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Application\Queries\AuthenticateApiKey;
use App\Modules\Identity\Console\NotifyExpiringApiKeysCommand;
use App\Modules\Identity\Http\Middleware\RequirePermission;
use App\Modules\Identity\Infrastructure\Models\ApiKey;
use App\Modules\Identity\Infrastructure\Models\PersonalAccessToken;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Infrastructure\Logging\LogContext;
use App\Shared\Infrastructure\Module\ModuleServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Sanctum;

final class IdentityServiceProvider extends ModuleServiceProvider
{
    protected function moduleName(): string
    {
        return 'Identity';
    }

    protected function moduleCommands(): array
    {
        return [NotifyExpiringApiKeysCommand::class];
    }

    public function boot(): void
    {
        parent::boot();

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        $this->configureApiKeyGuard();
        $this->configurePasswords();
        $this->configureRateLimits();
        $this->configureEmailLinks();
    }

    /**
     * Routes accept API keys with "auth:sanctum,api-key" and restrict them
     * with "permission:<permission>", which checks a key against its scopes and
     * a person against their role. The guard only claims bearer values that look like
     * an API key, so personal access tokens are never checked against it.
     */
    private function configureApiKeyGuard(): void
    {
        Auth::viaRequest('api-key', function (Request $request): ?ApiKey {
            $key = $this->app->make(AuthenticateApiKey::class)($request->bearerToken());

            if ($key instanceof ApiKey) {
                Context::add(LogContext::API_KEY_ID, $key->id);
            }

            return $key;
        });

        // Who acted, on every log line of the request and of the jobs it starts.
        Event::listen(TokenAuthenticated::class, static function (TokenAuthenticated $event): void {
            Context::add(LogContext::USER_ID, $event->token->getAttribute('tokenable_id'));
        });

        $this->app->make(Router::class)->aliasMiddleware('permission', RequirePermission::class);
    }

    private function configurePasswords(): void
    {
        Password::defaults(function (): Password {
            $rule = Password::min(12)->max(128)->letters()->numbers();

            // The breach check calls an external API; keep it out of tests and local runs.
            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });
    }

    private function configureRateLimits(): void
    {
        RateLimiter::for('login', function (Request $request): array {
            $config = $this->app->make('config');
            $email = mb_strtolower(trim($request->string('email')->value()));

            return [
                // One address guessed from one place.
                Limit::perMinute($config->integer('identity.login_attempts_per_minute', 5))->by('pair:'.$email.'|'.$request->ip()),
                // One address guessed from many places: the account is locked
                // for the rest of the window, whoever asks. Temporary, so an
                // attacker can delay a user but not shut them out for good.
                Limit::perMinutes($config->integer('identity.login_lockout_minutes', 15), $config->integer('identity.login_attempts_per_account', 20))->by('account:'.$email),
            ];
        });

        RateLimiter::for('auth', static fn (Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));
    }

    /**
     * The API has no HTML pages: verification links point at the signed API
     * route, reset links at the client application.
     */
    private function configureEmailLinks(): void
    {
        VerifyEmail::createUrlUsing(static fn (User $user): string => URL::temporarySignedRoute(
            'api.v1.auth.verification.verify',
            now()->addHour(),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        ));

        ResetPassword::createUrlUsing(static function (User $user, string $token): string {
            $base = config('app.frontend_url', 'http://localhost:3000');

            return sprintf(
                '%s/reset-password?%s',
                rtrim(is_string($base) ? $base : '', '/'),
                http_build_query(['token' => $token, 'email' => $user->getEmailForPasswordReset()]),
            );
        });
    }
}
