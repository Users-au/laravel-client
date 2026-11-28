<?php

namespace Usersau\UsersauLaravelClient\Identity;

use Illuminate\Support\Facades\Http;
use Throwable;

class IdentityClient
{
    /**
     * @param array{host?: string, client_id?: string, client_secret?: string}|null $credentials
     *        Users.au host and OAuth client to use; null reads config('services.usersau').
     *        An application with a second Users.au client (for example its customers'
     *        sign-in) passes that client's settings.
     */
    public function __construct(private readonly ?array $credentials = null)
    {
    }

    private function credential(string $key): ?string
    {
        $value = $this->credentials !== null ? ($this->credentials[$key] ?? null) : config('services.usersau.' . $key);

        return is_string($value) ? $value : null;
    }

    public function issuer(): string
    {
        $host = rtrim((string) $this->credential('host'), '/');
        $scheme = parse_url($host, PHP_URL_SCHEME);
        if (!filter_var($host, FILTER_VALIDATE_URL) || parse_url($host, PHP_URL_USER) || parse_url($host, PHP_URL_QUERY) || parse_url($host, PHP_URL_FRAGMENT)
            || ($scheme !== 'https' && !($scheme === 'http' && app()->environment('local', 'testing')))) {
            throw new PreferencesException(503);
        }

        return $host;
    }

    public function fetch($user): array
    {
        return $this->request($user, 'get');
    }

    public function update($user, array $changes, int $expectedVersion): array
    {
        return $this->request($user, 'patch', array_merge(array_intersect_key($changes, array_flip(['locale', 'timezone', 'theme'])), ['expected_version' => $expectedVersion]));
    }

    /**
     * The profile the user keeps on Users.au: name, given and family names and, with the
     * phone or profile:write scope, phone and whether it is verified. Needs the profile scope.
     *
     * @return array{sub: string, name: ?string, given_name: ?string, family_name: ?string, phone_number?: ?string, phone_number_verified?: bool, version: int}
     */
    public function fetchProfile($user): array
    {
        return $this->profileRequest(fn () => $this->send($user, 'get', '/api/identity-profile'), $user);
    }

    /**
     * Change name, given/family name or phone (E.164 or null). Needs the profile:write scope.
     * $expectedVersion is the version last read: if the profile changed since, nothing is saved
     * and ProfileException 409 carries the current profile. A new phone number is unverified.
     */
    public function updateProfile($user, array $changes, int $expectedVersion): array
    {
        $payload = array_merge(array_intersect_key($changes, array_flip(['name', 'given_name', 'family_name', 'phone_number'])), ['expected_version' => $expectedVersion]);

        return $this->profileRequest(fn () => $this->send($user, 'patch', '/api/identity-profile', $payload), $user);
    }

    private function profileRequest(callable $send, $user): array
    {
        try {
            $response = $send();
        } catch (PreferencesException $exception) {
            throw new ProfileException($exception->status);
        }
        if ($response->status() === 409) {
            throw new ProfileException(409, $this->validateProfile($response->json('profile'), $user));
        }
        if (!$response->successful()) {
            throw new ProfileException(in_array($response->status(), [401, 403, 422], true) ? $response->status() : 503, null, $response->status() === 422 ? $this->fieldErrors($response->json('errors')) : []);
        }

        return $this->validateProfile($response->json(), $user);
    }

    /** @return array<string, string> the first message per field, for showing next to the form */
    private function fieldErrors($errors): array
    {
        $messages = [];
        foreach (is_array($errors) ? $errors : [] as $field => $list) {
            if (is_string($field) && is_array($list) && is_string($list[0] ?? null)) {
                $messages[$field] = $list[0];
            }
        }

        return $messages;
    }

