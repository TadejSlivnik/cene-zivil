#!/bin/bash
# Run by the push-to-deploy webhook on the netcup server, as `deploy`, inside this checkout at the
# pushed commit (detached HEAD: never `git pull` here). PHP-FPM serves the checkout in place, so nothing
# needs restarting except the Messenger worker (cene-zivil-messenger.service).
set -euo pipefail
cd "$(dirname "$0")"

# Assets are built on the server (public/build is not committed). Fail before touching anything
# if Node is missing or too old for Encore 7.
node -e 'const [a, b] = process.versions.node.split(".").map(Number); process.exit(a > 22 || (a === 22 && b >= 18) ? 0 : 1)' \
    || { echo "deploy.sh: Node.js 22.18+ is required to build the assets" >&2; exit 1; }

# Prod env (APP_ENV=prod, APP_SECRET, DATABASE_URL, DEFAULT_URI, GEMINI_API_KEY, DISCORD_WEBHOOK_URL) is kept
# outside Git, in the webhook's env_file. Symfony reads it as .env.local.
install -m 600 "${DEPLOY_ENV_FILE:?DEPLOY_ENV_FILE is not set}" .env.local

# Install first: migrations and cache:clear (a composer post-install script) need the new vendor code.
# --no-dev skips the test and analysis tools.
composer install --no-dev --no-interaction --no-progress

# Right after the install, which put the new code live: the schema must not wait for the asset build, which takes
# minutes and may fail.
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

# Build into a staging directory and swap it in, so pages never see a half-built public/build.
npm ci --no-audit --no-fund
rm -rf public/build-next public/build-prev
ENCORE_OUTPUT_PATH=public/build-next npm run build
# The webhook runs with UMask=0077; nginx (www-data) must be able to read the build before it goes live,
# and the rest of public/ (files the checkout changed are 600).
chmod -R a+rX public
[ -d public/build ] && mv public/build public/build-prev
mv public/build-next public/build
rm -rf public/build-prev

# The worker keeps the old code loaded: ask it to exit after the message it is handling, and systemd starts it
# again on the new code. Queued sync batches wait in messenger_messages meanwhile.
php bin/console messenger:stop-workers
