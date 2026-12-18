<?php

namespace Usersau\UsersauLaravelClient\Management;

use RuntimeException;

class UserManagementException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly ?string $errorCode = null,
        public readonly ?string $retryAfter = null,
        public readonly ?string $invitationStatus = null,
    ) {
        parent::__construct("Users.au user management request failed (HTTP {$status}).");
    }
}
