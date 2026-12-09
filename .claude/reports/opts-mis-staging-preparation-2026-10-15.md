# OPTS staging deployment and production readiness

Updated 15 October 2026, 10:20 AM Manila time.

## Delivered staging release

- URL: https://staging.opts.lguquezon.local
- Source: `029ba0416daf0d5670a304ccb3c1379aac14c236`.
- Successful CI: https://github.com/JSON-FX/OPTS2026/actions/runs/38664599355, attempt 1, artifact `11940726456`.
- Release: `029ba0416daf0d5670a304ccb3c1379aac14c236-38664599355-1-11940726456`.
- Archive SHA256: `9f54de6b89ec919ac533d6edce7524a35dfab79fc69d9c56d8bce9d615d0fd78`.
- Verified Docker runtime image: `sha256:e02364ff4a5ef5355e9e6330889b386dbfa46fed7510515528c4c8a5c9fc523b`.
- Image configuration digest: `sha256:f311697f7808e6c913b1f50af9e762156e6ddbfa9ad3c95da2f64bc070325c7b`.

The MIS helper verified CI provenance, archive/config/layers, loaded image and running image identity. It completed staging deployment at 02:09 UTC. Public HTTPS `/up` returns 200; unauthenticated JSON dashboard access returns 401. The application deployment check passes database, exact URLs, secure sessions and authenticated SSO office-directory checks. The existing timer subsequently reports `opts: unchanged` in a successful service run.

Browser shows the OPTS landing/login page and redirects normally to the staging portal for `OPTS 2027 Staging` with the exact callback. Employee sign-in, authenticated workspace acceptance, logout and business action acceptance remain pending. The open browser tab is handed to the user for normal SSO sign-in. A technical `staging-verified.json` exists from the helper's health/smoke checks; it does not certify the pending browser acceptance.

## User correction: EDTS is now OPTS

The user confirmed that EDTS is the former identity of this application. The existing renamed staging SSO client was therefore retained. No new staging application or client secret was created. Existing app grants and office rules remain authoritative.

Only the two staging OPTS host blocks were switched to the new OPTS upstream, following a fresh proxy backup, syntax check and graceful reload. Other server blocks were preserved. The superseded `mis-staging-edts-app-1` container was stopped after the new release became healthy. Its container, database and mounted files remain available; no legacy data was imported, deleted or overwritten.

## Production preparation

- `opts.lguquezon.local` now resolves normally to `192.168.32.15` on both workstation and MIS. This supersedes earlier failed DNS checks.
- The user-supplied production client validates the exact callback `https://opts.lguquezon.local/auth/sso/callback` and authenticated office-directory access. Credentials were entered through terminal input and saved only in private runtime configuration. They are absent from commands, source, CI and this report.
- Root-owned runtime directories are mode 700; secret files are mode 600. Staging and production have distinct APP_KEY, database credentials, SSO clients and Reverb credentials. Actual Compose configuration passed isolation checks without printing values.
- The separate production MySQL container is healthy on an internal network with no published ports. It is an empty first-install database; no production application migrations or app startup have occurred.
- The production proxy candidate reuses the valid office wildcard certificate. Production application routing is not activated. The final check observed a concurrent replacement of the production SSO portal/web/backend containers. This task issued no production SSO deployment commands. The new production SSO services are healthy. Authenticated office and position checks passed after their replacement. The original production-unchanged statement no longer describes the full session.

## Fresh backup and restore evidence

Backup: 10:16:43 AM Manila. Disposable restore verified: 10:17:35 AM Manila.

- Private server archive: `/root/opts-onboarding/production-backup-20261015T021643Z.tar.gz`.
- Private off-server copy: `/Users/jsonse/.local/share/mis-deployment-backups/opts/20261015T021643Z/production-backup-20261015T021643Z.tar.gz`.
- Archive SHA256: `6a7c236ff6ae5660131ff047e85509bd771b49f85a9999330de2fde60efd8d18`.
- Scope: empty production database, new production runtime/database secrets, Compose/CA settings, image pointer, proxy preparation and exact staging release provenance. No production app/files exist yet.
- Database SQL restored into a disposable, network-isolated MySQL container and re-dumped identically. Every archived configuration file checksum passed both server archive recovery and private off-server extraction.
- Disposable restore resources and the temporary transit archive were removed. Original backups remain private. This establishes recovery of the initial empty database/configuration, not recovery of future business records.

## Activation boundary and rollback

Complete staging browser acceptance first. Then obtain explicit approval for the exact release/image above before creating a private production approval record and promoting the retained image. The approval must reference backup/restore evidence less than six hours old; refresh it if needed. No production approval record has been created.

This first installation has no prior OPTS production image. On initial failure, preserve data and failure evidence, stop only the new app service and restore only the new proxy change. Image rollback does not reverse migrations. Physical scanner acceptance remains separate from software scan matching checks.

Server evidence: `/root/opts-onboarding/activation-readiness.json`, `sso-readiness.json`, `production-sso-readiness.json`, `production-backup-receipt.json`, `production-backup.log`; helper provenance under `/var/lib/mis-deployment/opts`.
