# Care Hospital Admin — Android app

A small Android app that opens the admin panel (`https://carehospitalkelaniya.com/admin/`) full screen, so the main
admin and staff can use it like an app. It is a WebView on the hospital's own site: everyone signs in with their
normal admin username and password, and sees what their role allows.

- Pages of `carehospitalkelaniya.com` stay in the app; other links (phone, WhatsApp, maps, YouTube) open in the
  phone's own apps.
- Photo and PDF uploads, downloads (CSV, PDFs: saved to Downloads) and printing (A5 invoices and doctor slips, A4 lab reports) work.
- HTTPS only; nothing is included in phone backups. Stays signed in until the admin session ends (2 hours idle).
- No extra libraries: plain Android (Java), minimum Android 7.0, target Android 16.

## Build

Needs JDK 17+ and the Android SDK (platform 36, build-tools 36).

```
echo "sdk.dir=/path/to/android-sdk" > local.properties
./gradlew assembleRelease
```

The APK is `app/build/outputs/apk/release/app-release.apk`.

**Signing.** A release build is signed only when `keystore.properties` exists next to `settings.gradle`:

```
storeFile=/path/to/care-hospital-admin.jks
storePassword=…
keyAlias=carehospitaladmin
keyPassword=…
```

Keep the keystore and its passwords safe and out of Git (`.gitignore` already excludes them). **Every update must be
signed with the same keystore**, otherwise Android refuses to install it over the old app.

**Updating.** Raise `versionCode` (and `versionName`) in `app/build.gradle` before each new release. The site address
is `ADMIN_URL` / `SITE_HOST` in the same file.
