# Deployment

The site runs at `https://site.fixwelldemo.com` on a shared server with Docker Compose behind
Traefik. The rules a project must follow there are in
[deploying-a-project.md](https://github.com/fixwell-demo/infra/blob/main/docs/deploying-a-project.md)
in the infrastructure repository.

## How it is deployed

A push to `main` runs the CI workflow (`.github/workflows/ci.yml`):

1. `lint`, `test` and `audit`, as on a pull request.
2. `build` builds the image from `deploy/Dockerfile`, with the versions in `provision/*.txt`, starts
   it with `deploy/compose.yml` and `deploy/compose.ci.yml`, and tests it (`tests/deploy.test.sh`).
   On `main` it then saves the tested image as a workflow artifact, kept for one day.
3. On `main`, `publish` loads that image and pushes it to `ghcr.io/fixwell-demo/website`, tagged
   with the commit SHA. It is the only job that can write to the registry, and it runs no code from
   the repository.
4. `deploy` sends `deploy/compose.yml` to the server over SSH, with a key that can only deploy this
   project. The server checks the file against its policy, pulls the image, starts it and waits for
   the health check. On failure it puts the previous version back.

`deploy` runs only while the repository variable `DEPLOY_ENABLED` is `true`.

## What runs on the server

| Service | What it is |
|---|---|
| `website` | Apache and PHP with WordPress on port 8080, the only service Traefik reaches |
| `db` | MariaDB, on the project's own network |
| `reset` | The website image, run once a night to restore the data |

The containers run as non-root users with read-only file systems. Only the `uploads` and `db`
volumes and a few `tmpfs` directories are writable.

At start the `website` container checks its variables, provisions the site and only then starts
Apache, so a passing health check also means the site is provisioned. The administrator's login,
password and email are dropped from the environment before Apache starts, and by the health check
before it runs. Once the site is healthy, a background step sends three fictional inquiries if
there are none (`wp fixwell demo seed`) and logs one line. An installation that a stop left half-done is removed and done again; when the
database cannot be read to decide that, the start stops and nothing is changed.

The same background step then runs the scheduled tasks. WordPress's own scheduler is off on the
server (`DISABLE_WP_CRON`): it starts from a page view with a request to the site's public address,
which the container cannot rely on. Instead the `website` container runs `wp fixwell deliver` and
`wp cron event run --due-now` every 60 seconds, each with a limit of 300 seconds. It logs one line
when it starts and one for each run that fails or times out; a failed run does not stop the site.
The `reset` service has no runner: what it leaves to be sent is picked up by the `website`
container's.

What is still to be sent is kept with each inquiry: the attempts made, when the next one is due, and
whether it was delivered. `wp fixwell deliver` makes every attempt that is due, up to 20 inquiries a
run, so a retry is made within about a minute of being due, also when nobody visits. An attempt that
is cut off, for example by a deploy, is made up for by the next one, so a receiver can get an event
more than once, with the same id. An inquiry stored while no receiver or secret was configured is
marked as skipped and stays so when they are added; only later inquiries are sent. Where the
server's runner is not used, one recurring WordPress event (`fixwell_connect_sweep`) does the same
from WordPress's own scheduler.

Only one provisioning run works on the database at a time. The `website` start and the `reset`
service take the same lock, a file in the `uploads` volume, before they look at the site. A run that
finds it held says so in its log and waits, for at most 300 seconds; then it exits with an error
that names the file. The lock ends with the run that holds it, also when that run is killed. Page
views and the health check never wait for it.

The `db` service has no `root` account reachable over the network. `root` gets a random password at
initialisation that is neither logged nor kept. Before MariaDB starts, its entrypoint in
`deploy/compose.yml`:

- refuses to start, naming the variables, while `WORDPRESS_DB_NAME`, `WORDPRESS_DB_USER` or
  `WORDPRESS_DB_PASSWORD` is empty, so that an unfilled `.env` leaves the volume untouched
- starts over when the first initialisation was interrupted. Only a data directory still marked as
  initialising is emptied, and such a database has never accepted a network connection

The web server (`deploy/apache.conf`):

- takes the visitor's address from Cloudflare's `CF-Connecting-IP` header, which the reverse proxy
  passes through, and believes it whenever the direct peer is on a private network, which is the
  reverse proxy. The contact form's limits per visitor depend on it. Another container on the shared
  network is such a peer too and could forge the header. From outside it is safe because the server
  accepts ports 80 and 443 only from Cloudflare's address ranges and Cloudflare sets the header
  itself. If the origin were ever reachable directly, a client could choose its own address; the
  limit for the whole site would still hold
- refuses `xmlrpc.php`, `wp-admin/install.php` and `wp-admin/setup-config.php`
- refuses PHP, PHTML and PHAR files under `wp-content/uploads`
- refuses `readme`, `license` and `changelog` files, and dot-files
- has directory listings, TRACE, keep-alive and `.htaccess` overrides off

Plugins and themes cannot be installed or updated on the server. A new version is a change to
`provision/*.txt`, which arrives as a new image.

## Variables in `/opt/fixwell/website/.env`

| Name | What it is |
|---|---|
| `WORDPRESS_DB_NAME` | Database name |
| `WORDPRESS_DB_USER` | Database user |
| `WORDPRESS_DB_PASSWORD` | Password of that user |
| `WP_ADMIN_USER` | Login of the only administrator; not `admin` or `fixwell-team` |
| `WP_ADMIN_PASSWORD` | Its password |
| `WP_ADMIN_EMAIL` | Its email address |
| `WORDPRESS_AUTH_KEY` | WordPress key, at least 32 characters |
| `WORDPRESS_SECURE_AUTH_KEY` | WordPress key, at least 32 characters |
| `WORDPRESS_LOGGED_IN_KEY` | WordPress key, at least 32 characters |
| `WORDPRESS_NONCE_KEY` | WordPress key, at least 32 characters |
| `WORDPRESS_AUTH_SALT` | WordPress salt, at least 32 characters |
| `WORDPRESS_SECURE_AUTH_SALT` | WordPress salt, at least 32 characters |
| `WORDPRESS_LOGGED_IN_SALT` | WordPress salt, at least 32 characters |
| `WORDPRESS_NONCE_SALT` | WordPress salt, at least 32 characters |
| `FIXWELL_WEBHOOK_SECRET` | Signs the inquiry events. Optional: without it the site runs and every delivery is recorded as skipped |

The server creates the file empty, owned by root with mode 600. Fill it by running this as root on
the server. It generates the secrets there, prints none of them and leaves a file that already has
content as it is:

```sh
if [ -s /opt/fixwell/website/.env ]; then
    echo '.env is not empty: left as it is'
else
    (
        umask 077
        cat >/opt/fixwell/website/.env <<EOF
WORDPRESS_DB_NAME=wordpress
WORDPRESS_DB_USER=fixwell_wp
WORDPRESS_DB_PASSWORD=$(openssl rand -hex 24)
WP_ADMIN_USER=fx-$(openssl rand -hex 4)
WP_ADMIN_PASSWORD=$(openssl rand -hex 24)
WP_ADMIN_EMAIL=admin@example.com
WORDPRESS_AUTH_KEY=$(openssl rand -hex 32)
WORDPRESS_SECURE_AUTH_KEY=$(openssl rand -hex 32)
WORDPRESS_LOGGED_IN_KEY=$(openssl rand -hex 32)
WORDPRESS_NONCE_KEY=$(openssl rand -hex 32)
WORDPRESS_AUTH_SALT=$(openssl rand -hex 32)
WORDPRESS_SECURE_AUTH_SALT=$(openssl rand -hex 32)
WORDPRESS_LOGGED_IN_SALT=$(openssl rand -hex 32)
WORDPRESS_NONCE_SALT=$(openssl rand -hex 32)
FIXWELL_WEBHOOK_SECRET=$(openssl rand -hex 24)
EOF
    )
fi
```

A file written before the webhook secret existed gets it with this one line, which prints nothing and
does nothing when the name is already there:

```sh
sudo sh -c 'f=/opt/fixwell/website/.env; grep -q "^FIXWELL_WEBHOOK_SECRET=" "$f" || { v=$(openssl rand -hex 24) && printf "\nFIXWELL_WEBHOOK_SECRET=%s\n" "$v" >>"$f"; }'
```

Add it before the deploy that first includes the plugin. A start without it records the three demo
deliveries as skipped, and they stay so until the next nightly reset.

### Where the events go

By default to the plugin's own receiver, `POST /wp-json/fixwell/v1/demo-receiver`, which checks the
signature as a real receiver would and keeps nothing but what it needs to recognise a repeat. The
`website` service calls it on `127.0.0.1`, the `reset` service on `http://website:8080`. To send them
to another system, add `FIXWELL_WEBHOOK_URL=https://…` to the `.env` file and give that system the
same secret; it takes effect at the next deploy.

With the built-in receiver, the first delivery attempt is made inside the form request against the
same web server, so each submission briefly needs two of its ten workers. If ten or more valid
submissions arrive at the same moment, first attempts may time out after 3 seconds; those inquiries
are delivered by `wp fixwell deliver` within about a minute of their retry being due.

To read the administrator's login and password: `sudo grep '^WP_ADMIN_' /opt/fixwell/website/.env`.

A changed value takes effect at the next deploy, and the administrator's password and email are
applied from the file at every start. Some values should stay as first written.
`WORDPRESS_DB_NAME`, `WORDPRESS_DB_USER` and `WORDPRESS_DB_PASSWORD` are used to create the database
only when its volume is empty. Do not change `WP_ADMIN_USER` either: the site refuses to start when
the existing administrator is not the configured one.

## First deploy

1. Write the `.env` file, as above.
2. Push to `main`, or re-run the workflow there. `publish` pushes the first image; `deploy` is
   skipped.
3. Make the package public. Packages in an organisation start private and the server pulls without
   credentials. In the organisation's Packages, open `website`, then Package settings, and change
   the visibility to public. This is needed once.
4. Allow deploys: `gh variable set DEPLOY_ENABLED --body true`
5. Re-run the workflow on `main`, or push to it.
6. Check `https://site.fixwelldemo.com/`.

## Nightly reset

At 03:00 UTC the server runs the `reset` service. It empties the database and `uploads`,
provisions again and seeds the demo inquiries, so changes made on the server are lost. The site answers with errors while it
runs. It first waits for the provisioning lock if the site is starting, and a `website` start waits
for the reset in the same way. A failed step does not stop the provisioning that follows, and the whole sequence is tried a
second time; the service exits non-zero, naming the step, only if the second try fails too.

To run it by hand, as root in `/opt/fixwell/website`:
`IMAGE_TAG=$(cat .image-tag) docker compose run --rm -T reset`.

## Times

Measured on a developer machine (Apple silicon) with `website` and `db` limited to one CPU each;
a small server's core is likely to be slower. The deploy waits 180 seconds.

| What | Seconds |
|---|---|
| First start on an empty database, to healthy | 38 |
| Reset | 32 |

## Trying the production stack locally

`make test-image` builds the image, starts the production Compose file as the project
`website-deploy` on `http://localhost:8090`, checks it and removes it with its data. Further
`website-deploy-*` projects check an unfilled `.env`, an interrupted database initialisation and the
https settings. It takes about thirteen minutes and needs Docker with Compose, GNU Make, Node 22+,
`jq`, `curl`, `openssl`, a free port 8090, and the test dependencies (`make deps`).

## If a deploy fails

- The log of the `deploy` job shows each step and why a file was refused.
- Docker Compose output goes to the server's journal only: `journalctl -t fixwell-deploy`.
- `docker compose logs website`, run as root in `/opt/fixwell/website`, shows the provisioning step
  that stopped, as long as the container exists. A failed first deploy is removed from the server.
- Named volumes are kept after a failure, and changes the new version made to them are not undone.

### A database that never becomes healthy on the first deploy

Read `docker logs website-db-1`, if the container is still there, and `journalctl -t fixwell-deploy`.
An empty variable is named in the log: fill `.env` and deploy again, the volume has not been
touched. An interrupted initialisation repairs itself at the next start. If the database is still
unusable, for example because `.env` held other database values when the volume was first
initialised, and **this is the first deploy**, remove the volume and deploy again:

```sh
docker volume rm website_db
```

This deletes the database. On the first deploy nothing is lost, because the content is seeded from
the repository.
