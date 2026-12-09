# Production Environment Checklist

## Application

- Set `APP_ENV=production`.
- Set `APP_DEBUG=false`.
- Set `APP_URL` to the production URL.
- Generate `APP_KEY` once and keep it stable.
- Configure `LOG_CHANNEL`.
- Confirm the production timezone.

## Database

- Prefer `DB_CONNECTION=pgsql`; PostgreSQL is the primary runtime database.
- Configure a dedicated database, least-privilege user, SSL mode, and connection
  limits for the deployment environment.
- Take a backup before deployment.
- If deploying on SQLite, see [SQLite backup strategy](sqlite-backup-strategy.md).
- For an existing SQLite data set, see
  [SQLite to PostgreSQL migration note](sqlite-to-postgresql-migration.md).
- See the [database support contract](../architecture/database-support.md)
  for the tested compatibility matrix.
- See [deployment migration docs](migrations.md).
- Run production migrations with `php artisan migrate --force`.
- Never run destructive reset commands against production data.

## Storage

- Confirm the public storage symlink exists.
- See [storage symlink docs](storage-symlink.md).
- Ensure `storage/app`, `storage/app/public`, `storage/logs`, and `bootstrap/cache` are writable.
- Confirm upload disk configuration.

## Security

- Serve the app over HTTPS from the web server or proxy.
- Do not run demo seeders in production.
- Do not keep demo admin credentials in production.
- See [admin user creation docs](admin-user-creation.md).
- Create a real admin with the admin creation command when available.
- Social sign-in needs `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`,
  `FACEBOOK_CLIENT_ID` and `FACEBOOK_CLIENT_SECRET`, with the callbacks
  registered at each provider for the production `APP_URL` — see
  [social login docs](../dev/social-login.md).
- Content Studio's photo analysis needs `CONTENT_STUDIO_OPENAI_ENABLED`,
  `CONTENT_STUDIO_OPENAI_API_KEY`, `CONTENT_STUDIO_OPENAI_MODEL` and
  `CONTENT_STUDIO_OPENAI_BASE_URL` declared in `shared/.env` — the deploy's
  environment contract check asks for all four. Off with a blank key is a
  valid state; to turn it on, set `CONTENT_STUDIO_OPENAI_ENABLED=true` and a key
  of its own, never the translation engine's — see
  [Content Studio publication plans](../architecture/studio-plans.md#configuration).
- Content Studio's generation opens every instruction with the site's
  profile, written in Project settings › Feature flags › Content Studio ›
  Site profile (`project_settings.content_studio_profile`); presets carry no
  Studio settings, so it is set by hand on each target. On tits.guru, set it
  to — `{site}` stays as written, filled with the site's name on every
  request:

  ```
  {site} is a photo-rating site where people post photos, rate them and comment, each in their own words.
  ```

  The profile itself stays neutral, since it is said whether or not the
  photo is known to show verified adults. There is nothing to switch on for
  the adult register: Content Studio's own media are always of verified
  adults, so for them the sentence about verified adults is added to the
  profile and the instructions carry the site's register by themselves. For a
  member's post, they do so only once an administrator checked it for that
  request; unchecked, they say that nothing about the person shown is sexual.

  Left empty, a neutral line stands in: “{site} is a photo-rating site where
  people post photos, rate them and comment.”
- Content classification needs `MEDIA_CLASSIFICATION_OPENAI_API_KEY` declared
  in `shared/.env`, blank or set. Blank, nothing is sent and NudeNet alone
  rates uploads. Set to a key of its own, OpenAI's moderation is asked about
  every upload NudeNet did not find NSFW (all of them where NudeNet is not
  installed), its score deciding NSFW from 0.95, and the privacy policy has to
  say so first — see
  [content rating](../architecture/content-rating.md#openai-moderation).

## Queues

- Decide `QUEUE_CONNECTION`.
- See [queue worker docs](queue-worker.md).
- Configure a worker if an async queue driver is used.

## Build

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

## Verification

- Homepage/feed opens.
- Login works.
- Admin panel access works.
- Upload works.
- Logs are clean.
