# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.4.0] - 2026-12-25

### Added

- User Management API: `listRoles()` reads the roles of the project, `setUserRoles($id, $roles)` replaces the roles of one user (permission `users:roles`), `listUsers(['role' => …])` lists only users who have a role, and each user carries `roles`.

## [3.1.0] - 2026-11-28

### Added

- `IdentityClient::fetchProfile()` and `updateProfile()` read and change the name, given/family name and phone a user keeps on Users.au (`/api/identity-profile`, scopes `profile` and `profile:write`), with the same subject validation, single token refresh and version check as preferences. `ProfileException` carries the current profile on 409 and per-field messages on 422. Needs the Auth profile sync API.
- `new IdentityClient($credentials)` takes the Users.au host and OAuth client to use, for applications with a second client (for example customer sign-in). Without it the client reads `services.usersau` as before.

### Changed

- Require Laravel/Illuminate ^12.71.0. Laravel 12.70 and earlier are affected by security advisory PKSA-yxbx-3c9s-cjt9, and Composer no longer installs them by default, so CI could not test the old minimum.

## [3.0.0] - 2026-11-09

### Changed

- Use PAR by default for SDK routes. Existing integrations can set `par_enabled=false` to retain their previous OAuth flow.
- Restore PKCE during independent callback requests and add account and logout URLs that create fresh application contexts. Deploy the Auth account-context endpoint before enabling the new flow.

## [2.1.0] - 2026-10-30

### Changed
- Require Socialite provider 2 for standard sub/picture mapping and bounded UserInfo transport. Reject malformed upstream profile data before creating a local account.

## [2.0.0] - 2026-10-30

### Changed
- Coordinate the Auth/Kshop upgrade on PHP ^8.5.12 and Laravel/Illuminate ^12.70.0. Remove older framework/runtime constraints and CI matrix entries; test the minimum and current Laravel 12 versions with PHPUnit 11.
- Request account preference read/write scopes by default. Deploy the Auth provider first and reauthorize existing grants. See docs/identity-preferences.md.

## [1.3.0] - 2026-10-30

### Added
- Preserve standard OIDC UserInfo fields in a typed profile and emit UserProfileSynchronized during login. Validate subject consistency before updating the local account.
- Add opt-in preference scopes and a versioned IdentityClient with fixed issuer, subject validation, bounded token refresh, and safe error codes.
- Keep existing SDK login/registration defaults compatible. See docs/identity-preferences.md for adoption and reauthorization.

## [1.2.2] - 2026-10-25

### Fixed
- Request `openid`, `profile`, and `email` during OAuth login so strict clients return the identity fields required to create and update local users.

## [Unreleased]

### Added
- Comprehensive test suite with PHPUnit 10.x support
- GitHub Actions workflows for automated testing and code quality checks
- Support for PHP 8.0, 8.1, 8.2, and 8.3
- Support for Laravel 8.x, 9.x, and 10.x
- Detailed API documentation in README
- Troubleshooting section in documentation
- Migration guide for version upgrades
- Code coverage reporting
- Mockery integration for better testing

### Changed
- Updated README with comprehensive documentation
- Improved package structure and organization
- Enhanced error handling in AuthController
- Updated PHPUnit configuration for modern versions
- Modernized composer.json dependencies

### Fixed
- Route naming consistency issues
- Database migration compatibility
- OAuth callback error handling
- Test environment configuration
- Service provider registration

### Security
- Updated dependencies to latest secure versions
- Improved token handling and storage

## [1.0.0] - 2023-09-01

### Added
- Initial release
- Basic Users.au OAuth integration
- Laravel service provider
- Database migrations for user authentication
- Basic route definitions

### Features
- OAuth 2.0 authentication flow
- Automatic user creation and updates
- Token management (access and refresh tokens)
- Configurable redirect URLs
- Middleware support
