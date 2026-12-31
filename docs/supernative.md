# My apps in Jump

Use My apps on the launcher to link a verified SuperNative owner or administrator account. Choose Sign in with SuperNative, finish the browser login on app.supernative.app, confirm the team and return to Jump. The flow uses a one-time callback and a proof key. Jump stores the temporary verifier and the resulting 90-day Sanctum token through NativePHP SecureStorage. Only the browser handles passwords and two-factor authentication. Sign out in My apps or revoke access from the browser. Guest QR scanning and development server discovery still work without an account.

Dictate uses the operating system speech service. The transcript is editable and requires review before work begins. Type instead when dictation is unavailable. The design preview, saved versions and the mobile builder use the same project UUID. The guest live QR flow remains separate for changes to real data.

## Phone details

When Jump scans a project's QR code, it tells SuperNative what kind of phone it is: the platform, OS version, model, whether it's a simulator and the Jump version. The project shows it as, for example, "Pixel 9, Android 16". `App\Support\PhoneDetails` picks these fields. It never sends the phone's name, because that can include the owner's. A detail that can't be read is left out, and the preview starts either way.

iPhones report a hardware code such as `iPhone18,1`, which the builder turns into a name. New iPhones therefore don't need a Jump update.

## Builds

Leave `JUMP_PUSH=false` until push credentials are available. The Firebase package is installed but intentionally unregistered in these builds. This allows both platform builds to run without Firebase files. The native plugin manifest includes speech permissions and the local bridge excludes companion secrets, notification calls and dictation from LAN sessions.

For a future push-enabled build, provide Jump's own `GoogleService-Info.plist` and `google-services.json` at the app root from private build storage. Match each bundle ID and setup APNs with Firebase. Enable `JUMP_PUSH` for the native build and runtime, then run a clean native build. The builder must also be configured for push. Do not include a service account or a private signing key in a mobile bundle.

Use `vendor/bin/pest` to check the simulated account, version, and notification flows. Validate dictation on a physical iPhone and Android device. Test a cold and warm launch to `jump://companion/<project-uuid>` and confirm access is denied after revocation.
