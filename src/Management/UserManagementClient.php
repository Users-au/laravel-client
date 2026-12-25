<?php

namespace Usersau\UsersauLaravelClient\Management;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class UserManagementClient
{
    private const USERS_PATH = '/api/management/v1/users';
    private const ROLES_PATH = '/api/management/v1/roles';

    /** @var array<string, array{token: string, validUntil: float}> */
    private array $grants = [];

    private readonly array $credentials;

    /**
     * @param array{host?: string, client_id?: string, client_secret?: string}|null $credentials
     *   The optional configuration overrides usersau.management for this client instance.
     */
    public function __construct(#[\SensitiveParameter] ?array $credentials = null)
    {
        $this->credentials = $credentials ?? config('usersau.management', []);
    }

    /**
     * @param array{search?: string, status?: 'active'|'blocked'|'verified'|'unverified', role?: string, limit?: int, cursor?: string} $options
     * @return array{data: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function listUsers(array $options = []): array
    {
        return $this->request('users:read', 'GET', self::USERS_PATH, 200, ['query' => $options]);
    }

    /** @return array<string, mixed> */
    public function getUser(string $id): array
    {
        return $this->request('users:read', 'GET', $this->userPath($id), 200)['data'];
    }

    /** @param array{name?: string, email?: string, profile?: array<string, mixed>} $changes */
    public function updateUser(string $id, array $changes): void
    {
        $this->request('users:write', 'PATCH', $this->userPath($id), 204, ['json' => $changes]);
    }

    public function blockUser(string $id): void
    {
        $this->request('users:block', 'POST', $this->userPath($id) . '/block', 204);
    }

    public function unblockUser(string $id): void
    {
        $this->request('users:block', 'POST', $this->userPath($id) . '/unblock', 204);
    }

    /** Ends the user's Users.au sessions and revokes their tokens without blocking them. */
    public function signOutUser(string $id): void
    {
        $this->request('users:block', 'DELETE', $this->userPath($id) . '/sessions', 204);
    }

    /** Deletes the user permanently. This cannot be undone. */
    public function deleteUser(string $id): void
    {
        $this->request('users:delete', 'DELETE', $this->userPath($id), 204);
    }

    /**
     * The roles a user of this project can have.
     *
     * @return list<array{key: string, name: string, description: ?string, permissions: list<string>}>
     */
    public function listRoles(): array
    {
        return $this->request('users:read', 'GET', self::ROLES_PATH, 200)['data'];
    }

    /**
     * Replaces the user's roles. An empty list takes all of them away.
     *
     * @param list<string> $roles Role keys.
     */
    public function setUserRoles(string $id, array $roles): void
    {
        $this->request('users:roles', 'PUT', $this->userPath($id) . '/roles', 204, ['json' => ['roles' => array_values($roles)]]);
    }

    /**
     * The user's sign-ins and failed sign-in attempts, newest first.
     *
     * @param array{limit?: int, cursor?: string} $options
     * @return array{data: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function listSignIns(string $id, array $options = []): array
    {
        return $this->request('users:read', 'GET', $this->userPath($id) . '/sign-ins', 200, ['query' => $options]);
    }

    /**
     * @param array{name: string, email: string, password?: string, password_confirmation?: string} $input
     * @return array{id: string, invitation_status: string}
     */
    public function inviteUser(#[\SensitiveParameter] array $input): array
    {
        return $this->request('users:invite', 'POST', self::USERS_PATH, 201, ['json' => $input]);
    }

    /** @return array{invitation_status: string} */
    public function resendInvitation(string $id): array
    {
        return $this->request('users:invite', 'POST', $this->userPath($id) . '/invitations', 200);
    }

    private function userPath(string $id): string
    {
        if (!ctype_digit($id)) {
            throw new InvalidArgumentException('A Users.au user ID must be a decimal string.');
        }

        return self::USERS_PATH . '/' . $id;
    }

    private function request(string $scope, string $method, string $path, int $status, #[\SensitiveParameter] array $options = []): array
    {
        try {
            $response = $this->connection()->withToken($this->token($scope))->send($method, $path, $options);

            // The API rejects this token before executing the operation.
            if ($response->status() === 401 && $response->json('error') === 'invalid_token') {
                unset($this->grants[$scope]);
                $response = $this->connection()->withToken($this->token($scope))->send($method, $path, $options);
            }
        } catch (ConnectionException) {
            throw new UserManagementException(503);
        }

        return $this->expect($response, $status);
    }

    private function token(string $scope): string
    {
        $cached = $this->grants[$scope] ?? null;
        if ($cached !== null && $cached['validUntil'] > microtime(true)) {
            return $cached['token'];
        }
        $id = $this->credentials['client_id'] ?? null;
        $secret = $this->credentials['client_secret'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($secret) || $secret === '') {
            throw new UserManagementException(503);
        }

        $data = $this->expect($this->connection()->asForm()->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $id,
            'client_secret' => $secret,
            'scope' => $scope,
        ]), 200);
        $token = $data['access_token'] ?? null;
        $type = $data['token_type'] ?? null;
        $ttl = $data['expires_in'] ?? null;
        if (!is_string($token) || !preg_match('#^[a-zA-Z0-9._~+/=-]+$#D', $token)
            || !is_string($type) || strcasecmp($type, 'Bearer') !== 0 || !is_int($ttl) || $ttl <= 0) {
            throw new UserManagementException(502);
        }

        $ttl = min($ttl, 3600);
        $this->grants[$scope] = ['token' => $token, 'validUntil' => microtime(true) + $ttl - min(30, $ttl / 2)];

        return $token;
    }

    private function connection(): PendingRequest
    {
        $host = $this->credentials['host'] ?? null;
        $url = is_string($host) ? parse_url($host) : false;
        if (!$url || !filter_var($host, FILTER_VALIDATE_URL) || ($url['scheme'] ?? null) !== 'https'
            || !in_array($url['path'] ?? '', ['', '/'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url))) {
            throw new UserManagementException(503);
        }

        return Http::baseUrl(rtrim($host, '/'))->acceptJson()->timeout(15)->withoutRedirecting();
    }

    private function expect(Response $response, int $status): array
    {
        if ($response->status() !== $status) {
            $code = $response->json('error');
            $invitation = $response->json('invitation_status');

            throw new UserManagementException(
                $response->status(),
                is_string($code) && preg_match('/^[a-z_]+$/D', $code) ? $code : null,
                $response->header('Retry-After') ?: null,
                in_array($invitation, ['invitation_sent', 'invitation_blocked', 'invitation_throttled', 'invitation_failed'], true) ? $invitation : null,
            );
        }
        if ($status === 204) {
            return [];
        }
        $data = $response->json();
        if (!is_array($data)) {
            throw new UserManagementException(502);
        }

        return $data;
    }
}
