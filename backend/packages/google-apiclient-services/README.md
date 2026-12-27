# The Google Drive part of google/apiclient-services

The panel can store backups in Google Drive. The package for it, `google/apiclient-services`, brings the
classes of every Google API: a 50 MB download and 36,000 files on each server, for the one API the panel
uses. So the Drive part comes with the panel's code, and composer installs it from this folder.

The files in `src/`, `autoload.php` and `LICENSE` are those of v0.459.0, unchanged (Google LLC,
Apache-2.0). `composer.json` and this file are the panel's.

To take a newer version, from `backend/`:

```bash
V=v0.459.0   # the new version
git clone --depth 1 --branch "$V" https://github.com/googleapis/google-api-php-client-services /tmp/google
rm -rf packages/google-apiclient-services/src && mkdir packages/google-apiclient-services/src
cp -r /tmp/google/src/Drive /tmp/google/src/Drive.php packages/google-apiclient-services/src/
cp /tmp/google/autoload.php /tmp/google/LICENSE packages/google-apiclient-services/
# Then the new number as "version" in packages/google-apiclient-services/composer.json, here and in NOTICE.
vendor/bin/pest tests/Feature/GoogleDrivePackageTest.php   # names the new checksum for "files-sha256" there:
                                                           # servers take new files only when composer.json changes
composer update google/apiclient-services
```
