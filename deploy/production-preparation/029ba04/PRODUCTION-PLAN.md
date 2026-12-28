# OPTS production preparation

Prepared 15 October 2026, 09:47 PST for `https://opts.lguquezon.local`.

## Release candidate

Use source `029ba0416daf0d5670a304ccb3c1379aac14c236` and the existing CI image `mis-opts:029ba0416daf0d5670a304ccb3c1379aac14c236`. [CI run38664599355](https://github.com/JSON-FX/OPTS2026/actions/runs/38664599355) passed813 tests and4,456 assertions on PHP8.2/8.3/8.4, frontend build and deployment checks. Artifact11940726456 is unexpired at this preflight. Its archive and image config/layers were previously verified with the MIS inspector. `candidate-release.json` records the exact IDs/digests. Never rebuild this candidate for production.

This is preparation, not deployment approval. `staging_verified` and `activation_approved` are false. The Docker runtime image ID remains unknown until the helper loads it; the configuration digest is not a substitute for that ID. No approval record has been generated.

## Current prerequisites

| Item | Current result | Required action |
| --- | --- | --- |
| Production DNS | No A record returned by192.168.32.6 | Add `opts.lguquezon.local` A record to192.168.32.15; verify normal client resolution. |
| Staging DNS |192.168.32.15 | Staging still needs application installation and acceptance. |
| Certificate | Existing wildcard matches opts.lguquezon.local; expires2 October2028 | Reuse its current proxy-mounted full chain/key. No CA private key is copied. |
| Server administration | SSH works; sudo needs interactive authentication | MIS administrator installs the reviewed files in protected paths. |
| OPTS runtime | No staging or production OPTS container | Complete staging first. No live readiness or login acceptance is claimed. |
| Production SSO client | Not provisioned by this preparation | Create a separate confidential production client and selected grants. |
| Backup/restore and release approval | Not performed | Required immediately before production promotion under the MIS operations guide. |

## Installable configuration

The files are copied from the pinned release. The only configuration adaptation is the production Nginx certificate filenames: they reference the existing valid wildcard instead of requiring a duplicate certificate. `SOURCE-SYNC.md` and `SHA256SUMS` record the boundary.

A privileged operator prepares root-owned `/srv/mis-deployment/opts/production` with mode700, then installs:

| Bundle file | Operator destination | Mode |
| --- | --- | --- |
| production.compose.yml | /srv/mis-deployment/opts/production/compose.yml |644 |
| trusted-ca.ini | /srv/mis-deployment/opts/production/trusted-ca.ini |644 |
| smoke.sh | /srv/mis-deployment/opts/smoke.sh |755 |
| opts.json | /etc/mis-deployment/apps/opts.json |600 |
| production.env.example | Private production/runtime.env, filled by operator |600 |
| database.env.example | Private production/database.env, filled by operator |600 |
| image.env.example | production/image.env, selected by MIS helper |600 |

The app and database environment files receive separate production credentials. Generate independent APP_KEY, MySQL and Reverb secrets. Keep them out of Git, chat, shell arguments and CI. The database user password must match the app DB_PASSWORD. The image pointer contains only APP_IMAGE and never credentials. Empty example placeholders are not deployable values.

Use the exact confidential SSO callback `https://opts.lguquezon.local/auth/sso/callback`. Production browser portal is `https://sso.lguquezon.local`; API base for OPTS is `https://api.sso.lguquezon.local` because OPTS appends `/api/v1`. SSO supplies employee UUIDs, roles and offices. Do not copy local/staging users, grants, offices or procurement records into production.

The Compose project is `mis-production-opts`. It owns separate MySQL/storage volumes and a private internal data network. Only web joins the existing ingress network. No app/database host ports or Docker socket are exposed. Secure host-only encrypted database sessions, log mail, queue/scheduler/Reverb settings match staging behavior. Initial bootstrap creates application roles only; other reference data is administered normally.

## Promotion sequence

1. Install and accept this exact release in staging. Retain its actual helper `staging-verified.json`, runtime image ID and browser SSO/login/logout evidence. The initial staging candidate has not passed these live gates yet.
2. Review migration compatibility. This delivery adds no new schema beyond the approved baseline. The entrypoint runs existing migrations; the helper migration argv intentionally stays empty. Never run a concurrent migration. No legacy Connect pilot migration is included.
3. Prepare the isolated production database and private configuration with the MIS operator. Capture an initial backup, private configuration/files backup and off-server checksum. Verify restore in a disposable environment. For this first install there is no existing OPTS application image or business database to roll back; record that fact rather than inventing a prior release.
4. Back up the current proxy configuration. Merge only the prepared OPTS production server block. Reuse the currently mounted wildcard certificate and leaf key. Validate with `nginx -t` before any graceful reload. Preserve every existing application route. Do not activate the new proxy route during this preparation.
5. Present the exact staging-verified candidate, migration implications, fresh backup/restore results and rollback procedure to the owner. Obtain production activation approval. Only then write a private MIS approval JSON with actual runtime image ID and fresh timestamps. A GitHub success result is not a substitute for staging acceptance or approval.
6. The trusted operator promotes the retained image using the existing MIS helper. The candidate release identifier is `029ba0416daf0d5670a304ccb3c1379aac14c236-38664599355-1-11940726456`; confirm it against the actual retained staging release before use. The command is:

   ```sh
   python3 /opt/mis-deployment/deploy.py promote \
     --config /etc/mis-deployment/apps/opts.json \
     --release 029ba0416daf0d5670a304ccb3c1379aac14c236-38664599355-1-11940726456 \
     --approval /private/path/to/the-actual-approved-release.json
   ```

7. Verify source/run/artifact/runtime image identity, trusted HTTPS `/up`, protected-route rejection and `opts:deployment-check --environment=production`. Complete normal SSO login/logout and office/role acceptance through Browser. Keep production verification read-only; do not insert synthetic procurement records. Record pending physical scanner acceptance separately.

The staging timer never promotes production. Main/staging release triggers are unchanged by this package.

## Rollback

For first installation failure, preserve database/storage volumes and failed evidence. Stop only the new OPTS web service and restore only the newly changed proxy configuration after validation. No previous OPTS image exists to restore. Diagnose before an operator retry; never loop retries or prune shared Docker resources. After a successful recorded production release, MIS can restore the prior immutable image. Image rollback never reverses migrations; a data restore needs its reviewed recovery plan and specific authorization.

## Approval boundary

The supplied mis-deploy-app operations guide requires a staging-verified release, fresh backup/restore evidence and explicit approval of the concrete production image. Those gates are still pending. This package contains no live secrets, production approval or production changes.
