# QRIVO — Web Client (Teacher Panel)

The teacher-facing web dashboard: login, dashboard, **live attendance**, and
reports — plus a read-only security console for admins. Resolves `FINAL_AUDIT` **F-5** (web client never built) and **OQ-006**
(which frontend technology).

---

## 1. Technology (OQ-006 resolved)

| Decision | Value |
|---|---|
| Markup / styling | HTML5 + CSS: QRIVO design system (§3.1) on **Bootstrap 5.3.3** (vendored locally) |
| Scripting | **Vanilla JavaScript** (ES2017), no framework |
| Build step | **None.** The files are served as-is. |
| API access | `fetch` + `Authorization: Bearer <token>` |
| QR rendering | `qrcode-generator` 1.4.4 (MIT), **vendored locally** |
| Served from | `web/` — any static file server |

> `ORIGINAL_SPECIFICATION.md` does not name a frontend technology (its only
> technology list, §5, is for the backend) — which is precisely why OQ-006 was
> raised. Static HTML + Bootstrap was chosen for this phase. Nothing in
> `ARCHITECTURE_FREEZE.md` §2.15 forbids it: the web client must only consume the
> REST API and must never be a security boundary. See `ACCEPTED_DEVIATIONS.md`
> **AD-018**.

**No third-party runtime dependencies.** Bootstrap and the QR library are files
in `web/vendor/`. The QR payload is rendered to SVG **in the browser** and is
never sent to any external service.

---

## 2. Security posture

The client is a presentation layer. It holds no secrets and makes **no**
authorization decisions.

- **Every** decision is the server's. The client renders answers:
  - the *"YOKLAMA BAŞLAT"* button is enabled only when
    `GET /teacher/attendance/eligibility` returns `authorized: true`; the client
    never evaluates schedules, assignments or terms itself.
  - a status change is a `PATCH`; close/cancel are `POST`s. The API enforces
    ownership, state and permissions and the client shows the outcome.
  - `requireSession()` in `auth.js` only checks that a token exists, so the
    browser can redirect to the login page instead of rendering an empty screen.
    It is a **UX guard, not a security control** — every page immediately calls
    the API, which decides what the caller may see.
- **Errors are the API's own words.** `ApiError.message` is always the server's
  message (or a neutral network fallback). The client never infers or displays a
  security reason — a failed login shows exactly `Invalid credentials.`
- **Tokens** live in memory and `sessionStorage` (tab-scoped). On a `401` the
  client attempts **one** single-flight refresh via `/auth/refresh` and retries;
  if that fails the session is cleared and the user returns to login.
- **XSS**: the API deliberately stores user text verbatim (it is data, not
  markup — `FINAL_AUDIT` §2 row 19). The client therefore **never** interpolates
  API data into `innerHTML`; everything goes through `QrivoUi.el()` /
  `textContent`. The single `innerHTML` use is the QR library's own generated
  SVG, built from the server-issued payload.

---

## 3. Structure

```
web/
├── index.html          Login
├── dashboard.html      Teacher dashboard
├── live.html           Live attendance (the core screen)
├── reports.html        Course / class / student reports
├── security.html       Security console (admin only, read-only)
├── assets/
│   ├── css/
│   │   ├── tokens.css      Colour, type, spacing, radius, shadow; light + dark
│   │   └── components.css  Every visible component, built only from the tokens
│   └── js/
│       ├── theme.js    light/dark toggle (loaded in <head>)
│       ├── qr-countdown.js  visible countdown under the QR
│       ├── config.js   API base URL resolution
│       ├── api.js      fetch wrapper, token pair, 401 → refresh → retry
│       ├── auth.js     session guard + navbar chrome
│       ├── ui.js       badges, toasts, confirm dialog, escaping helpers
│       ├── dashboard.js
│       ├── live.js     QR + polling + roster + manual override + close/cancel
│       ├── reports.js
│       └── security.js
└── vendor/             bootstrap.min.css, bootstrap.bundle.min.js, qrcode.min.js
```

### 3.1 Design system

The panel is shown on a projector, so 16px is the smallest text size, body text
is 18px, and statuses are solid fills rather than pale tints.

- **`tokens.css`** is the only file containing raw colours. **`components.css`**
  uses nothing else, and every class it defines is prefixed `q-`.
