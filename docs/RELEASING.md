# Releasing Zirpi

The steps I go through for every version, so that none of them depends on my
memory. A version goes out when something is finished, not on a date.
Security fixes go first, on their own.

## Before the tag

- [ ] `main` is green in CI.
- [ ] The version is the same in `zirpi/appinfo/info.xml` and
      `zirpi/package.json`. The packaging script stops if they differ.
- [ ] `zirpi/CHANGELOG.md` has a part for the version with today's date. It
      is written for the people who use the app: what is new, what changed,
      and anything that was removed or behaves differently said outright.
- [ ] `npm audit` in `zirpi/` reports nothing.
- [ ] The checks from [CONTRIBUTING.md](../CONTRIBUTING.md) pass locally,
      and `py -3.11 scripts/l10n.py check` lists no missing translation.
- [ ] After a change to the page or the stylesheet: `tests/layout/check.py`
      has run, and the screenshots in `docs/screenshots/` still show what the
      app looks like.
- [ ] The archive is built: `bash scripts/package_appstore.sh` writes
      `dist/zirpi-<version>.tar.gz`. The build is reproducible, CI builds it
      twice and compares.
- [ ] The archive is installed the way an administrator would do it, on a
      Nextcloud that has never seen the development tree (on my station:
      `scripts/station/install-tarball-station.sh`). Then by hand: open an
      invoice from Files, print it, copy the payment data, export a CSV.

## The release

1. Tag the commit the archive was built from as `v<version>` and push `main`
   and the tag.
2. Create the GitHub release for the tag and attach the archive. The text
   starts with one sentence in plain words that says what users get, then the
   highlights, then how to install.
3. Sign the archive with the app's certificate and add the version in the
   [Nextcloud App Store](https://apps.nextcloud.com/developer/apps/releases/new),
   with the download address of the archive on GitHub and the signature:

   ```sh
   openssl dgst -sha512 -sign ~/.nextcloud/certificates/zirpi.key dist/zirpi-<version>.tar.gz | openssl base64 -A
   ```

   The key never leaves my machine and is not part of this repository.

## After the release

- [ ] Zirpi installs from the App Store into a fresh Nextcloud, and the store
      page shows the new version and its changelog.
- [ ] Issues the version fixes are closed with a line that names the version.

## A version is never changed

Tags `v*` are protected and releases are immutable. If a version turns out to
be broken, the fix is a new version. The broken one stays in the changelog,
marked `[YANKED]`, with a line that says why.
