# OPTS staging publication evidence

Recorded 2026-10-15T09:22:47+08:00.

## Result

Approved UI/document/numbering/QR work and MIS CI/CD preparation are committed and pushed to `JSON-FX/OPTS2026` staging. Source SHA: `029ba0416daf0d5670a304ccb3c1379aac14c236`. Current remote branch matches. Release worktree is clean. Original checkout and independent Connect widget work are preserved.

- `a6dd736`: approved procurement/document workspaces and QR handoffs/labels.
- `2c4e07e`: isolated MIS image delivery and operator configuration.
- `029ba04`: portable Compose validation on clean CI runners.

## CI and artifact

[Successful MIS image run](https://github.com/JSON-FX/OPTS2026/actions/runs/38664599355) — run38664599355, attempt1, push staging at the exact source SHA.

All three supported PHP versions8.2/8.3/8.4 passed813 tests and4,456 assertions. Frontend types/build, peso input, formatter and deployment contract checks passed.37 existing PHPUnit deprecations remain in each supported-version run.

Artifact `mis-image-029ba0416daf0d5670a304ccb3c1379aac14c236`, ID11940726456, size83021713 bytes. GitHub artifact digest `sha256:151b8ac5b4b099f4fb0d1aea803d814fd471ee89883c4171d008ad839cadf790`. Contained archive SHA-256 `9f54de6b89ec919ac533d6edce7524a35dfab79fc69d9c56d8bce9d615d0fd78`. Archive checksum passed. Supplied MIS loader read-only inspection passed every config/layer digest, linux/amd64, source label and exact revision/tag check. Config digest: `sha256:f311697f7808e6c913b1f50af9e762156e6ddbfa9ad3c95da2f64bc070325c7b`.

Local inspection first respected its5GiB disk reserve refusal. The same source inspector then ran successfully in a private temporary MIS user directory with sufficient space. No Docker image load, application deployment, privileged registration or container mutation occurred. Temporary server copies were removed after verification.

## Deployment state

Prepared hosts: `https://staging.opts.lguquezon.local` and future `https://opts.lguquezon.local`.

Loaded/running OPTS image: none. Live OPTS health/SSO/TLS/login: pending; no deployment claimed. Backup/restore: no production operation performed. Production promotion remains manual and requires fresh backup/restore evidence plus explicit approval of the staging-verified release.

User prepares Windows DNS to192.168.32.15. Administrator must install the reviewed private environment files, separate staging SSO client, exact-SAN certificate/proxy route and protected MIS registration. Server SSH is available; sudo requires interactive authentication. [Operator instructions](https://github.com/JSON-FX/OPTS2026/blob/staging/deploy/mis/README.md) contain the concrete paths and commands.

This is local post-publication evidence. It is intentionally outside the clean release worktree so it does not advance the verified source/image SHA.
