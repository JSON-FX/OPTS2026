# Remove the LGU Connect widget from OPTS

## Scope

Employees should be able to use OPTS without loading Connect or sharing their identity with a chat frame. Remove the integration from both sides of the Laravel 12 and React 18 application. This is a small removal with no new dependencies.

The request covers the whole integration in OPTS. No product questions remain. Keep single sign-on (SSO), office checks, procurement notifications, Planning and the independent Connect service unchanged. Keep migration history and existing revocation records under the same rule used in [retire-legacy-imports.md](retire-legacy-imports.md). Do not change central grants, remote environments or historical release evidence.

## References

- `resources/js/app.tsx:5,24` starts the loader. `resources/js/bootstrap.ts` independently starts Laravel Echo, which uses the page's CSRF token.
- `app/Http/Middleware/HandleInertiaRequests.php:37–42` shares the widget configuration. Preserve the adjacent user, year, receipt and notification data.
- `routes/web.php:177` includes both pilot routes. `app/Http/Controllers/Auth/SSOController.php:80,112` and `app/Http/Middleware/EnsureSsoEligibility.php:61` revoke widget bindings.
- `compose.yaml:38–45` mounts public certificate trust for local SSO as well. Keep that trust under a neutral file name.
- `tests/Feature/NavigationTest.php:147–159` checks retired endpoints. `docs/sso-directory-access.md` specifies login and denial behavior.

## Tasks and acceptance

1. Add a focused navigation regression for an authenticated dashboard without widget configuration, intact notifications, absent public script and both removed POST routes. Confirm the old checkout fails the new check with `php artisan test --filter=test_connect_widget_is_removed`.
2. Remove the startup hook, loader, host, controller, route registration, config, session hooks and widget-only tests. Retire the controller-only retry header helper and use a current request path in the authorization test. Keep SSO retry handling and Echo. Run `php artisan test --filter='NavigationTest|SSOAuthenticationTest|SsoOnlyAuthorizationTest|SSOServiceTest|BroadcastNotificationTest'` and `npm run build`.
3. Remove widget settings, host mapping, rollout instructions and deployment examples. Rename the shared certificate mount. Check `docker compose config --quiet` and scan active source and built assets for the old integration. Preserve private rollback material outside the project.
4. Run `composer test` on in-memory SQLite, `vendor/bin/pint --test` on changed PHP files, `npm run build`, `php artisan route:list --json` and `git diff --check`. Compare with the baseline of 939 tests, four skips and 37 PHPUnit deprecations. Review the diff.
5. Rebuild the local OPTS image. Update only its local acceptance configuration and the OPTS environment files. Check the existing database, storage, certificate trust and cached routes after restart. Use ego lite to verify the running app and that the former script and endpoints return 404. Cover the authenticated view with an isolated fixture if a live login is unavailable.

## Risks

Stale built assets or cached routes can keep the widget active. Verify the packaged files as well as the source. Preserve session encryption and the local SSO certificate mount. Do not reset the database, clear employee sessions or alter other applications.

## Amendment

2026-12-27. Review reproduced an old asset surviving Docker's directory copy when the host already had a frontend build. Exclude `public/build` from the build context and compare a build containing a stale test file with the running image.
