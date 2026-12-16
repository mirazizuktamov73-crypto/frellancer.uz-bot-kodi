# NUQTA Android app

This is an Android WebView client for the NUQTA site. It keeps navigation on the NUQTA HTTPS host inside the app, opens other sites in the phone browser, and never accepts invalid TLS certificates. If the site asks for its server login, the app displays the login prompt without saving the password.

## APK

Pushing a change under `android-app/` or `.github/workflows/android-apk.yml` builds an installable debug APK with GitHub Actions. Open the **Build NUQTA Android APK** run in the repository's Actions tab and download the `nuqta-android-apk` artifact. The APK is debug-signed for installation and testing; a separate private release key is needed for Play Store publication.

To build locally with Android SDK 35 and Java 17:

```sh
gradle --no-daemon -p android-app assembleDebug
```
