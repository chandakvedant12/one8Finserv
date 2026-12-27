# Curative Care (online)

`index.html` is the clinic app (the v13 build) with changes made for the online version. Before replacing it
with a newer build, port those changes: a plain build would bring back the sample patients and stop saving to
the server.

- `cloud.js`: sign-in screens, sync between devices, merging, attached files.
- `api.php`: owner sign-in and data storage. Data is kept outside the web root when the host allows it.
- `get/`: download page with the Android app (`CurativeCare.apk`) and Mac app (`CurativeCare.dmg`). Their
  sources and the build that tests them are on the `curative-care-apps` branch, not here.
- `setup-approval.json`: lets the holder of one setup code create (or reset) the owner login, until it expires.

No patient data, password or secret code belongs in this repository.
