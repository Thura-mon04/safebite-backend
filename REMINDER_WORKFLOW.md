# SafeBite reminder workflow

`.github/workflows/reminders.yml` is a disabled-by-default, best-effort hourly runner. It runs only on `main` and only when the repository variable `REMINDERS_ENABLED` is exactly `true`. It does not call the sleeping web server. GitHub scheduled jobs can be delayed or dropped; schedules run from the default branch, and public repository schedules may disable after 60 days of inactivity. Monitor runs and re-enable the schedule if needed.

## Before enabling

- Verify that the website uses the same backend and Redis instance as this runner. A fresh Redis does not contain the unavailable AWS subscriptions; switching to it does not migrate them.
- Verify only one scheduler runs against that instance. Confirm the app key, Redis databases and prefixes match the backend exactly. Wrong values may make subscriptions invisible or unsubscribe links invalid.
- Configure GitHub Actions secrets with the backend values: `REMINDER_APP_KEY`, `REMINDER_REDIS_URL`, `REMINDER_MAIL_USERNAME`, `REMINDER_MAIL_PASSWORD`, `REMINDER_TELEGRAM_BOT_TOKEN`, and `REMINDER_TELEGRAM_WEBHOOK_SECRET`. Do not commit values or print them in logs.
- Configure repository variables: `REMINDER_APP_NAME`, `REMINDER_APP_URL`, `REMINDER_WEBSITE_URL`, `REMINDER_REDIS_PREFIX`, `REMINDER_REDIS_DB`, `REMINDER_REDIS_CACHE_DB`, `REMINDER_CACHE_PREFIX`, `REMINDER_MAIL_SCHEME`, `REMINDER_MAIL_HOST`, `REMINDER_MAIL_PORT`, `REMINDER_MAIL_FROM_ADDRESS`, `REMINDER_MAIL_FROM_NAME`, and `REMINDER_TELEGRAM_BOT_USERNAME`. Match the backend configuration, including derived default prefixes. Both channels are required by the preflight.
- Test in an isolated environment with fake recipients and transports, then test live only with a consenting owner-controlled subscription. Inspect Actions logs and the subscriber's unsubscribe link. Do not run a live dispatch merely to test setup: it can send all due reminders.
- After verification, set `REMINDERS_ENABLED` to `true`. Set it to `false` to stop future runs; an already running job may continue. A manual dispatch also sends due reminders when enabled.

The command catches individual delivery failures, queues retries and logs warnings; a green workflow does not prove every delivery succeeded. Review warnings and monitor actual deliveries. Hourly polling also means retries may occur later than their configured delay. This workflow has not yet been tested on GitHub or against live credentials.

`REMINDER_APP_URL` must be the public backend origin used for unsubscribe routes, not the frontend URL. `REMINDER_WEBSITE_URL` is the public frontend origin.
