<?php

namespace Micromagicman\TelegramWebApp\Service;

use BadMethodCallException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Micromagicman\TelegramWebApp\Dto\TelegramChat;
use Micromagicman\TelegramWebApp\Dto\TelegramUser;
use Micromagicman\TelegramWebApp\Dto\TelegramWebAppData;
use Micromagicman\TelegramWebApp\Util\Crypto;
use Micromagicman\TelegramWebApp\Util\Time;
use TelegramBot\Api\BotApi;

/**
 * Telegram MiniApp service functions
 */
class TelegramWebAppService
{
    /**
     * A name of hash query parameter from Telegram
     */
    private const string HASH_QUERY_PARAMETER_KEY = 'hash';

    /**
     * A name of signature query parameter from Telegram (third-party validation)
     */
    private const string SIGNATURE_QUERY_PARAMETER_KEY = 'signature';

    /**
     * A name of user query parameter from Telegram
     */
    private const string USER_QUERY_PARAMETER_KEY = 'user';

    /**
     * A name of auth_date query parameter from Telegram WebApp
     */
    private const string AUTH_DATE_QUERY_PARAMETER_KEY = 'auth_date';

    /**
     * A key for hashing a key that will be used to calculate the hash from the data received via Telegram MiniApp
     */
    private const string SHA256_TOKEN_HASH_KEY = 'WebAppData';

    /**
     * Default {@link https://core.telegram.org/bots/webapps#webappinitdata Telegram initData} auth_date lifetime
     * (seconds)
     */
    private const int DEFAULT_AUTH_DATE_LIFETIME = 0;

    public function __construct(
        private readonly BotApi $telegramBotApi,
        private readonly Crypto $crypto,
        private readonly Time $time) {}

    public function abortWithError(array $errorMessageParams = []): void
    {
        abort(
            webAppConfig('error.status'),
            __(webAppConfig('error.message'), $errorMessageParams)
        );
    }

    /**
     * Validate data received via the Mini App, one should send the data from the Telegram.WebApp.initData field.
     * The data is a query string, which is composed of a series of field-value pairs.
     */
    public function verifyInitData(?Request $request = null): bool
    {
        if (! webAppConfig('enabled')) {
            return true;
        }
        $queryParams = $this->resolveRequestQuery($request);
        if (! $this->telegramInitDataValid($queryParams)) {
            return false;
        }

        if (webAppConfig('signature.enabled')) {
            return $this->verifySignature($queryParams);
        }

        $requestHash = $queryParams[self::HASH_QUERY_PARAMETER_KEY] ?? null;
        if (! is_string($requestHash)) {
            return false;
        }

        return hash_equals($this->createHashFromQueryString($queryParams), $requestHash);
    }

    /**
     * Get Telegram User who sent request
     */
    public function getWebAppUser(?Request $request = null): ?TelegramUser
    {
        $requestQuery = $this->resolveRequestQuery($request);
        $telegramUserData = $this->decodeJsonParameter($requestQuery[self::USER_QUERY_PARAMETER_KEY] ?? null);
        if ($telegramUserData === null) {
            return null;
        }

        return new TelegramUser($telegramUserData);
    }

    /**
     * Get the full Telegram WebApp initData mapped into typed fields.
     */
    public function getWebAppData(?Request $request = null): ?TelegramWebAppData
    {
        $query = $this->resolveRequestQuery($request);
        $user = $this->getWebAppUser($request);
        if ($user === null) {
            return null;
        }

        $receiverData = $this->decodeJsonParameter($query['receiver'] ?? null);
        $chatData = $this->decodeJsonParameter($query['chat'] ?? null);

        return new TelegramWebAppData(
            query_id: $query['query_id'] ?? null,
            user: $user,
            receiver: $receiverData === null ? null : new TelegramUser($receiverData),
            chat: $chatData === null ? null : new TelegramChat($chatData),
            chat_type: $query['chat_type'] ?? null,
            chat_instance: $query['chat_instance'] ?? null,
            start_param: $query['start_param'] ?? null,
            can_send_after: isset($query['can_send_after']) ? (int) $query['can_send_after'] : null,
            auth_date: isset($query['auth_date']) ? (int) $query['auth_date'] : null,
            signature: $query['signature'] ?? null,
        );
    }

    /**
     * Proxy for {@link BotApi telegram native bot api} methods.
     */
    public function __call($method, $arguments)
    {
        if (method_exists($this->telegramBotApi, $method)) {
            return $this->telegramBotApi->{$method}(...$arguments);
        }
        throw new BadMethodCallException("Method $method does not exists in Telegram bot api");
    }

