# OPTS widget removal review

Code review passed after one packaging fix. No unresolved findings.

## Scope

Reviewed the application changes against `a7fe00f`. The scope includes 11 modified files, one new certificate configuration file and 12 deleted files. It adds 20 lines and removes 1,507. These counts treat the certificate file move as a deletion and addition. They exclude workflow documents and local private settings.

## Resolved finding

**Medium severity** in `.dockerignore` and `Dockerfile` lines 59–66. Docker merges copied directories. A previous host build could leave a retired JavaScript asset in the final image even after the current assets were copied. A two-stage build reproduced the leftover file. Excluding `public/build` removed the stale file while retaining the current asset and public entry point. The full image check also passed.

## Checks

- The browser entry point and Inertia middleware no longer reference the loader, identity or badge. Both former POST routes are absent from the cached route table.
- Removing the three revocation calls leaves the existing authorization, session expiry, invalidation and logout behavior intact. The removed retry header method served only the widget controller. SSO failures still set a bounded retry delay.
- Laravel Echo still uses the existing CSRF token. Notification data and the bell remain available. The local PHP certificate settings still verify the SSO host.
- The migration and historical records remain intact. The source scan found no active widget integration. The [implementation report](../reports/remove-connect-widget-report.md) records tests and browser results.
