# Running an OpenProfile instance

Use a new database for the first installation. The app expects the root of its own domain. Choose a stable HTTPS address before inviting users. Public links, WebFinger, passkeys and provider callbacks depend on it.

## Requirements

- PHP 8.4.1 or later with Composer 2. Use a current patched PHP release for the CLI and web server.
- MySQL 8.4 with a dedicated database and user. The migrations check for MySQL. SQLite is used by the tests.
- PHP extensions for PDO MySQL, DOM, XMLWriter, mbstring, iconv, ctype, OpenSSL and JSON. Enable Intl, cURL, fileinfo and GD with FreeType, PNG, JPEG and WebP support for the full feature set. Run `composer check-platform-reqs` after installation.
- An SMTP service. Use a local mail catcher in development. Confirmation links and password resets are delivered by email.

## Local development without DDEV

Create an empty MySQL database with the `utf8mb4` character set. Make a local SMTP inbox available on port 1025 or use a different local mail transport.

```sh
php bin/init-local.php
```

Edit `.env.local` and set `DATABASE_URL` and `MAILER_DSN`. Percent-encode special characters in each username and password. Then run the following commands in the repository root.

```sh
composer install
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console doctrine:schema:validate
php -S localhost:8000 -t public
```

Visit [localhost:8000/register](http://localhost:8000/register). Follow the confirmation link in your local inbox. The PHP development server is for local testing only. Use HTTPS for passkeys and WebFinger.

## Production installation

1. Set the web server document root to `public/`. Serve existing assets as files and route everything else through `public/index.php`. Allow `/.well-known/webfinger` through the server’s hidden-file rules. Keep application code, secrets, logs and original photos outside the document root.
2. Start with a new secret from `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. Store it in your deployment environment or a private `.env.local` with restrictive permissions. Keep it stable across deployments. Use the same settings for the CLI, PHP-FPM and scheduled jobs.
3. Replace the sample values below. Use an SMTP sender your provider accepts. The public support address receives reports. Set `MAILER_FROM` separately if you want a different sender.
4. Give the web process write access to `var/` and to the configured photo directory. Use a persistent directory for photos. The storage service expects a real directory rather than a symlink.

```dotenv
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=REPLACE_ME
APP_BASE_URL=https://profiles.example
OPENPROFILE_PUBLIC_DOMAIN=profiles.example
OPENPROFILE_INSTANCE_NAME="Example Profiles"
OPENPROFILE_SUPPORT_EMAIL=support@profiles.example
MAILER_FROM=profiles@profiles.example
DATABASE_URL="mysql://openprofile:REPLACE_ME@127.0.0.1:3306/openprofile?serverVersion=8.4.0&charset=utf8mb4"
MAILER_DSN="smtp://USER:PASSWORD@smtp.example:587"
OPENPROFILE_PROFILE_PHOTO_DIRECTORY=/srv/openprofile/photos
OPENPROFILE_REGISTRATION_ENABLED=0
OPENPROFILE_IMPRINT_URL=
OPENPROFILE_PRIVACY_URL=
OPENPROFILE_TERMS_URL=
OPENPROFILE_SOURCE_URL=https://github.com/OpenProfile-id/openprofile-ce
```

Production requires HTTPS and checks the incoming host against `APP_BASE_URL`. If a reverse proxy terminates TLS, pass through the original host and scheme. Set `TRUSTED_PROXIES` to the addresses or networks of your own proxies. Leave it empty for a direct connection.

```sh
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
composer check-platform-reqs --no-dev
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console doctrine:migrations:up-to-date
php bin/console doctrine:schema:validate
php bin/console cache:clear
```

The checked-in defaults keep registration closed. The local setup command enables it in `.env.local`. Keep the local development configuration separate from production.

## First account and administration

1. For a private installation, restrict access to your own browser at the web server while creating the first account. Set `OPENPROFILE_REGISTRATION_ENABLED=1`. Reload your PHP processes if you changed their environment.
2. Open `/register`, create an account and confirm the email. Enable two-factor authentication in **Account** and save the recovery codes.
3. Run `php bin/console app:admin:role owner@profiles.example` with the confirmed address. The command invalidates existing sessions. Sign in again and open `/admin`. The first user receives no special privileges automatically.
4. Set `OPENPROFILE_REGISTRATION_ENABLED=0` to close signups. Verify that `/register` returns HTTP 403 before lifting any temporary access restriction. Existing accounts can still sign in. To remove an administrator role, append `--revoke` to the role command.

## Instance policies and publication

Set the optional imprint, privacy and terms URLs to your own HTTPS pages. Empty values hide their links. The registration page links to the policies you configure. A profile’s own legal notice is a separate feature.

The **Report profile** link opens the visitor’s email app with the public page address. Set a monitored support address before opening signups. Set `OPENPROFILE_SOURCE_URL` to publicly accessible source matching your deployment, including your changes. The link appears on the sign-in and public profile pages.

New profiles start as drafts. Published profiles are eligible for the sitemap by default. A profile owner can turn off search engine visibility under **Profile ID**. An unlisted public profile is still accessible by URL. Unpublish it to stop serving its public content. Downloads and third-party copies can persist.

## Optional integrations

| Feature | Setup |
| --- | --- |
| Website confirmation | Add the supplied backlink to a public HTTPS page and run the check. The server fetches the page and resolves its hostname. The default `OPENPROFILE_DNS_TRANSPORT=native` uses your system resolver. Choose `auto` to allow a Cloudflare DNS-over-HTTPS fallback or `https` to use that resolver directly. |
| GitHub, LinkedIn and ORCID | Set the matching client ID and secret listed in [verification_providers.yaml](../config/packages/verification_providers.yaml). Run `php bin/console app:verification:status` to find the callback URLs for your instance. |
| Cloudflare Turnstile | Configure `OPENPROFILE_TURNSTILE_SITE_KEY` and `OPENPROFILE_TURNSTILE_SECRET_KEY` for your host, then set `OPENPROFILE_TURNSTILE_ENABLED=1`. This loads the challenge during registration. |
| Wallet passes | Supply your own provider credentials and enable the desired provider in [wallet_passes.yaml](../config/packages/wallet_passes.yaml). Keep signing files outside the web root and repository. |
| Public output cache | The local filesystem pool is on by default. Set `OPENPROFILE_CACHE_ENABLED=0` to disable it. For shared caching, install a compatible Redis client and set a private `OPENPROFILE_REDIS_DSN`. |

## Operations

- Run `php bin/console app:verification:refresh --all-due --limit=100` weekly to recheck eligible websites. Run `php bin/console app:verification:refresh --cleanup-only` for a separate cleanup without outbound requests.
- The optional `php bin/console app:admin:purge-audit` command deletes administrative audit entries older than 90 days. Check your retention needs before scheduling it.
- Back up the database, private photos and deployment secrets together. Test restoring them before an upgrade. Install the updated locked dependencies, run the migration and validation commands above, then clear the production cache and restart long-running PHP processes.
- Check `/login`, `/robots.txt`, `/sitemap.xml` and a published profile from a signed-out browser. Confirm that the public JSON contains only the fields you chose to share.