    /**
     * The initData fields of the request: from the configured header (the raw Telegram.WebApp.initData
     * string) when it is sent, otherwise from the query string. The header keeps the signed data out of
     * the URLs that web servers and proxies log.
     */
    public function resolveRequestQuery(?Request $request = null): array
    {
        $request ??= \Illuminate\Support\Facades\Request::instance();
        $header = webAppConfig('initDataHeader');
        $initData = is_string($header) && $header !== '' ? $request->header($header) : null;

        if (is_string($initData) && $initData !== '') {
            parse_str($initData, $fields);

            return $fields;
        }

        return $request->query();
    }

    private function decodeJsonParameter(?string $json): ?array
    {
        if ($json === null) {
            return null;
        }
        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Log::error('Error parsing Telegram WebApp data from json', [$json]);

            return null;
        }

        return $data;
    }

    /**
     * Verify integrity of the data received by comparing the received hash parameter with the hexadecimal
     * representation of the HMAC-SHA-256 signature of the data-check-string with the secret key, which is the
     * HMAC-SHA-256 signature of the bot's token with the constant string WebAppData used as a key.
     */
    private function createHashFromQueryString(array $queryParams): string
    {
        $dataDigestKey = $this->crypto->hmacSHA256(telegramToken(), self::SHA256_TOKEN_HASH_KEY, true);
        $dataWithoutHash = array_filter(
            $queryParams,
            fn ($key) => $key !== self::HASH_QUERY_PARAMETER_KEY,
            ARRAY_FILTER_USE_KEY
        );
        ksort($dataWithoutHash);
        $dataCheckString = implode( // 3 * O(N) ~ O(N)
            PHP_EOL,
            array_map(
                fn (string $key, string $value) => "$key=$value",
                array_keys($dataWithoutHash),
                $dataWithoutHash
            )
        );

        return $this->crypto->hmacSHA256($dataCheckString, $dataDigestKey);
    }

    /**
     * Verify the third-party Ed25519 signature using Telegram's public key.
     */
    private function verifySignature(array $queryParams): bool
    {
        $signature = $queryParams[self::SIGNATURE_QUERY_PARAMETER_KEY] ?? null;
        if (! is_string($signature) || $signature === '') {
            return false;
        }

        return $this->crypto->verifyEd25519(
            $this->createSignatureDataCheckString($queryParams),
            $signature,
            webAppConfig('signature.publicKey')
        );
    }

    /**
     * Build the data-check-string Telegram signs for third-party validation:
     * `{bot_id}:WebAppData\n` followed by every field except `hash` and
     * `signature`, sorted alphabetically as `key=value` joined by newlines.
     */
    private function createSignatureDataCheckString(array $queryParams): string
    {
        $data = array_filter(
            $queryParams,
            fn ($key) => $key !== self::HASH_QUERY_PARAMETER_KEY
                && $key !== self::SIGNATURE_QUERY_PARAMETER_KEY,
            ARRAY_FILTER_USE_KEY
        );
        ksort($data);
        $pairs = implode(
            PHP_EOL,
            array_map(
                fn (string $key, string $value) => "$key=$value",
                array_keys($data),
                $data
            )
        );

        return $this->resolveBotId().':'.self::SHA256_TOKEN_HASH_KEY.PHP_EOL.$pairs;
    }

    /**
     * Numeric bot id used in the third-party data-check-string: either the
     * dedicated config value or the id parsed from the bot token.
     */
    private function resolveBotId(): string
    {
        $botId = webAppConfig('signature.botId');
        if (is_string($botId) && $botId !== '') {
            return $botId;
        }

        return explode(':', telegramToken())[0];
    }

    /**
     * Checking that {@link https://core.telegram.org/bots/webapps#webappinitdata Telegram initData} is valid.
     * Genuine initData always carries user and auth_date, and every value in it is a string, so a request that
     * drops one of them or passes an array (?user[]=x) is rejected here instead of failing later with an error.
     */
    private function telegramInitDataValid(array $telegramInitData): bool
    {
        foreach ($telegramInitData as $value) {
            if (! is_string($value)) {
                return false;
            }
        }

        return array_key_exists(self::USER_QUERY_PARAMETER_KEY, $telegramInitData)
            && array_key_exists(self::AUTH_DATE_QUERY_PARAMETER_KEY, $telegramInitData)
            && ! $this->authDateExpired((int) $telegramInitData[self::AUTH_DATE_QUERY_PARAMETER_KEY]);
    }

    /**
     * Checking that Telegram {@link https://core.telegram.org/bots/webapps#webappinitdata auth_date} parameter has expired
     * The lifetime of {@link https://core.telegram.org/bots/webapps#webappinitdata Telegram initData}
     * is set by the telegram-webapp.authDateLifetimeSeconds parameter
     */
    private function authDateExpired(int $authDate): bool
    {
        $authDateLifetime = webAppConfig('authDateLifetimeSeconds', self::DEFAULT_AUTH_DATE_LIFETIME);
        if ($authDateLifetime <= self::DEFAULT_AUTH_DATE_LIFETIME) {
            return false;
        }

        return $this->time->expired($authDate + $authDateLifetime);
    }
}
