# Production preparation checks

- Source candidate029ba0416daf0d5670a304ccb3c1379aac14c236 remains current on origin/staging; release checkout is clean.
- GitHub run38664599355 is successful. Image artifact11940726456 is unexpired. Prior MIS archive/config/layer verification is recorded in candidate-release.json.
- Compose isolation/parity contract passes. MIS registration validation and shell syntax pass. No application source or image was changed for this production preparation.
- Existing server wildcard certificate matches opts.lguquezon.local, valid30 June2026 through2 October2028. Public certificate names were inspected; no private key or CA key was copied into the package.
- Adapted production proxy snippet passed nginx -t in an ephemeral network-disabled container using the existing certificate/leaf key through read-only mounts. The running proxy configuration was not changed or reloaded.
- Windows DNS returns no production A record; staging DNS resolves192.168.32.15. Ordinary production HTTPS/login acceptance cannot run until DNS and installation are ready.
- SSH is available; sudo requires interactive authentication. Protected runtime/registration paths were not installed or accessed through a privilege workaround.
- No OPTS staging/production container exists. Live staging acceptance, production SSO client/grants, fresh backup/restore evidence and approval remain pending.
- No business records, production resources or SSO implementation were changed. Temporary server preflight files were removed after validation.

This is a prepared release package, not an activation approval or live deployment record.
