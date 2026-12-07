# WIC Training Platform (MVP)

A WordPress plugin for WIC staff training across multiple agencies. It follows the build order in *Functionality and Build Guide* (18 Sep 2026): records that survive first, then the course structure, the lesson player with its three interaction components, and the position, attempt and completion records. After that come the three screens people respond to: the certificate, the overdue list and the agency export.

Built fresh. The Delaware portal code was not available, so its registration and approval features were rebuilt here, with the known defects fixed from the start.

## Install

1. Install and activate **Secure Custom Fields** (Plugins → Add New, search "Secure Custom Fields") or **ACF Pro**. One of the two is required: every WP-admin edit screen of the platform is an ACF field group (see *Edit screens* below).
2. Copy `wic-training-platform/` into `wp-content/plugins/`.
3. Activate **WIC Training Platform**.
4. Set permalinks to *Post name* (Settings → Permalinks).
5. Go to **WIC Platform → Agency settings** and set the name, logo, colours and certificate prefix.
6. Optional: **WIC Platform → Overview → Create demo accounts** adds a supervisor and two learners so you can try every view.

The plugin has no `Requires Plugins:` header, because that header cannot say "ACF Pro *or* Secure Custom Fields". Without either one it still activates, and administrators see a notice with a link to install Secure Custom Fields. Until then the WP-admin edit screens show only the title and body, but nothing breaks: the portal, the lesson player, the portal authoring editor, reports and emails read plain post meta, user meta and options, never ACF.

### Edit screens

Every WP-admin screen that edits stored data is an ACF field group registered in code (`includes/modules/acf-*.php`; the shared rules are in `acf-bridge.php`). The fields are named after the existing meta keys and options and ACF never keeps its own copy, so storage is the same as before ACF:

| Screen | Group file |
|---|---|
| Course, module and slide settings; player, retake and question options | `acf-content.php`, `acf-slide.php` |
| Course side boxes: refreshers, requirements, CE credits, forms, resources, job roles, vendor training, library and versions | `acf-course-boxes.php` |
| Sessions, checklists, requirements, forms, documents, paths, refresher clips, vendor resources | `acf-types.php` |
| Slide templates, video/captions/languages on slides | `acf-slide.php` |
| Training videos | `acf-videos.php` |
| User profile: WIC Training, agency, job role and profile fields | `acf-users.php` |
| Agency settings: platform values, and one agency's overrides | `acf-settings.php` |

One admin box is an action, not data, and stays an ordinary meta box: "Start from a template" on slides. The categories (`wic_subject`, audiences, document and message categories) have no term meta, so they use the standard WordPress term screens.

Activation creates 7 database tables, 4 roles and 5 pages, and seeds a sample course (*Portal Orientation*). The sample course uses every layout, layers, all five question types, a graded module and a certificate.

| Page | Shortcode | What it is |
|---|---|---|
| Training Portal | `[wic_portal]` | Sign-in; the learner, supervisor and administrator views |
| Register | `[wic_register]` | Self-registration with supervisor choice |
| Lesson | `[wic_player]` | The lesson player, as a standalone page (`?course=ID&slide=ID`) |
| Certificate | `[wic_certificate]` | Printable certificate (`?code=…`) |
| Verify a Certificate | `[wic_verify]` | Public check page. No account needed |

## What is in this build

**Accounts and roles**
- Roles: Administrator, Supervisor, Learner and Content Author.
- Staff and Intern are a group on the account, not separate roles.
- Every account has a reports-to line.
- Self-registration with supervisor choice.
- A different response to a duplicate email depending on whether that account is pending, active, rejected or closed.
- The approver sets the group, not the registrant.
- On approval the person gets a one-time set-password link.
- **Deactivate, never delete.** The delete action is blocked for any WIC user, and closed accounts can't sign in.
- Scheduled deactivation from a leaving date.
- Test accounts can be hidden from the registration supervisor list.
- Changing group re-runs assignment rules and only ever adds courses.

**Authoring** (WordPress content types: Course → Module → Slide)
- Ordering, revisions and preview come from WordPress.
- Course settings: required, auto-assign by group, due within N days, pass mark, free or linear navigation, auto-advance, credit type and hours, recertification period, owner.
- Course versions; each assignment and completion records the version it was on.
- Duration is calculated from the slides, not typed in.
- Slide settings: layout (text, image, callout or question), image and alt text, narration audio URL and length, one narration script (it feeds the transcript), layers (JSON), question (JSON).
- **Publishing is blocked** when an image has no alt text or its alt text looks like a filename.

