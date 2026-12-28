# QRIVO — Demo Troubleshooting

Background and fixes for the demo laptop. The checklist for the day itself is
[DEMO_DAY.md](DEMO_DAY.md); open this only when something there is not green.

---

## If something is down

| Symptom | Do this |
| --- | --- |
| **MySQL DOWN after "a reboot"** | Almost certainly **Windows Fast Startup**: with it on, *Shut down* + power on is a hibernate/resume, not a boot, so automatic services never start and come back in whatever state they were in. Fix it once (see below), or use **Restart**, which always does a real boot. Right now: `Start-Service QRIVOMySQL` in an **admin** PowerShell. Do **not** also open Laragon — two MySQL instances cannot share one data directory. |
| **MySQL will not start** — "the service did not respond" | A **loose** `mysqld.exe` (from Laragon, or from an old manual start) is holding the data directory; MySQL will not open it twice. In an **admin** shell: `Stop-Process -Name mysqld -Force`, then `Start-Service QRIVOMySQL`. Check first with `Get-Service QRIVOMySQL` — if it already says `Running`, the loose process is not the problem. |
| **API or Teacher panel DOWN** | `Restart-Service QRIVOApache` (admin). Log: `deploy\windows\logs\apache-error.log`. |
| **Hotspot UNKNOWN** | The hotspot is off. Win+A → Mobile hotspot → on. |
| **Firewall red** | Run `deploy\windows\install-autostart.ps1` as Administrator. |
| Panel says **OUTSIDE_SCHEDULED_TIME** | The seed was not run today. Run the command in [DEMO_DAY.md](DEMO_DAY.md). |
| Panel says **"Sunucuya ulaşılamadı"** | You are on `:8080`. Use `http://127.0.0.1:8000/panel/`. |
| Phone cannot reach the server | Confirm it is on the hotspot, not mobile data. Test `http://192.168.137.1:8000/api/v1/health` in the phone's browser. |
| **API is slow on the very first request after boot** (~3.5 s) | Normal and self-correcting: PHP's opcache is cold and it is MySQL's first connection. Measured 2026-09-09 on a real boot — first request 3542 ms, then 84–149 ms. If you want the jury's first click to be fast, load `http://127.0.0.1:8000/api/v1/health` once yourself while you are setting up. |
| Phone says **"Your session expired"** | Normal after a long idle. Sign in again. |
| Scanner says **camera unavailable** | The Details line underneath names the cause. Reinstall from the APK URL above. |
| Everything is broken | The panel alone still shows the whole flow: start a session, mark a student manually, close it. |

---

### Why "it did not start at boot" is usually not a service fault

Measured on 2026-09-09, after a shutdown-and-power-on that looked like a reboot:
`QRIVOMySQL` was Stopped and the API served 503, yet **MySQL's error log showed
no failed start — no start attempt at all**, and there were no `7000`/`7023`/`7024`
service-control events. `LastBootUpTime` had not moved and Apache's processes
still held PIDs from two days earlier.

The service did not fail. It was never asked to start, because there was no
boot. Fast Startup hibernates session 0 — services included — and resumes it.
Apache looked fine only because it had been running before; MySQL had not.

`install-autostart.ps1` now turns Fast Startup off. To do it by hand, in an
**Administrator** PowerShell:

```powershell
reg add "HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power" /v HiberbootEnabled /t REG_DWORD /d 0 /f
```

Apache is also configured to **depend on** `QRIVOMySQL`, so Windows starts the
database first and Apache waits for it, instead of answering 503 while MySQL is
still coming up.

**Verified on a real boot, 2026-09-09 12:04.** `LastBootUpTime` advanced, both
services came up `Auto`/`Running` under `LocalSystem` with fresh PIDs (MySQL
6172, Apache 10480 — the previous Apache had held PID 5708 for two days), and
the API answered with nothing typed. `sc qc QRIVOApache` lists `Tcpip`, `Afd`
and `QRIVOMySQL`.

---

## Firewall: tighten before demo day

The inbound firewall rules on this laptop are currently
`QRIVO API 8000 (private)` and `QRIVO API 8080 (private)`, and they allow **any**
local address. That means ports 8000 and 8080 accept inbound connections on
every interface, including whatever campus Wi-Fi you join on the day — not only
the hotspot.

It works, and the API still requires a login, but it is broader than
`install-autostart.ps1` intends: that script now creates rules named
`QRIVO API <port> (hotspot)` bound to `192.168.137.1` only. Those tighter rules
were never installed because the installer has not been re-run since it changed.

To close the gap, in an **Administrator** PowerShell:

```powershell
powershell -ExecutionPolicy Bypass -File .\deploy\windows\install-autostart.ps1
Get-NetFirewallRule -DisplayName 'QRIVO API * (private)' | Remove-NetFirewallRule
```

Do this **before** demo day, not on it, and re-run `check-qrivo.ps1` afterwards
with the hotspot on to confirm the phone can still reach the API.

---

## The internet path (optional, and now removed)

Not needed for the demo, and **gone**: the `QRIVO-Tunnel` scheduled task has been
deleted. It re-ran every five minutes and each run flashed a console window over
whatever was on screen, which is intolerable during a presentation.

`install-autostart.ps1` no longer creates it either — it now *deletes* it if an
older run left one behind — so re-running the installer cannot bring the popping
window back.

To get remote access again, it is opt-in in two places and neither is automatic:

```powershell
powershell -ExecutionPolicy Bypass -File .\deploy\windows\install-tunnel-task.ps1
```

That re-registers the task (no administrator rights needed). For a single tunnel
without any scheduled task at all:

```powershell
.\start-qrivo.ps1 -Tunnel
```

Remove the task again with:

```powershell
schtasks /delete /tn "QRIVO-Tunnel" /f
```

Cloudflare quick tunnels proved unreliable: measured 2026-09-08, roughly one in
three never becomes reachable, and one that had served traffic for an hour was
withdrawn mid-session. That is why the hotspot is the primary path and this one
is off by default.

---

## Shutting down

```powershell
cd C:\Projects\QRIVO
.\stop-qrivo.ps1
```

Stopping a **service** needs an Administrator PowerShell, so from a normal shell
this reports what it cannot stop rather than killing the process. That is
deliberate: killing a service's process looks like a crash, and both services are
configured to restart themselves five seconds later, so the kill achieves
nothing except a MySQL crash-recovery on the next start.

You do not need to stop anything for a normal shutdown — just shut the laptop
down. The services come back at the next boot.
