<?php

namespace App\Services;

use App\Enums\SsoRole;
use App\Exceptions\SSOUnavailableException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class SSOService
{
    public const DIRECTORY_ROLES = ['guest', 'standard', 'administrator', 'super_administrator'];

    private string $apiUrl;

    private string $uiUrl;

    private string $clientId;

    private string $clientSecret;

    private string $redirectUri;

    public function __construct()
    {
        $this->apiUrl = config('services.lgu_sso.api_url', '');
        $this->uiUrl = config('services.lgu_sso.ui_url', '');
        $this->clientId = config('services.lgu_sso.client_id') ?? '';
        $this->clientSecret = config('services.lgu_sso.client_secret') ?? '';
        $this->redirectUri = config('services.lgu_sso.redirect_uri', '');
    }

    public function getLoginUrl(string $state): string
    {
        return $this->uiUrl.'/sso/login?'.http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'state' => $state,
        ]);
    }

    /** @return array{access_token: string, expires_in: int|null}|null */
    public function exchangeCode(string $code): ?array
    {
        $this->checkCooldown();
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(10)->withHeaders([
                'X-Client-ID' => $this->clientId,
                'X-Client-Secret' => $this->clientSecret,
            ])->post($this->apiUrl.'/api/v1/sso/exchange', [
                'code' => $code,
                'redirect_uri' => $this->redirectUri,
            ]);

        } catch (ConnectionException $e) {
            throw $this->unavailable('SSO code exchange is unavailable.', previous: $e);
        }
        if (in_array($response->status(), [400, 401, 403, 404, 422], true)) {
            return null;
        }
        if (! $response->successful()) {
            throw $this->unavailable('SSO code exchange is unavailable.', $response->header('Retry-After'));
        }
        $payload = $response->json();
        if (! is_array($payload) || ! is_string($payload['access_token'] ?? null)
            || trim($payload['access_token']) === '' || ! is_string($payload['token_type'] ?? null)
            || strcasecmp($payload['token_type'], 'Bearer') !== 0
            || ! array_key_exists('expires_in', $payload)
            || ($payload['expires_in'] !== null && (! is_int($payload['expires_in']) || $payload['expires_in'] < 1))) {
            throw new SSOUnavailableException('SSO returned an invalid exchange response.', retryAfter: 2);
        }

        return Arr::only($payload, ['access_token', 'expires_in']);
    }

    public function authorizeForRequest(Request $request, string $token): ?array
    {
        $key = self::class.':authorization:'.hash('sha256', json_encode([
            $this->apiUrl, $this->clientId, $this->clientSecret, $token,
        ], JSON_THROW_ON_ERROR));
        if ($request->attributes->has($key)) {
            return $request->attributes->get($key);
        }

        $authorization = $this->authorize($token);
        if (($authorization['authorized'] ?? false) === true) {
            $request->attributes->set($key, $authorization);
        }

        return $authorization;
    }

    public function authorize(string $token): ?array
    {
        $this->checkCooldown();
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(10)->withHeaders([
                'X-Client-ID' => $this->clientId,
                'X-Client-Secret' => $this->clientSecret,
            ])->post($this->apiUrl.'/api/v1/sso/authorize', ['token' => $token]);
        } catch (ConnectionException $e) {
            Log::warning('SSO upstream request failed.', ['endpoint' => '/sso/authorize', 'status' => 'connection_error']);
            throw $this->unavailable('SSO authorization is unavailable. Please retry.', previous: $e);
        }

        if (! $response->successful()) {
            Log::warning('SSO upstream request failed.', [
                'endpoint' => '/sso/authorize',
                'status' => $response->status(),
                'retry_after' => $response->header('Retry-After'),
            ]);
        }
        if (in_array($response->status(), [401, 403], true)) {
            return null;
        }
        if (! $response->successful() || ! is_array($response->json()) || ! is_bool($response->json('authorized'))) {
            throw $this->unavailable('SSO authorization is unavailable. Please retry.', $response->header('Retry-After'));
        }

        if ($response->json('authorized') === true
            && (! is_string($response->json('role')) || SsoRole::tryFrom($response->json('role')) === null
                || ! is_string($response->json('employee.uuid')) || ! Str::isUuid($response->json('employee.uuid')))) {
            return null;
        }

        return $response->json();
    }

    public function offices(int $page = 1): array
    {
        return $this->referencePage('/sso/offices', $page);
    }

    public function office(int $id): ?array
    {
        $payload = $this->directoryRequest('/sso/offices/'.$id, [], true);
        if ($payload === null) {
            return null;
        }
        $office = $this->validatedOffice($payload['data'] ?? null);
        if ($office['id'] !== $id) {
            throw new SSOUnavailableException('SSO returned an unexpected office identity.');
        }

        return $office;
    }

    public function directory(array $query = []): array
    {
        $payload = $this->directoryRequest('/sso/directory', [
            ...Arr::only($query, ['search', 'page', 'per_page']),
            'roles' => self::DIRECTORY_ROLES,
        ]);
        $this->validatePage($payload);
        $payload['data'] = array_map(fn ($person) => $this->validatedPerson($person), $payload['data']);

        return Arr::only($payload, ['data', 'meta']);
    }

    public function directoryUser(string $uuid): ?array
    {
        if (! Str::isUuid($uuid)) {
            return null;
        }
        $payload = $this->directoryRequest('/sso/directory/'.$uuid, ['roles' => self::DIRECTORY_ROLES], true);
        if ($payload === null) {
            return null;
        }
        $person = $this->validatedPerson($payload['data'] ?? null);
        if ($person['uuid'] !== $uuid) {
            throw new SSOUnavailableException('SSO returned an unexpected user identity.');
        }

        return $person;
    }

    private function directoryRequest(string $path, array $query = [], bool $allowMissing = false): ?array
    {
        $this->checkCooldown();
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(10)->withHeaders([
                'X-Client-ID' => $this->clientId,
                'X-Client-Secret' => $this->clientSecret,
            ])->get($this->apiUrl.'/api/v1'.$path, $query);
        } catch (ConnectionException $e) {
            Log::warning('SSO upstream request failed.', ['endpoint' => $this->safeEndpoint($path), 'status' => 'connection_error']);
            throw $this->unavailable('SSO directory is unavailable. Please retry.', previous: $e);
        }
        if (! $response->successful()) {
            Log::warning('SSO upstream request failed.', [
                'endpoint' => $this->safeEndpoint($path),
                'status' => $response->status(),
                'retry_after' => $response->header('Retry-After'),
            ]);
        }
        if ($allowMissing && in_array($response->status(), [401, 403, 404], true)) {
            return null;
        }
        if (! $response->successful() || ! is_array($response->json())) {
            // A denied employee/client is not evidence of a shared upstream outage.
            if (in_array($response->status(), [401, 403], true)) {
                throw new SSOUnavailableException('SSO directory is unavailable. Please retry.');
            }
            throw $this->unavailable('SSO directory is unavailable. Please retry.', $response->header('Retry-After'));
        }

        return $response->json();
    }

    private function cooldownKey(): string
    {
        return 'opts:sso-unavailable:'.hash('sha256', $this->apiUrl.'|'.$this->clientId);
    }

    private function checkCooldown(): void
    {
        try {
            $until = Cache::get($this->cooldownKey());
        } catch (Throwable $exception) {
            throw new SSOUnavailableException('SSO availability checks are unavailable. Please retry.', previous: $exception, retryAfter: 2);
        }
        if (is_int($until) && $until > now()->timestamp) {
            throw new SSOUnavailableException('SSO is temporarily unavailable. Please retry.', retryAfter: min(300, $until - now()->timestamp));
        }
    }

    private function unavailable(string $message, ?string $retryAfter = null, ?Throwable $previous = null): SSOUnavailableException
    {
        $delay = $this->retryDelay($retryAfter);
        try {
            // Store failures only. Concurrent short failures must not shorten a rate-limit delay.
            Cache::lock($this->cooldownKey().':lock', 5)->block(1, function () use (&$delay) {
                $existing = Cache::get($this->cooldownKey());
                $delay = max($delay, is_int($existing) ? min(300, $existing - now()->timestamp) : 0);
                Cache::put($this->cooldownKey(), now()->timestamp + $delay, $delay);
            });
        } catch (Throwable) {
            Log::warning('SSO failure cooldown could not be stored.');
        }

        return new SSOUnavailableException($message, previous: $previous, retryAfter: $delay);
    }

    private function retryDelay(?string $value): int
    {
        $value = trim($value ?? '');
        if (strlen($value) > 128 || str_contains($value, "\0")) {
            return 2;
        }
        if (preg_match('/\A[0-9]{1,10}\z/', $value)) {
            return max(1, min(300, (int) $value));
        }
        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            return max(1, min(300, $date->getTimestamp() - now()->timestamp));
        }

        return 2;
    }

    private function safeEndpoint(string $path): string
    {
        return preg_replace('#^(/sso/(?:directory|offices))/[^/]+$#', '$1/{id}', $path);
    }

    private function referencePage(string $path, int $page): array
    {
        $payload = $this->directoryRequest($path, ['page' => $page, 'per_page' => 100]);
        $this->validatePage($payload);
        if ($payload['meta']['page'] !== $page) {
            throw new SSOUnavailableException('SSO returned an unexpected directory page.');
        }
        $payload['data'] = array_map(fn ($office) => $this->validatedOffice($office), $payload['data']);

        return Arr::only($payload, ['data', 'meta']);
    }

    private function validatePage(array $payload): void
    {
        $this->validatePayload($payload, [
            'data' => ['present', 'array'],
            'meta.page' => ['required', 'integer', 'min:1'],
            'meta.per_page' => ['required', 'integer', 'min:1'],
            'meta.has_more' => ['required', 'boolean'],
        ]);
        if (! array_is_list($payload['data']) || ! is_bool($payload['meta']['has_more'])) {
            throw new SSOUnavailableException('SSO returned an invalid directory page.');
        }
    }

    private function validatedOffice(mixed $office): array
    {
        $this->validatePayload($office, [
            'id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'abbreviation' => ['required', 'string', 'max:50'],
            'is_active' => ['required', 'boolean'],
        ]);

        return Arr::only($office, ['id', 'name', 'abbreviation', 'is_active']);
    }

    private function validatedPerson(mixed $person): array
    {
        $rules = [
            'uuid' => ['required', 'uuid'],
            'full_name' => ['required', 'string', 'max:255'],
            'initials' => ['present', 'nullable', 'string'],
            'role' => ['required', 'in:'.implode(',', self::DIRECTORY_ROLES)],
            'office_id' => ['present', 'nullable', 'integer', 'min:1'],
            'office_name' => ['present', 'nullable', 'string'],
            'office_abbreviation' => ['present', 'nullable', 'string'],
            'position_id' => ['present', 'nullable', 'integer', 'min:1'],
            'position_title' => ['present', 'nullable', 'string', 'max:255'],
        ];
        $this->validatePayload($person, $rules);

        return Arr::only($person, array_keys($rules));
    }

    private function validatePayload(mixed $payload, array $rules): void
    {
        if (! is_array($payload) || Validator::make($payload, $rules)->fails()) {
            throw new SSOUnavailableException('SSO returned an invalid directory response.');
        }
    }

    public function logout(string $token): bool
    {
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5)->withToken($token)
                ->post($this->apiUrl.'/api/v1/auth/logout');

            return $response->successful();
        } catch (\Exception $e) {
            Log::warning('SSO logout unavailable; local access was cleared.');

            return false;
        }
    }
}