**Lesson player**
- The Outline and Transcript sidebar is open by default.
- Deep links by slide ID (`?slide=`).
- Resume on any device; the position is saved on the server on every slide change.
- Progress is counted by furthest slide reached, so reviewing never lowers it.
- Time remaining, and time spent with idle time capped.
- Narration with playback speed and optional auto-advance.
- Layers are state inside the slide, not extra slides.
- Lightbox to enlarge images.
- Full-screen toggle.
- Keyboard: ← → to move between slides, K to play or pause.
- Focus moves to the slide heading on each change, and feedback is announced to screen readers.
- Save-and-exit; restarting starts a new run and keeps the old record.

**Knowledge checks**
- Multiple choice, which also covers true/false and multiple response.
- Drag-and-drop sorting and matching, both built as **select-then-place**, so they work with keyboard, touch and screen readers.
- Scored on the **server**; correct answers are never sent to the browser.
- Points and attempts set per question (default 10 points, 2 attempts).
- Feedback per option, falling back to a question-level message.
- A hint behind a control.
- A wrong answer links back to the slide that explains it.
- After the last attempt, the correct answer is shown.
- Every answer is stored as its own row.

**Records and certificates**
- Status is derived, never stored: not started, in progress, overdue, complete or expired.
- Completion is decided on the server: every slide seen and every graded module passed.
- Certificate snapshot: name, course, date, score, hours, credit type, agency-prefixed number and a random verification code with QR.
- Expiry, revocation, and a check page that says *revoked* rather than *not found*.
- The certificate is rendered from the record on demand; screen and print use the same template.

**Supervisor and administrator views**
- Team progress.
- **Overdue list** sorted by days late, with *Remind everyone* (queued, and logged) and extend-with-reason.
- Approvals scoped to the supervisor's own people.
- Approval queue size and oldest wait per supervisor, with automatic escalation after N days.
- Assign to a person, a group or everyone.
- Move a whole team; progress is untouched.
- Training matrix.
- One CSV export engine for both the team and the agency, with protection against spreadsheet formula injection.
- In WP-admin: completion by clinic, most-missed questions, certificates, audit log.

**Platform**
- One agency configuration record for name, logo, colours (design tokens), certificate prefix, signatory, pass mark, reminder and escalation days, and a dated announcement banner.
- One events store feeds the notification centre and the emails.
- One hourly scheduled job handles the send queue, due-soon and overdue notices, escalation and scheduled deactivation.

## Version 0.2: the merged functionality list (v3, 24 Sep 2026)

Every Part 1 item of *WIC Portal Merged Functionality List v3* is now built, as feature modules in `includes/modules/`. Each module registers its own tables, pages, roles, settings and portal views through hooks, so they can be read and changed independently.

The portal is grouped into **My learning**, **My team**, **Agency** and **Authoring**. People see only the groups their role allows. The roles are Administrator, Local administrator, Supervisor, Learner, Content author and Vendor.

**Decision-first items are built but switched off.** They are listed under *WIC Platform → Agency settings → Open decisions*: single sign-on, content ownership, sharing between agencies, agency comparison, retake rules, test out, generated narration, record retention and the portable record. Turn one on only once it has been agreed.

**What still needs a person:**
- Spanish UI (`languages/wic-tp-es_ES.l10n.php`) needs review by a fluent speaker before release. Hard-coded English in `player.js` is not translated yet.
- Screen-reader testing, the accessibility statement and the conformance report record results that a person has entered. Until then they say "not yet tested".
- Telehealth, remote-appointment and out-of-state transfer guidance are "(Content needed)" placeholders for the agency to write.
- These are built but untested against real systems: single sign-on (OIDC), the xAPI feed, the cmi5 launch and export, and the HR sync.
- The Arizona Storyline output parser needs those source folders. The JSON and CSV course importers are in place.

Part 2 of the list (public website and participant portal) is out of scope, as the list says.

## Version 0.3: training videos and the Product Definition (28 Sep 2026)

