<?php

namespace Usersau\UsersauLaravelClient\Test\Unit;

use Illuminate\Support\Facades\Http;
use Usersau\UsersauLaravelClient\Identity\IdentityClient;
use Usersau\UsersauLaravelClient\Identity\PreferencesException;
use Usersau\UsersauLaravelClient\Identity\ProfileException;
use Usersau\UsersauLaravelClient\Identity\UserProfile;
use Usersau\UsersauLaravelClient\Test\TestCase;
use Usersau\UsersauLaravelClient\Test\TestUser;

class IdentityClientTest extends TestCase
{
    private function user(): TestUser
    {
        return TestUser::create(['name' => 'Jane', 'email' => 'jane@example.test', 'usersau_id' => 'subject-1', 'usersau_access_token' => 'access', 'usersau_refresh_token' => 'refresh']);
    }

    private function preferences(int $version = 1): array
    {
        return ['sub' => 'subject-1', 'locale' => 'zh-CN', 'timezone' => 'Australia/Sydney', 'theme' => 'dark', 'version' => $version];
    }

    public function test_standard_profile_is_optional_typed_and_does_not_expose_arbitrary_claims(): void
    {
        $profile = new UserProfile(['sub' => 'subject-1', 'given_name' => 'Jane', 'email_verified' => false, 'updated_at' => 123,
            'password' => 'secret', 'address' => ['locality' => 'Sydney', 'secret' => 'hidden'], UserProfile::PREFERENCES_CLAIM => $this->preferences()]);
        $this->assertSame('Jane', $profile->toArray()['given_name']);
        $this->assertFalse($profile->toArray()['email_verified']);
        $this->assertArrayNotHasKey('password', $profile->toArray());
        $this->assertSame(['locality' => 'Sydney'], $profile->toArray()['address']);
        $this->assertSame(1, $profile->preferences()['version']);
        $this->assertNull((new UserProfile(['sub' => 'different', UserProfile::PREFERENCES_CLAIM => $this->preferences()]))->preferences());
    }

    public function test_malformed_preferences_and_unsafe_profile_urls_are_omitted(): void
    {
        $profile = new UserProfile(['sub' => 'subject-1', 'picture' => 'javascript:alert(1)',
            UserProfile::PREFERENCES_CLAIM => array_merge($this->preferences(), ['locale' => ['invalid']])]);
        $this->assertNull($profile->preferences());
        $this->assertArrayNotHasKey('picture', $profile->toArray());
    }

    public function test_fetch_and_patch_use_the_authenticated_subject_and_whitelisted_fields(): void
    {
        Http::fake(['localhost/api/interface-preferences' => Http::response($this->preferences())]);
        $user = $this->user();
        $client = new IdentityClient();
        $this->assertSame('dark', $client->fetch($user)['theme']);
        $client->update($user, ['theme' => 'dark', 'user_id' => 999, 'email_verified' => true], 0);
        Http::assertSent(function ($request) {
            return $request->method() === 'PATCH' && $request->hasHeader('Authorization', 'Bearer access')
                && $request->data() === ['theme' => 'dark', 'expected_version' => 0];
        });
    }

    public function test_conflict_preserves_current_server_values(): void
    {
        Http::fake(['*' => Http::response(['error' => 'preferences_conflict', 'preferences' => $this->preferences(2)], 409)]);

        try {
            (new IdentityClient())->update($this->user(), ['theme' => 'light'], 0);
            $this->fail('Expected a conflict.');
        } catch (PreferencesException $exception) {
            $this->assertSame(409, $exception->status);
            $this->assertSame(2, $exception->preferences['version']);
        }
    }

    public function test_a_response_for_another_subject_is_rejected(): void
    {
        Http::fake(['*' => Http::response(array_merge($this->preferences(), ['sub' => 'other']))]);
        $this->expectException(PreferencesException::class);
        (new IdentityClient())->fetch($this->user());
    }

