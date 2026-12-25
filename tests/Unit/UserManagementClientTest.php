<?php

namespace Usersau\UsersauLaravelClient\Test\Unit;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Usersau\UsersauLaravelClient\Management\UserManagementClient;
use Usersau\UsersauLaravelClient\Management\UserManagementException;
use Usersau\UsersauLaravelClient\Test\TestCase;

class UserManagementClientTest extends TestCase
{
    private const HOST = 'https://identity.example.test';
    private const USERS = self::HOST . '/api/management/v1/users';

    private function client(): UserManagementClient
    {
        config(['usersau.management' => [
            'host' => self::HOST,
            'client_id' => 'service-app',
            'client_secret' => 'test-secret',
        ]]);

        return app(UserManagementClient::class);
    }

    private function token(string $token = 'test-token'): array
    {
        return ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 3600];
    }

    public function test_operations_request_and_reuse_only_their_own_scopes(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::HOST . '/oauth/token' => fn (Request $request) => Http::response($this->token(str_replace(':', '-', $request['scope']))),
            self::USERS . '?*' => Http::response(['data' => [], 'next_cursor' => '42']),
            self::USERS . '/42/sign-ins?*' => Http::response(['data' => [['id' => '9', 'status' => 'failed']], 'next_cursor' => null]),
            self::USERS . '/42/sessions' => Http::response(null, 204),
            self::USERS . '/42' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['data' => ['id' => '42']])
                : Http::response(null, 204),
            self::USERS . '/42/roles' => Http::response(null, 204),
            self::HOST . '/api/management/v1/roles' => Http::response(['data' => [['key' => 'editor', 'permissions' => []]]]),
            self::USERS . '/42/block' => Http::response(null, 204),
            self::USERS . '/42/unblock' => Http::response(null, 204),
            self::USERS . '/42/invitations' => Http::response(['invitation_status' => 'invitation_sent']),
            self::USERS => Http::response(['id' => '42', 'invitation_status' => 'invitation_failed'], 201),
        ]);

        $client = $this->client();
        self::assertSame('42', $client->listUsers(['status' => 'active', 'cursor' => '10'])['next_cursor']);
        self::assertSame('42', $client->getUser('42')['id']);
        $client->updateUser('42', ['name' => 'Updated']);
        $client->blockUser('42');
        $client->unblockUser('42');
        self::assertSame(['id' => '42', 'invitation_status' => 'invitation_failed'], $client->inviteUser(['name' => 'Sam', 'email' => 'sam@example.test']));
        self::assertSame('invitation_sent', $client->resendInvitation('42')['invitation_status']);
        self::assertSame('failed', $client->listSignIns('42', ['limit' => 20])['data'][0]['status']);
        $client->signOutUser('42');
        $client->deleteUser('42');
        self::assertSame('editor', $client->listRoles()[0]['key']);
        $client->setUserRoles('42', ['editor']);

        $tokenRequests = Http::recorded(fn (Request $request) => $request->url() === self::HOST . '/oauth/token');
        self::assertSame(['users:read', 'users:write', 'users:block', 'users:invite', 'users:delete', 'users:roles'], $tokenRequests->map(fn (array $pair) => $pair[0]["scope"])->values()->all());
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === self::USERS . '/42/sessions'
            && $request->hasHeader('Authorization', 'Bearer users-block'));
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === self::USERS . '/42'
            && $request->hasHeader('Authorization', 'Bearer users-delete'));
        Http::assertSent(fn (Request $request) => $request->url() === self::USERS . '/42/sign-ins?limit=20'
            && $request->hasHeader('Authorization', 'Bearer users-read'));
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === self::USERS . '/42/roles'
            && $request->hasHeader('Authorization', 'Bearer users-roles') && $request['roles'] === ['editor']);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && $request->hasHeader('Authorization', 'Bearer users-write') && $request['name'] === 'Updated');
        Http::assertSent(fn (Request $request) => $request->url() === self::HOST . '/oauth/token'
            && $request['grant_type'] === 'client_credentials' && $request['client_secret'] === 'test-secret');
    }

    public function test_invalid_token_is_replaced_once_and_invitation_errors_are_reported(): void
    {
        Http::fake([
            self::HOST . '/oauth/token' => Http::sequence()->push($this->token('old'))->push($this->token('new')),
            self::USERS . '/42/invitations' => Http::sequence()
                ->push(['error' => 'invalid_token'], 401)
                ->push(['invitation_status' => 'invitation_throttled'], 429, ['Retry-After' => '20']),
        ]);

        try {
            $this->client()->resendInvitation('42');
            self::fail('Expected the server invitation error.');
        } catch (UserManagementException $exception) {
            self::assertSame(429, $exception->status);
            self::assertSame('20', $exception->retryAfter);
            self::assertSame('invitation_throttled', $exception->invitationStatus);
        }
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer new'));
    }

    public function test_unsafe_origins_cannot_receive_application_credentials(): void
    {
        Http::fake();

        try {
            (new UserManagementClient(['host' => 'https://example.test/other-path', 'client_id' => 'x', 'client_secret' => 'y']))->listUsers();
            self::fail('Expected invalid configuration.');
        } catch (UserManagementException $exception) {
            self::assertSame(503, $exception->status);
        }
        Http::assertNothingSent();
    }
}