- **Bootstrap** remains linked underneath (AD-018) for its reset and for the
  behaviour its bundle drives. The only Bootstrap classes in the markup are
  `modal`, `modal-dialog`, `modal-dialog-centered`, `fade`, `collapse` and
  `d-none`.
- **Theme:** follows the operating system until the user presses *"Koyu tema /
  Açık tema"*; the choice is then kept in `localStorage` (`qrivo.theme`) and set
  as `<html data-theme>`. The dark values appear twice in `tokens.css` (media
  query and explicit choice) — keep both lists identical.
- **The QR is always dark-on-white**, in both themes, so that it scans.
- Changed assets carry a `?v=` query. The panel's server sends no
  `Cache-Control`, so without it a browser can pair new pages with old scripts.
  **Increase the number in the pages when editing one of these files.**

---

## 4. Screens

### 4.1 Login (`index.html`)
`POST /auth/login`. Stores the token pair, redirects to the dashboard — or to the
security console for an admin without a teacher profile. The
collapsible *"Sunucu adresi"* section overrides the API base URL (stored in
`localStorage`) — useful when the API is not on `localhost:8000`.

### 4.2 Dashboard (`dashboard.html`)
`GET /teacher/dashboard` → the four blocks the specification (§12) names:

| Block | Source |
|---|---|
| **Bugünkü dersler** | `today_schedule`, each gated by `/teacher/attendance/eligibility` |
| **Aktif yoklama** | `active_sessions` — links straight to the live screen |
| **Son yoklamalar** | `recent_sessions` (CLOSED / CANCELLED) with VAR/TOPLAM |
| **Toplam katılım** | `totals` + a computed attendance rate |

### 4.3 Live attendance (`live.html?session=<id>`) — the core screen

Layout per specification §12 — **left** panel QR + details, **right** panel the
student list. On tablet/mobile the DOM order gives the required stacking:
**QR → Ders Bilgisi → Özet → Öğrenci Listesi**.

**Left panel**
- The dynamic QR, drawn locally from `GET /teacher/attendance/{id}/qr`, refreshed
  on the interval the API reports (`refresh_seconds`, default 30 s).
- A **visible countdown** to the next code. `qr-countdown.js` watches the QR
  element and counts down the interval already on screen; it makes no request
  and does not decide whether a code is valid. It hides when there is no QR.
- Course, class, room, teacher, start time, remaining time (ticking locally,
  re-synced from the server every poll).
- The counters: **TOPLAM / VAR / YOK / GEÇ / MAZERETLİ / BEKLİYOR**.
- **YOKLAMAYI KAPAT** and **YOKLAMAYI İPTAL ET**, both behind a confirmation
  dialog (cancel additionally takes a reason).

**Right panel**
- The roster: name, number, status badge, **QR / MANUEL / SİSTEM** source,
  timestamp, and a status selector.
- **Search** (server-side, name or number), **student-number filter**
  (client-side narrowing) and a **status filter** (server-side).
- Changing a status opens a confirmation dialog with a required **Gerekçe** field, then
  `PATCH /teacher/attendance/{id}/student/{studentId}`. The reason is written to
  `audit_logs`. On failure the control rolls back and the API's message is shown.
