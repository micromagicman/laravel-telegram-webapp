<?php

namespace Micromagicman\TelegramWebApp\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Micromagicman\TelegramWebApp\Dto\TelegramUser;
use Micromagicman\TelegramWebApp\Service\TelegramWebAppService;

/**
 * Middleware that provides a mechanism for validating Telegram MiniApp users
 */
readonly class WebAppDataValidationMiddleware
{
    public function __construct(private TelegramWebAppService $webAppService) {}

    public function handle(Request $request, Closure $next)
    {
        if (! $this->webAppService->verifyInitData($request)) {
            // The initData itself is not logged: it is a signed credential.
            Log::error('Telegram WebApp User is invalid!');
            $this->webAppService->abortWithError();
        }

        $request->attributes->set(
            TelegramUser::class,
            $this->webAppService->getWebAppUser($request)
        );

        return $next($request);
    }
}
