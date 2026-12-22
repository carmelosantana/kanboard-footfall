# rrweb 2.4.1 (vendored, unmodified)

Session replay records with `@rrweb/record` and plays back with `@rrweb/replay`. Both are MIT (see `LICENSE`,
taken from the repository at the release commit). The files are the packages' own UMD builds, byte for byte.

| File | From | sha256 |
| --- | --- | --- |
| `record.min.js` | `@rrweb/record@2.4.1` `umd/record.min.js` | `22261d8bd1ba2e8b049586af912434a29f671951b091d9b449523f8d53e88385` |
| `replay.min.js` | `@rrweb/replay@2.4.1` `umd/replay.min.js` | `68c084152fc75cb1e0e283fcb3d59bbb86903be392098417ab05af8506730175` |
| `replay.min.css` | `@rrweb/replay@2.4.1` `dist/style.min.css` | `334d222824ebab92111f7db3231829847443a86ae26326cf4f68d5c5fdee40f9` |
| `LICENSE` | `rrweb-io/rrweb@81c9ff1aa2f8f1eed6aefcf8a11ddd11770f9c68` `LICENSE` | `e49e62397b603438476e0d6b5ca3b6e6d4f23a80594e596aff29ac04fa3e1b1c` |

Reviewed 2026-12-21:

- Tarball integrity matches the registry: record
  `sha512-Iq4sIzyXrU1FtRVBngtqQFXkJ7q6Wgmtl9jyB42Q19UtlYIMtmt9758neQNmqk5PvpavEVA83eAzXP16bfyISA==`, replay
  `sha512-yutRQ/TLhn35ogJ9fTzXXD2oW1Dp/IqbiBC5rROAybpsNALAGiRZuTecyX/Ll59fegI1GIWixW3gQAGKyjjCOg==`.
- npm provenance (SLSA v1) for both: built by `rrweb-io/rrweb` `.github/workflows/release.yml` on `main` at
  `81c9ff1aa2f8f1eed6aefcf8a11ddd11770f9c68`. Maintainers juice10 and yanzhen, as for earlier releases.
- No install scripts. OSV lists no advisory for `rrweb`, `@rrweb/record` or `@rrweb/replay`; GHSA-hvpf-8px2-f567
  (rrweb-snapshot XSS when rebuilding untrusted snapshots) is fixed from 2.0.0.
- The bundles contain no `eval`, `new Function`, `fetch`, `XMLHttpRequest`, `sendBeacon`, `WebSocket`, cookie or
  storage access. `postMessage` and the blob worker serve cross-origin iframe and canvas recording, which Footfall
  leaves off.

Footfall still treats recordings as untrusted: the player runs in a sandboxed frame with no same-origin access and a
CSP that allows only these scripts.

To update, repeat the checks above for the new version, copy the same four files and update this table.