- **Bulk actions** ("Bekleyenleri YOK/VAR yap") require confirmation and a
  reason (written to every student's record), and issue one
  independent, individually-audited `PATCH` per student.

**Polling (AD-010)** — the specification's own fallback, since the frozen stack
has no WebSocket server. Every ~3 s (`poll_interval_ms` from the API):
`/live/counters` is fetched, and the roster is re-fetched **only** when
`students_version` changes. Polling pauses while the tab is hidden and stops when
the session leaves `ACTIVE`. When the tab becomes visible again, polling resumes
and a fresh QR is fetched at once, because the one on screen may have expired.

**Accessibility** — status is carried by **badge text** (`VAR`, `YOK`, `GEÇ`,
`MAZERETLİ`), not colour alone; badges carry `aria-label`; the poll indicator has
a text label; `prefers-reduced-motion` disables the row-change animation. Every
focusable control shows the same 3px focus outline. On phones each roster row
becomes a block, so the status selector never needs sideways scrolling.

### 4.4 Reports (`reports.html`)
`GET /teacher/reports/{course|class|student}/{id}` with date range and
pagination. The pickers are populated from `/teacher/schedule`, so only assigned
courses/classes are offered — **and the server re-checks**: requesting another
teacher's course returns `403 You are not authorized to view this report.`

### 4.5 Security console (`security.html`)
For ADMIN and SUPER_ADMIN. Nothing on the page changes data.

| Block | Source |
|---|---|
| Summary strip, 14-day chart | `GET /admin/security-summary` |
| Security events (type, severity, pages) | `GET /admin/security-events` |
| Risk assessments with fired signals | `GET /admin/risk-assessments` |
| Manual attendance changes | `GET /admin/audit-logs?event_type=ATTENDANCE_STATUS_CHANGED` |

**Access.** The page asks `GET /auth/me` for the caller's roles first and requests
admin data only for an admin. Anyone else sees *"Bu sayfayı görüntüleme yetkiniz
yok"*, with no failed request in the browser console. That check is presentation:
every endpoint above requires its own permission, so editing the page or calling
the API directly still gets a `403`, which is recorded as `UNAUTHORIZED_ACCESS`
and then appears in this same event list.

**Signal points** come from the weights in force today. If those no longer add up
to a stored score, the page says the weights have changed instead of showing a
sum that does not match.

---

## 5. Running it

The client is static; serve `web/` with anything. With the backend already
running on `:8000` (see `docs/RUNBOOK.md`):

```bash
# from the repository root, in a second terminal
php -S localhost:8080 -t web
```

Then open <http://localhost:8080> and sign in with a seeded teacher account
(`teacher1@qrivo.local` — password from `SEED_DEFAULT_PASSWORD`, see the runbook).

**Cross-origin:** the client on `:8080` calls the API on `:8000`, which works
because `CORS_ALLOWED_ORIGINS=*` in development. For production set explicit
origins (OQ-007) and serve the client from the same origin or a configured one.

Alternatives: any static server (`python -m http.server 8080`, nginx, Apache
vhost). No build, no npm, no bundler.

---

## 6. Backend addition made for these screens (AD-018)

The dashboard was **impossible** to build with the existing API: every teacher
endpoint needs an id (`class_id`, `course_id`, session id) that a teacher had no
way to discover, `/admin/course-schedules` is ADMIN-only, and `/student/schedule`
rejects non-students. The TEACHER role already held `profile.self.view` and
`schedule.self.view` with **no route consuming them** — the student equivalents
were added in Phase 16 and the teacher pair was missed.

Two read-only endpoints were added, mirroring `Student\SelfController`:

| Endpoint | Permission (pre-existing) |
|---|---|
| `GET /api/v1/teacher/dashboard` | `profile.self.view` |
| `GET /api/v1/teacher/schedule` | `schedule.self.view` |

No new permission, no RBAC change, no migration, no schema change, and no change
to any existing endpoint or security control. `teachers.id` is resolved from the
bearer token and can never be supplied by the client; a non-teacher gets `403`.

The security console (§4.5) added two more read-only endpoints,
`/admin/security-summary` and `/admin/risk-assessments`: nothing exposed the
`risk_assessments` table, and a page of rows cannot give totals. Both use the
existing `security.event.view` permission.

---

## 7. Defects found while building this (fixed)

Exercising the client against a live MySQL surfaced two **pre-existing** backend
bugs that the SQLite test harness could not catch, because SQLite tolerates a
reused named placeholder and MySQL (with `PDO::ATTR_EMULATE_PREPARES = false`)
rejects it with `SQLSTATE[HY093]`:

| Location | Bug | Symptom on MySQL |
|---|---|---|
| `AttendanceRecordRepository::liveRoster()` | `:q` bound once, used 3× | **HTTP 500** on every roster search |
| `RelationshipRepository::teacherSharesClassWithStudent()` | `:tid` bound once, used 2× | swallowed by `safeExists()` → a legitimate teacher was **wrongly denied (403)** a term-filtered student report |

Both were fixed by giving each occurrence its own placeholder (no logic or
security change — parameters remain bound). A regression guard,
`tests/Unit/Infrastructure/Repository/SqlPlaceholderReuseTest.php`, statically
scans the repository layer and fails on any reused placeholder; it was verified
to fail on both defects before the fix.
