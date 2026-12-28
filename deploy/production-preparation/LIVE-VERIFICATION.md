# OPTS staging verification and activation handoff

Verified 2026-10-15T01:53:35+00:00.

## Result

Staging acceptance is blocked. Production is not activated. No server configuration, application data, SSO client, deployment registration, or running service was changed during these checks.

- Windows DNS at `192.168.32.6` returns NOERROR with zero A answers for `opts.lguquezon.local`. The MIS normal resolver also returns no production address. Add the A record for `opts` in the `lguquezon.local` zone, pointing to `192.168.32.15`.
- `staging.opts.lguquezon.local` resolves normally to `192.168.32.15`. Trusted HTTPS succeeds. Its exact SAN certificate is valid through 15 October 2027.
- Both `/` and `/up` return HTTP 200 containing the title **EDTS 2027 Staging**. These responses are not OPTS health evidence.
- The active proxy block for `staging.opts.lguquezon.local` explicitly selects `mis-staging-edts-app:8080` and `:6001`. No `mis-staging-opts` or `mis-production-opts` Compose project exists. Do not log into that route as OPTS or modify the EDTS container.
- SSH works, but `sudo -n -l` returns `interactive authentication is required`. The trusted MIS administrator must install the private runtime and registration files. Do not send passwords or SSO client secrets through chat.
- Current Nginx syntax passes. The production wildcard certificate matches `opts.lguquezon.local` and expires 2 October 2028. About 13 GiB is available on the server. The existing staging pull timer is active; this does not establish OPTS registration or delivery.

## Verified candidate

Source: `029ba0416daf0d5670a304ccb3c1379aac14c236`, still current on remote staging. Release checkout is clean.

[CI run 38664599355](https://github.com/JSON-FX/OPTS2026/actions/runs/38664599355) remains successful. Artifact `11940726456` is unexpired until 29 October 2026. The deployment isolation/parity contract, registration check, and all 16 preparation-bundle checksums pass. Prior CI includes 813 tests and 4,456 assertions on each supported PHP version.

Archive SHA256: `9f54de6b89ec919ac533d6edce7524a35dfab79fc69d9c56d8bce9d615d0fd78`.

Candidate ID: `029ba0416daf0d5670a304ccb3c1379aac14c236-38664599355-1-11940726456`.

No Docker runtime image ID or staging-verified record exists yet. Promote the retained image only after actual staging acceptance.

## Administrator actions

1. Verify the accompanying preparation archive checksum, extract it into a private operator directory, and follow `029ba04/README.md` for isolated staging installation. Use the exact pinned image and the existing restricted MIS pull credential. Provision a separate staging SSO client and selected test grants. Capture its secret directly into private runtime configuration.
2. Reuse the already installed exact staging certificate. `STAGING-ROUTE.conf` is the pinned OPTS route with only certificate filenames adapted to existing files. After the OPTS upstream is installed, back up the current proxy and replace only the two existing OPTS server blocks with this route. Do not append duplicate server names. It points to `mis-staging-opts-web`, preserves callback log redaction, and leaves EDTS resources untouched. Validate Nginx and reload gracefully.
3. Stage through the MIS helper. Verify loaded/running image identity, real `/up`, protected access rejection, and `opts:deployment-check --environment=staging`. Run Browser acceptance for SSO login/logout, office/role restrictions, references, QR generation and scan-confirmed handoffs using staging data only.
4. Prepare production using `029ba04/PRODUCTION-PLAN.md`: separate runtime secrets, SSO client, storage and database. Confirm ordinary production DNS, then capture fresh off-server backups and disposable restore evidence. No production data copies or synthetic production records are authorized.
5. Present the exact staging-verified runtime image and backup evidence for activation approval. Only then create the private approval JSON and promote the retained image. The staging timer never promotes production.

First installation has no previous OPTS image to restore. Preserve volumes and failure evidence; stop only the new OPTS web service and restore the new proxy change if installation fails. Diagnose before retrying.

## Package boundary

`opts-production-029ba04.tar.gz` remains unchanged; its SHA256 is `43fb84df1ce4961aaa02d11c225dc6a3b1f9d528cfde0f1605dc75b09930533d`. This handoff and staging route are supplemental operator files, not an application rebuild or activation approval.
