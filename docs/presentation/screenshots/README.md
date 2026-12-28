# Jury Screenshots

Taken on 28 December 2026 from the running panel with the data from `seed.php`, at
1920×1080 with pixel ratio 2, light theme. Every file is 3840×2160 and fits a 16:9
slide, except `05-security-console-tall.png` (3840×2846), which is for full-page use.

| File | What it shows and what it proves |
| --- | --- |
| [01-login.png](01-login.png) | The empty sign-in page, which shows that the panel is only reached with an account. |
| [02-teacher-dashboard.png](02-teacher-dashboard.png) | The teacher's totals (20 sessions, 71% attendance) and ten latest sessions, which shows that every session is stored and summarised per teacher. |
| [03-reports-class-students.png](03-reports-class-students.png) | The class report with twelve students between 36% and 100%, which shows that attendance is calculated per student from the stored records. |
| [04-security-teacher-denied.png](04-security-teacher-denied.png) | A signed-in teacher opening the admin address and reading "Bu sayfayı görüntüleme yetkiniz yok", which shows that knowing the address is not enough without the admin role. |
| [05-security-console-top.png](05-security-console-top.png) | The admin's security console with events by severity and the 14-day chart, which shows that suspicious and refused actions are recorded and can be monitored. The events table continues below the frame. |
| [05-security-console-tall.png](05-security-console-tall.png) | The same page in a taller frame with the five latest events, which shows that each event is stored with its time, severity, user, address and cause. |
| [06-risk-signals.png](06-risk-signals.png) | Risk assessments with the points of each signal, including a blocked attempt (60 + 40 + 15, capped at 100), which shows that every risk decision can be explained. |
| [07-audit-trail.png](07-audit-trail.png) | Manual changes with teacher, student, old value, new value, reason and time, which shows that a manual correction leaves a trace. |
| [08-live-session.png](08-live-session.png) | A running session with the QR, 23 seconds left on its countdown, and students marked VAR, GEÇ, YOK and BEKLİYOR, which shows that the code keeps changing while the list is live. |
| [09-live-session-closed.png](09-live-session-closed.png) | The same session after closing, with KAPATILDI, "Oturum kapalı" and no QR, which shows that no new code is offered and the three waiting students became YOK. |

## Notes

- All people, courses and past events are demo data created by `seed.php`. Its dates
  move with the day it runs, so the live pages show other dates than these frames.
- The QR in 08 cannot be used: a code expires after 30 seconds, and its session
  was closed and then deleted. It contains a session id, a time, a one-time number
  and a signature, never the signing secret.
- The server-side refusal behind 04 (HTTP 403) is covered by
  `SecurityConsoleRoutesTest`; the picture shows only what the teacher sees.
