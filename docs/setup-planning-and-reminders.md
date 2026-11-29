# Setting up to-dos, the calendar, reminders and Google Calendar

What has to be in place on the server and in Google for the planning features
to work in production: email reminders, the daily digest, meeting invites, the
to-dos found in uploads, and two-way Google Calendar sync.

Part 1 is the server (needed for everything). Part 2 is Google Calendar
(optional: without it, everything else works and the Google option stays
hidden). Part 3 is WhatsApp reminders (optional).

---

## Part 1 — The server

### 1.1 What runs, and when

| What | How it runs | When |
|---|---|---|
| Email reminders before meetings, flights and timed to-dos | `reminders:send` (scheduler) | every 5 minutes |
| The morning email ("Your day") | `digest:daily` (scheduler) | 06:30 in `APP_DISPLAY_TIMEZONE` |
| Changes made in Google Calendar, brought back | `google-calendar:pull` (scheduler) | every 10 minutes |
| Meeting invites, changes and cancellations | email, sent when the meeting is saved | at once |
| Reading uploaded documents for to-dos | `DetectTasksInDocument` job (queue) | after each upload |
| Copying events into Google Calendar | `SyncEventToGoogle` job (queue) | after each change |

The new tables are created by the migrations, which the deploy already runs.

### 1.2 The scheduler — already running

Production runs Laravel's scheduler under PM2 (`najenga-scheduler`,
`php artisan schedule:work`; see `PRODUCTION.md`), so the three scheduled
commands start by themselves after the deploy. To check, as `dev` on the VPS:

```bash
pm2 ls
```

```bash
cd ~/web/najenga.okjtech.co.ke/private/najenga/current && php artisan schedule:list
```

`schedule:list` should show `reminders:send`, `digest:daily` and
`google-calendar:pull` beside the existing jobs.

If the app ever moves to a server without PM2, the scheduler needs this cron
line instead:

```bash
* * * * * cd /path/to/najenga/current && php artisan schedule:run >> /dev/null 2>&1
```

### 1.3 The queue — recommended

Production has `QUEUE_CONNECTION=sync`. Everything still works, but jobs run
inside the request:

- uploading a document waits while it is read for to-dos (OCR, a few seconds
  per file);
- saving a meeting waits while the invites are emailed and the Google copies
  are made.

To move that work off the request (recommended once people use the
calendar):

1. In the `PROD_ENV` secret, set `QUEUE_CONNECTION=database`.
2. In `.github/workflows/deploy.yml`, set `queue: true` so the deploy-kit
   starts a queue worker under PM2 (see OKJT `deploy-kit/README.md`).
3. Deploy, then check the worker with `pm2 ls`.

### 1.4 Email

Reminders, invites and the digest are emails, so outgoing mail must work. The
app already emails sign-in codes and project invitations; if those arrive,
mail is set up. To check, look at the `MAIL_*` lines in the `PROD_ENV`
secret: `MAIL_MAILER` must not be `log` (with `log`, nothing is sent), and
`MAIL_FROM_ADDRESS` should be an address on a domain with SPF and DKIM set
up, so invites don't land in spam.

To send yourself a test email from the VPS (put your own address in place of
`you@example.com`):

```bash
cd ~/web/najenga.okjtech.co.ke/private/najenga/current && php artisan tinker --execute="Mail::raw('Najenga test', fn (\$m) => \$m->to('you@example.com')->subject('Najenga test'));"
```

### 1.5 The timezone people work in

Dates and times people type (a to-do due at 16:00, a flight at 6 pm) are read
in this timezone, and reminders and the digest follow it. It defaults to
Nairobi; set it in `PROD_ENV` only if your users are elsewhere:

```
APP_DISPLAY_TIMEZONE=Africa/Nairobi
```

### 1.6 Trying it once deployed

1. Settings → Currency & notifications: the three new email switches are
   there (on by default for everyone).
2. To-dos: add one for yourself due today at a time an hour and a few minutes
   from now. About an hour before, a reminder email arrives.
3. Calendar → New Meeting: invite someone. They get an invite email with an
   `invite.ics` attachment and Accept / Decline links.
4. Receipt Verification: upload a flight ticket or a quotation. "Suggested
   to-dos" appears beside it, and under To-dos → Suggested.
5. To see who would get tomorrow's digest without sending it:

```bash
cd ~/web/najenga.okjtech.co.ke/private/najenga/current && php artisan digest:daily --dry
```

---

## Part 2 — Google Calendar (two-way)

Each person connects their own Google account under Settings → Google
Calendar. Najenga makes a calendar called "Najenga" in their account and only
ever sees that one calendar (the `calendar.app.created` scope), never their
other calendars. Until the two settings below are set, the option is hidden.

You do this once, as whoever owns the OKJTech Google account.

### 2.1 A Google Cloud project with the Calendar API

1. Open https://console.cloud.google.com/ and create a project (or pick an
   existing OKJTech one), e.g. "Najenga".
2. APIs & Services → Library → search "Google Calendar API" → Enable.

### 2.2 The consent screen (what people see when they connect)

APIs & Services → OAuth consent screen (in newer consoles: Google Auth
Platform → Branding / Audience / Data access):

1. User type: **External**.
2. App name: Najenga. Support email and developer contact: an OKJTech
   address. Logo: optional (a logo means Google reviews the branding).
3. App domain: home page `https://najenga.okjtech.co.ke`, privacy policy
   `https://najenga.okjtech.co.ke/privacy`, terms
   `https://najenga.okjtech.co.ke/terms`. Authorised domain:
   `okjtech.co.ke`.
4. Scopes (Data access): add `openid`, `.../auth/userinfo.email` and
   `https://www.googleapis.com/auth/calendar.app.created`.
