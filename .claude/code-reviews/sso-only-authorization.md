# Review: SSO-only authorization

Scope: task delta against the saved pre-task patch and hashes, excluding prior
uncommitted UI/document/Connect work. No release or central configuration change.

Security review passed. No verified privilege widening or stale local-role
fallback was found in the implementation.

- Current successful SSO authorization is required before capability checks.
- Request reuse is scoped to exact API, client credentials and bearer.
- Saved metadata and historical assignments cannot grant access.
- Transient authority is cleared on request entry/exit; reloaded and serialized
  User models have no trusted employee role.
- Office/workflow/document-state rules and CSRF remain intact.
- Callback state is bounded/consumed; return URLs stay local; expiry is bounded.
- Retry UI withholds protected state and never automatically replays a mutation.
- Connect service access remains signed/stateless and checks current SSO state.

The suspected raw-model serialization issue was disproved with a runnable PHP
check. Eloquent's parent serialization excludes the subclass's private role;
a regression test preserves this behavior. No extra serialization override was
needed.

Full tests: 874 passed / 5,448 assertions. Types/build, frontend tests, scoped
formatting and whitespace passed. Full formatting retains one unrelated baseline
issue in ProfileController. Real Browser/Computer login as the existing
`mvp.admin` account, Procurement/PR/PO/Voucher submissions, saved detail pages
and local logout all passed against the changed source. A direct protected
route redirected to login after logout. Current real-office denial is verified.

Read-only inspection confirmed one procurement, three linked transactions and
zero local role assignments in the isolated database. All 65 traced upstream
responses returned 200, with no 429. The temporary route/server were stopped
and credential/session/database copies removed. No release was performed.

Acceptance limitation: the disposable database had no configured workflows.
Receipt, endorsement and completion across offices were not exercised in the
real browser; existing automated workflow/scope/state coverage passed. Shared
role changes and upstream failures were exercised in middleware fixtures
without changing any real grant or account.
