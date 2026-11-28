<?php

namespace Usersau\UsersauLaravelClient\Identity;

use RuntimeException;

/**
 * A profile read or change that did not go through.
 *
 * - 409: the profile changed since it was read; $profile is the current one. Nothing was saved.
 * - 422: Users.au refused a value (for example a field the tenant does not let users edit);
 *        $errors has one message per field.
 * - 401/403: the user must sign in again (refreshing a token cannot add the profile:write scope).
 * - 502/503: invalid response or Users.au unavailable; keep the last confirmed values.
 */
class ProfileException extends RuntimeException
{
    /**
     * @param array<string, string> $errors
     */
    public function __construct(public readonly int $status, public readonly ?array $profile = null, public readonly array $errors = [])
    {
        parent::__construct(match (true) {
            $status === 409 => 'profile_conflict',
            $status === 422 => 'profile_invalid',
            $status === 401 || $status === 403 => 'profile_reauthorization_required',
            default => 'profile_unavailable',
        });
    }
}