### Training videos (`includes/modules/training-videos.php`)
Built from *wic-training-videos-spec.md*. The learner view is **My learning → Training videos** (`?view=videos`), also available as the `[wic_training_videos]` shortcode.
- The 49 Delaware videos (Day One 31, Day Two 18) are seeded once as the `wic_video` type (WIC Platform → Training videos). They can be edited, reordered or re-loaded there.
- **Day stepper:** a circle and progress segments per day, plus a final ✓. Clicking a circle scrolls to that day, and the active day follows the scroll.
- **Day tables:** status filters (Completed / Incomplete / In Progress, with the spec's first-click rule), sortable columns and collapse/expand remembered in the browser. Rows reload from the server and badges update live.
- **Popup YouTube player:** the videos of a day play as a playlist, with no seek bar or keyboard seeking. The poster falls back from maxres to hq to the row thumbnail.
- **Player controls:** Prev/Next and ←/→, auto-advance after 800 ms, a time display and a counter ("3 / 31"). Restart, full screen, and Esc/backdrop to close, with focus trapped in the popup and returned on close.
- **Tracking:** saved every 15 s and on pause, close and switch, and by beacon on a tab switch or browser close. It resumes when more than 5 s were watched and completes at the agency's threshold (default 99%). A completed video never goes back.
- **Checked on the server:** a video only completes when the time actually spent playing covers 90% of it. Watch time can never exceed the real time that passed, so posting "completed" or jumping the position does nothing.
- **Training Confirmation:** the form (email, name, date, two feedback questions set in Agency settings) unlocks when every video is complete. The lock is **checked on the server** as well, and the supervisor is notified.
- **My team → Video progress:** progress per day, confirmation dates and a CSV export.
- **Known issues from the spec, all fixed:** the server-side form lock, pause on window blur (a setting), day totals that exclude the form row, the unlock still working after filtering, the threshold now being one setting, and the counter element.

### Product Definition items
| Area | Where |
|---|---|
| Course catalogue: subject/audience taxonomies, filters (length, language, format, status), accent-insensitive search, recently viewed, "New" | `catalog-search.php` |
| Search inside every lesson with a jump to the slide; "Ask the library", which answers only with passages from published courses and their source | `catalog-search.php` |
| One weekly summary email by default (learners and supervisors); every-event email as an opt-in per person or agency | `class-notify.php`, `notify-log.php` |
| Help: "Report a problem" tickets with replies and an admin queue | `help-tickets.php` |
| Live classes: month calendar, .ics per session, private calendar feed, recording linked to the session and announced | `classroom-sessions.php` |
| Supervisor optional at registration ("I don't have a supervisor") | `class-registration.php` |
| Every setting can be overridden per agency; copying an agency's set-up; a settings list (setting vs bespoke) | `agency-settings.php`, `agency-core.php`, `class-agency.php` |
| Edit a shared course and get your own copy automatically; updates offered per slide with a word diff and conflict protection | `authoring-editor.php`, `authoring-package.php`, `authoring-diff.php` |
| Contrast enforced on the server (WCAG AA) | `class-agency.php`, `agency-core.php` |
| Narration shared across agencies when the script matches | `narration-share.php` |
| Permanent demo agency with a reset action | `agency-demo.php` |
| Job roles, participant categories, food lists and custom profile fields as set-up lists; courses assign by job role | `setup-lists.php`, `assign-rules.php`, `people-core.php`, `assign-jobrole.php` |
| Spanish flagged for review when the English changes (including portal-editor saves); a review report with diffs; a human check on captions per language | `i18n-content.php` |
| "Ready for the job" verdict per person, with CSV | `readiness.php` |
| Supervisor sign-off on a completed course | `course-signoff.php` |
| Grid export (people × courses) | `class-actions.php` |
| A row per page view (time on slide, drop-off) | `page-views.php` |
| Export everything for one agency (ZIP); retention period per agency | `agency-export.php`, `reports-views.php` |
| Standalone 60–90 s refresher clip library with watch tracking | `refresher-clips.php` |
| Images compressed on upload (max edge, quality) | `image-compress.php` |
| SCORM import, LTI 1.3 launch (behind `decision_lti`), cmi5 records export | `scorm-import.php`, `lti.php`, `portability-xapi.php` |

**Still needs a person or a decision**
- The new strings are not in the Spanish UI file yet.
- The two Training Confirmation feedback questions are placeholders. Set the agency's real wording in Agency settings.
- LTI and the SCORM runtime have not been tested against a real LMS or real vendor packages.
- "Ask the library" is extractive search, not AI. That is deliberate, following section 08.

## Earlier notes: not in the first MVP

- Question banks, shuffling questions (answers are already shuffled), pre-tests, cooling-off between attempts.
- Competency map, prerequisites, learning paths, exemptions, external training.
- Generated narration pipeline: TTS, pronunciation dictionary, stale-audio hashing, word timings. **Blocked:** approval for AI narration is still open (asked 3 Sep).
- Captions (WebVTT).
- A second language on slides.
- Search across transcripts.
- Server-side PDF (browser *Save as PDF* is used for now).
- Weekly digest.
- SMS.
- Multi-agency tenancy (shared library with fork-on-edit).
- The top three from *New Functionality*:
  - #36 e-signature compliance forms
  - #9 competency checklist signed by a preceptor
  - #11 course-to-requirement crosswalk (best added to the schema early)

## Notes

- The QR code on certificates loads `qrcodejs` from cdnjs. If that's blocked, the printed code and URL still work.
- Remove the demo accounts before going live. Like everyone else, they can only be deactivated.
