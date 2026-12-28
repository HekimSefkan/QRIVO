# QRIVO — Demo Day Checklist

No internet is needed for any of this.

## 1. Run this on the morning of the demo

```powershell
php C:\Projects\QRIVO\backend\scripts\seed.php
```

It opens today's lesson from 08:00 to 18:00, removes every old session and
rebuilds four weeks of history. Safe to run again, but **not while a session you
are showing is open** — it would be deleted.

**Run it on the day itself.** The lesson is only open on the day the seed runs.

- [ ] Output ends with `Seeding complete.`
- [ ] It says `active sessions: 0`
- [ ] `open :` shows **today's date**, `08:00–18:00`

## 2. Connect the phone

- [ ] **Win+A → Mobile hotspot → on**, phone joined to it ("no internet" is normal)
- [ ] `C:\Projects\QRIVO\check-qrivo.ps1` is green for MySQL, API, Teacher panel,
      Hotspot and Firewall (8000 in). Red "Tunnel" lines do not matter.

## 3. Check the screens

Open **http://127.0.0.1:8000/panel/** (not `:8080`) and sign in as the teacher.

- [ ] **Panel:** one lesson today, CENG201, 08:00–18:00, with **YOKLAMA BAŞLAT**
- [ ] **Panel:** 20 oturum, katılım oranı %71, ten recent sessions, all **KAPATILDI**
- [ ] **Raporlar → Sınıf:** 12 students, each with a different rate (%36 to %100)
- [ ] **Security console** (new tab, admin): last 24 hours shows at least DÜŞÜK 2,
      ORTA 4, YÜKSEK 1. These are seeded events from the previous evening.
- [ ] Phone: signed in as the student

## 4. Show

1. **YOKLAMA BAŞLAT**, then scan the QR with the phone. The row turns **VAR / QR** in about 3 seconds.
2. Scan again: refused.
3. Set another student to **GEÇ** and **type a reason**: source becomes **MANUEL**.
   The reason is optional, so an empty one shows as "gerekçe yazılmamış" in step 6.
   This also applies to **Bekleyenleri VAR/YOK yap**.
4. **YOKLAMAYI KAPAT**: everyone still waiting becomes **YOK**.
5. As the teacher, open **http://127.0.0.1:8000/panel/security.html**: "Bu sayfayı görüntüleme yetkiniz yok".
6. Open the same address in a **new tab** and sign in as the admin: the security
   console, with the refused scan from step 2 and the change from step 3. Each tab
   has its own login, so the teacher stays signed in. Reload it to see new events.

Leave 15 minutes between rehearsing step 2 and the real demo, or rehearse it with
`student12`. The risk engine remembers a refused scan for 15 minutes and may hold
that student's next scan for review.

## Logins

| Role | E-mail |
| --- | --- |
| Teacher | `teacher1@qrivo.local` |
| Student (phone) | `student01@qrivo.local` (`student02` … `student12` also work) |
| Admin (security console) | `admin@qrivo.local` |

One password for all of them: the value of `SEED_DEFAULT_PASSWORD` in
`backend/.env`. It is not written here because this repository is public.

**APK for the phone:** `http://192.168.137.1:8080/QRIVO.apk`

Something is red? → [DEMO_TROUBLESHOOTING.md](DEMO_TROUBLESHOOTING.md)