5. Audience: while the app is in **Testing**, add the Google accounts of the
   people who will try it as test users (up to 100).

About Testing versus In production:

- In **Testing**, only the listed test users can connect, and Google makes
  their connection lapse after 7 days. Najenga then shows "Google Calendar
  access was removed: connect it again" in Settings.
- To let anyone connect for good, press **Publish app**. Google decides from
  the scopes whether it must review the app first; the console says so on the
  Data access page. If it asks for verification, follow its steps (it checks
  the domain, the privacy policy and why the calendar scope is needed). Until
  it is verified, people see an "unverified app" warning they can click past.

### 2.3 The OAuth client

APIs & Services → Credentials → Create credentials → OAuth client ID:

1. Application type: **Web application**. Name: Najenga production.
2. Authorised redirect URIs: add exactly

   ```
   https://najenga.okjtech.co.ke/settings/google/callback
   ```

   (For a staging or local copy, add its own `APP_URL` +
   `/settings/google/callback` as well.)
3. Create. Copy the **Client ID** and **Client secret**.

### 2.4 Tell Najenga

Add to the `PROD_ENV` secret (GitHub → the repository → Settings → Secrets
and variables → Actions), then redeploy:

```
GOOGLE_CLIENT_ID=<the client ID>
GOOGLE_CLIENT_SECRET=<the client secret>
```

`GOOGLE_CALENDAR_REDIRECT_URI` can stay unset: it defaults to
`APP_URL/settings/google/callback`. Set it only if the app is reached under
another address than `APP_URL`.

### 2.5 Check it

1. Settings → Connections now shows **Google Calendar**. Connect, pick your
   Google account, allow access.
2. In Google Calendar, a calendar called **Najenga** appears, with your
   upcoming meetings, site visits and flights, and your to-dos that have a
   day.
3. Schedule a meeting in Najenga: it appears in Google within a moment (at
   once with `QUEUE_CONNECTION=sync`, as soon as the worker runs it with the
   database queue).
4. Move that meeting in Google Calendar. Within 10 minutes the time changes
   in Najenga and the other people invited get a "Changed" email.
5. Add an event in the Najenga calendar in Google: it shows in Najenga as a
   personal event (only you see it).

### How the sync behaves

- People are not listed as guests on the Google copies, so Google itself
  never emails anyone; Najenga's own invites do that.
- A change made in Google by someone who may change the event (its organizer,
  or an owner or editor of its project) is kept and everyone is told. A
  change by anyone else is undone at the next sync.
- Deleting the event in Google cancels it (if you may change it) or declines
  it for you (if you may not).
- Declining in Najenga takes the event out of your Google calendar.
- To-dos with a day go in the calendar of the person they're given to (or
  whoever added them, when nobody is): all day, or half an hour at their
  time, shown as free time and named "To-do: …". Ticking one off, deleting
  it, taking its day away or giving it to someone else takes it out (and
  puts it in the new person's calendar).
- Moving or renaming a to-do in Google changes it in Najenga for anyone who
  may edit it; deleting it there ticks it off for anyone who may tick it off.
  Anyone else's change is undone at the next sync.
- Disconnecting (Settings → Google Calendar → Disconnect) removes Najenga's
  access; the "Najenga" calendar stays in your Google account until you
  delete it there.
- Tokens are stored encrypted with `APP_KEY`. If `APP_KEY` ever changes,
  everyone has to connect again.

---

## Part 3 — WhatsApp reminders

People who verified their WhatsApp number (Settings → Connections →
WhatsApp) get their reminders on WhatsApp as well as by email. Each person
can turn this off under Settings → Currency & notifications → "Reminders on
WhatsApp too". It uses the WhatsApp Business account the app already has
(`META_WHATSAPP_ACCESS_TOKEN`, `META_WHATSAPP_PHONE_NUMBER_ID`).

### Why a template is needed

WhatsApp only delivers a business's ordinary message within 24 hours of the
person's last message to the business. Outside that window, it only delivers
a **message template** that Meta has approved. So Najenga:

- sends an ordinary message when the person wrote to the Najenga number in
  the last 24 hours (for example, they sent a receipt);
- otherwise sends the approved reminder template, if one is set;
- otherwise sends nothing on WhatsApp (the email still goes).

Without a template, WhatsApp reminders reach only people who wrote in the
last day. Set one up so they reach everyone.

### 3.1 Create the template

In Meta Business Suite → WhatsApp Manager → Message templates → Create
template:

1. Category: **Utility**. Name: `najenga_reminder`. Language: English
   (`en`).
2. Body, with exactly two variables:

   ```
   Reminder from Najenga: {{1}}. {{2}}. Open Najenga for the details.
   ```

3. Sample values, so Meta can review it: `{{1}}` = `Flight KQ 610 NBO → MBA`,
   `{{2}}` = `Tomorrow, Friday 31 July 2026, 18:00–19:05 (EAT) at JKIA`.
4. Submit. Approval usually takes minutes to a day. Each template message
   is billed by Meta as a utility conversation.

### 3.2 Tell Najenga

Add to the `PROD_ENV` secret and redeploy:

```
META_WHATSAPP_REMINDER_TEMPLATE=najenga_reminder
META_WHATSAPP_TEMPLATE_LANGUAGE=en
```

`META_WHATSAPP_TEMPLATE_LANGUAGE` must match the template's language code
exactly (`en`, or `en_US` if you chose English (US)).

### 3.3 Check it

1. Verify your number under Settings → Connections → WhatsApp.
2. Add a to-do for yourself due today, about an hour and five minutes from
   now, with a time.
3. About an hour before it's due, a WhatsApp message arrives with the
   reminder. Sent and failed messages show on the WhatsApp page (`/whatsapp`)
   and in the server log.
