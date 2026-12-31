# Curative Care (online)

`index.html` is the clinic app (the v20 build) with changes made for the online version. Before replacing it
with a newer build, port those changes: a plain build would bring back the sample patients and stop saving to
the server.

- `cloud.js`: sign-in screens, sync between devices, merging, attached files.
- `api.php`: owner sign-in and data storage. Data is kept outside the web root when the host allows it.
- Patient logins: the clinic gives a one-time code from a patient's record. The patient opens `?me`, signs in
  and chooses a PIN. `api.php` sends a patient only their own data (`project`) and checks each change (`apply_op`).
- Reception logins: the owner gives a one-time code in Settings. Reception signs in on the clinic page with their mobile number
  and chooses a password. `api.php` sends them a copy without medical data (`staff_view`) and takes in only the changes reception
  may make (`staff_merge`), so a new field that reception needs must be added to both.
- Claude: `claude.php` is a connector (MCP) that the owner opens in Settings and approves with the owner login. `claude-actions.php`
  holds what Claude may do. It follows the app's own rules for booking and billing, so a change to those must be made in both.
  `.htaccess` gives it its addresses.
- Exercise reminders: `remind.php` is started by the web host every 5 minutes (a cron job) and sends an empty message to the
  phones of patients who turned reminders on; `sw.js` shows it. `cal.php` makes a calendar file instead.
- Pull down to refresh is in `cloud.js`. It also loads a newer version of the app when `index.html` has a newer date on the
  server, so change `index.html` in every update.
- `get/`: download page with the Android app (`CurativeCare.apk`) and Mac app (`CurativeCare.dmg`). Their
  sources and the build that tests them are on the `curative-care-apps` branch, not here.
- `setup-approval.json`: lets the holder of one setup code create (or reset) the owner login, until it expires.

No patient data, password or secret code belongs in this repository.
