<?php

namespace App\Modules\Core\Support;

use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

/**
 * Token de la app con vencimiento deslizante: vence a los auth.mobile_token_days días sin usarse, no a los
 * 30 días del ingreso. Solo los tokens de la app (vigencia de un día o más); los de 12 h del Super Admin no
 * se renuevan.
 */
final class MobileSession
{
    public static function register(): void
    {
        // sanctum.expiration cuenta desde que se creó el token: un token renovado (expires_at a futuro) sigue
        // siendo válido aunque haya pasado ese tope. Sin expires_at, el tope se mantiene.
        Sanctum::authenticateAccessTokensUsing(fn (PersonalAccessToken $token, bool $isValid) => $isValid
            || ($token->expires_at?->isFuture() && self::isMobile($token) && $token->tokenable !== null));

        // Una vez al día como máximo (para no escribir en cada request)
        Event::listen(TokenAuthenticated::class, function (TokenAuthenticated $event) {
            $token = $event->token;
            $days = (int) config('auth.mobile_token_days', 30);
            if (self::isMobile($token) && $token->expires_at->lt(now()->addDays($days)->subDay())) {
                $token->forceFill(['expires_at' => now()->addDays($days)])->save();
            }
        });
    }

    private static function isMobile(PersonalAccessToken $token): bool
    {
        return $token->expires_at !== null && $token->created_at !== null && $token->created_at->diffInHours($token->expires_at) >= 24;
    }
}
