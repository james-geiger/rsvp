# RSVP

A self-hosted app for invitations and replies, built for households: send one private link to a family, and everyone on it answers for themselves.

- **Events** have a cover photo, date and time zone, place, reply-by date and your own questions (meal choice, dietary needs, anything else). You can rename or switch off each reply option (Going / Maybe / Can't go).
- **Invite-only or open.** Invite-only events reach guests through private links, and you choose whether the event page itself is public. Open events let anyone with the shared link sign up.
- **Households.** Each invitation lists named guests and can allow a set number of extra guests, or unlimited. Guests find their invitation by name on the shared page, or open it from their private link.
- **Sending.** Invitations and reminders go by email and, optionally, by text through Twilio. A reminder goes out automatically a few days before the reply-by date, and you get an email each time a household replies.
- **The host's view** groups the guest list by household, with filters, search, answers, an activity feed and CSV export. You can also duplicate an event for next year.
- **Contacts** can be added one at a time or imported from CSV. Phone numbers are stored in international format.

Built with Laravel 13, Livewire 4, Flux and Tailwind 4. Pages follow the system's light or dark setting.

## Requirements

- PHP 8.3 or newer, with the `pdo_sqlite` extension (or the driver for MySQL or PostgreSQL)
- Composer 2
- Node 22 and npm, to build the front end
- A mail service for production: SMTP, Postmark, Resend or Amazon SES
- Optional: a Twilio account for text messages

## Quick start

```bash
git clone https://github.com/james-geiger/rsvp.git
cd rsvp
composer setup
```

`composer setup` installs the dependencies and creates `.env` with an app key. It also creates the SQLite database, links public storage for cover photos, and builds the front end.

Then run the app, the queue worker, the scheduler and Vite together:

```bash
composer dev
```

Open http://localhost:8000 and sign up.

To explore with sample data instead, seed a demo event with four households:

```bash
php artisan migrate:fresh --seed
```

Then log in as `test@example.com` with the password `password`. This is for local use only; never seed a production database.

## Configuration

Everything is set in `.env`. The settings below are the ones that matter most.

| Setting | What it does |
| --- | --- |
| `APP_URL` | The public address of the site. It is used in invitation links, so it must be the address guests can reach. |
| `APP_NAME` | Shown in the page title and in email headers. |
| `DB_CONNECTION` | `sqlite` by default. Use `mysql` or `pgsql` with the matching `DB_*` settings. |
| `MAIL_MAILER`, `MAIL_FROM_ADDRESS` | How email is sent. `log` writes messages to `storage/logs` instead of sending them, which is useful for trying things out. Replies to guest emails go to the host's own address. |
| `QUEUE_CONNECTION` | `database` by default. Invitations, reminders and reply alerts are queued, so a queue worker must be running. |
| `RSVP_ALLOW_REGISTRATION` | `true` lets anyone create an account. Set it to `false` once your own account exists. |
| `RSVP_PHONE_REGION` | The country assumed for phone numbers typed without a country code, as an ISO code (`US`, `GB`, `CA`, …). |
| `RSVP_REMINDER_DAYS` | How many days before the reply-by date the automatic reminder goes out (default 3). |

### Text messages (optional)

With no Twilio settings, everything goes by email only. To turn texts on:

1. In Twilio, buy a number that can send SMS, or create a Messaging Service.
2. Set `TWILIO_ACCOUNT_SID` and `TWILIO_AUTH_TOKEN`, plus either `TWILIO_FROM` (the number, as `+15551234567`) or `TWILIO_MESSAGING_SERVICE_SID`.
3. Set the number's incoming-message webhook to `POST {APP_URL}/webhooks/twilio`. Requests are checked against Twilio's signature, so `APP_URL` must match the address Twilio calls.

Guests who reply STOP get no more texts, and are marked "no texts" in Contacts. START turns texts back on. US numbers may also need A2P 10DLC registration in Twilio before carriers deliver texts.

## Running in production

Serve `public/` with PHP-FPM behind nginx or Caddy, or use a platform such as Laravel Cloud or Forge. Then:

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan storage:link
php artisan optimize
```

Two background processes are needed:

- **Queue worker.** Keep `php artisan queue:work --tries=3` running under Supervisor or systemd, and restart it after each deploy with `php artisan queue:restart`.
- **Scheduler.** Add one cron entry. The scheduler sends automatic reminders every hour and deletes abandoned sign-ups on open events once a day.

  ```
  * * * * * cd /path/to/rsvp && php artisan schedule:run >> /dev/null 2>&1
  ```

Back up the database and `storage/app/public` (the cover photos). Invitation links contain unguessable tokens, so serve the site over HTTPS.

## Development

```bash
composer dev        # app, queue, scheduler and Vite
composer test       # Pint check, PHPStan and the Pest suite
composer lint       # fix code style
```

Guest pages live in `resources/views/pages/rsvp`, host pages in `resources/views/pages/events` and `resources/views/pages/contacts`, and the domain logic in `app/Actions`.