    public function test_expired_tokens_refresh_once_without_expanding_scopes(): void
    {
        Http::fake([
            'localhost/api/interface-preferences' => Http::sequence()->push([], 401)->push($this->preferences()),
            'localhost/oauth/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh']),
        ]);
        $user = $this->user();
        $this->assertSame('dark', (new IdentityClient())->fetch($user)['theme']);
        $this->assertSame('new-access', $user->fresh()->usersau_access_token);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/oauth/token') && !isset($request['scope']));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer new-access'));
    }

    public function test_missing_scope_requires_reauthorization_without_refreshing_or_leaking_response_bodies(): void
    {
        Http::fake(['*' => Http::response(['debug' => 'secret-server-body'], 403)]);

        try {
            (new IdentityClient())->fetch($this->user());
            $this->fail('Expected an authorization failure.');
        } catch (PreferencesException $exception) {
            $this->assertSame(403, $exception->status);
            $this->assertSame('preferences_reauthorization_required', $exception->getMessage());
        }
        Http::assertSentCount(1);
    }

    private function profile(int $version = 1, array $overrides = []): array
    {
        return array_merge(['sub' => 'subject-1', 'name' => 'Jane Doe', 'given_name' => 'Jane', 'family_name' => 'Doe', 'phone_number' => '+61400000000', 'phone_number_verified' => false, 'version' => $version], $overrides);
    }

    public function test_profile_fetch_and_update_send_only_profile_fields_with_the_version(): void
    {
        Http::fake(['localhost/api/identity-profile' => Http::response($this->profile())]);
        $user = $this->user();
        $client = new IdentityClient();
        $this->assertSame('+61400000000', $client->fetchProfile($user)['phone_number']);
        $saved = $client->updateProfile($user, ['name' => 'Jane Doe', 'phone_number' => '+61400000000', 'email' => 'x@example.test', 'phone_number_verified' => true], 3);
        $this->assertSame(1, $saved['version']);
        Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request->url() === 'http://localhost/api/identity-profile'
            && $request->hasHeader('Authorization', 'Bearer access')
            && $request->data() === ['name' => 'Jane Doe', 'phone_number' => '+61400000000', 'expected_version' => 3]);
    }

    public function test_profile_conflicts_carry_the_current_profile_and_refusals_carry_field_messages(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['error' => 'profile_conflict', 'profile' => $this->profile(4, ['name' => 'Changed elsewhere'])], 409)
            ->push(['message' => 'invalid', 'errors' => ['phone_number' => ['This field is managed by your administrator.']]], 422)]);
        $client = new IdentityClient();
        $user = $this->user();

        try {
            $client->updateProfile($user, ['name' => 'Mine'], 1);
            $this->fail('Expected a conflict.');
        } catch (ProfileException $exception) {
            $this->assertSame([409, 'Changed elsewhere', 4], [$exception->status, $exception->profile['name'], $exception->profile['version']]);
        }

        try {
            $client->updateProfile($user, ['phone_number' => '+61411111111'], 4);
            $this->fail('Expected a refusal.');
        } catch (ProfileException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertSame(['phone_number' => 'This field is managed by your administrator.'], $exception->errors);
        }
    }

    public function test_profiles_for_another_subject_or_with_bad_values_are_rejected(): void
    {
        $user = $this->user();
        $bads = [['sub' => 'other'], ['phone_number' => '0400 000 000'], ['version' => '1'], ['phone_number_verified' => 'yes']];
        $sequence = Http::sequence();
        foreach ($bads as $bad) {
            $sequence->push($this->profile(1, $bad));
        }
        Http::fake(['*' => $sequence]);
        foreach ($bads as $bad) {
            try {
                (new IdentityClient())->fetchProfile($user);
                $this->fail('Expected a rejection for '.json_encode($bad));
            } catch (ProfileException $exception) {
                $this->assertSame(502, $exception->status);
            }
        }
    }

    public function test_an_expired_token_refreshes_once_with_the_client_given_to_the_constructor(): void
    {
        config(['services.usersau.client_id' => 'staff-client']);
        Http::fake([
            'https://customers.example/api/identity-profile' => Http::sequence()->push([], 401)->push($this->profile()),
            'https://customers.example/oauth/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh']),
        ]);
        $user = $this->user();
        $client = new IdentityClient(['host' => 'https://customers.example', 'client_id' => 'customer-client', 'client_secret' => 'secret']);

        $this->assertSame('Jane Doe', $client->fetchProfile($user)['name']);
        $this->assertSame('new-access', $user->fresh()->usersau_access_token);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/oauth/token') && $request['client_id'] === 'customer-client' && $request['grant_type'] === 'refresh_token');
    }

    public function test_a_missing_token_means_signing_in_again(): void
    {
        $user = $this->user();
        $user->forceFill(['usersau_access_token' => null])->save();
        $this->expectExceptionObject(new ProfileException(401));
        (new IdentityClient())->fetchProfile($user);
    }
}