    private function validateProfile($data, $user): array
    {
        $text = fn ($value) => $value === null || (is_string($value) && mb_strlen($value) <= 255);
        if (!is_array($data) || ($data['sub'] ?? null) !== (string) $user->usersau_id
            || !is_int($data['version'] ?? null) || $data['version'] < 0
            || !$text($data['name'] ?? null) || !$text($data['given_name'] ?? null) || !$text($data['family_name'] ?? null)
            || (array_key_exists('phone_number', $data) && $data['phone_number'] !== null && (!is_string($data['phone_number']) || !preg_match('/^\+[1-9]\d{1,14}$/D', $data['phone_number'])))
            || (array_key_exists('phone_number_verified', $data) && !is_bool($data['phone_number_verified']))) {
            throw new ProfileException(502);
        }

        return array_intersect_key($data, array_flip(['sub', 'name', 'given_name', 'family_name', 'phone_number', 'phone_number_verified', 'version']));
    }

    /** One request with the user's token, refreshed once on 401. */
    private function send($user, string $method, string $path, array $payload = [])
    {
        $host = $this->issuer();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if (!$user->usersau_access_token || !$user->usersau_id) {
                throw new PreferencesException(401);
            }

            try {
                $response = Http::acceptJson()->withToken($user->usersau_access_token)->timeout(5)->connectTimeout(2)
                    ->withoutRedirecting()->{$method}($host . $path, $payload);
            } catch (Throwable $exception) {
                throw new PreferencesException(503);
            }
            if ($response->status() === 401 && $attempt === 0 && $user->usersau_refresh_token) {
                $this->refresh($user);

                continue;
            }

            return $response;
        }

        throw new PreferencesException(401);
    }

    private function request($user, string $method, array $payload = []): array
    {
        $response = $this->send($user, $method, '/api/interface-preferences', $payload);
        if ($response->status() === 409) {
            throw new PreferencesException(409, $this->validate($response->json('preferences'), $user));
        }
        if (!$response->successful()) {
            throw new PreferencesException(in_array($response->status(), [401, 403], true) ? $response->status() : 503);
        }

        return $this->validate($response->json(), $user);
    }

    private function validate($data, $user): array
    {
        if (!is_array($data) || ($data['sub'] ?? null) !== (string) $user->usersau_id
            || !is_int($data['version'] ?? null) || $data['version'] < 0
            || !in_array($data['theme'] ?? null, ['system', 'light', 'dark'], true)
            || (isset($data['locale']) && (!is_string($data['locale']) || !preg_match('/^[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*$/D', $data['locale'])))
            || (isset($data['timezone']) && (!is_string($data['timezone']) || !in_array($data['timezone'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)))) {
            throw new PreferencesException(502);
        }

        return array_intersect_key($data, array_flip(['sub', 'locale', 'timezone', 'theme', 'version']));
    }

    private function refresh($user): void
    {
        $original = $user->usersau_access_token;
        $user->getConnection()->transaction(function () use ($user, $original): void {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($current->usersau_access_token !== $original) {
                $user->setRawAttributes($current->getAttributes(), true);

                return;
            }

            try {
                $response = Http::asForm()->acceptJson()->timeout(5)->connectTimeout(2)->withoutRedirecting()->post($this->issuer() . '/oauth/token', [
                    'grant_type' => 'refresh_token', 'refresh_token' => $current->usersau_refresh_token,
                    'client_id' => $this->credential('client_id'), 'client_secret' => $this->credential('client_secret'),
                ]);
            } catch (Throwable $exception) {
                throw new PreferencesException(503);
            }
            if (!$response->successful() || !is_string($response->json('access_token')) || $response->json('access_token') === '') {
                throw new PreferencesException(401);
            }
            $current->forceFill([
                'usersau_access_token' => $response->json('access_token'),
                'usersau_refresh_token' => is_string($response->json('refresh_token')) ? $response->json('refresh_token') : $current->usersau_refresh_token,
            ])->save();
            $user->setRawAttributes($current->getAttributes(), true);
        });
    }
}
