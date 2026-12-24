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
   On `main` it then pushes it to `ghcr.io/fixwell-demo/website`, tagged with the commit SHA.
3. `deploy` sends `deploy/compose.yml` to the server over SSH, with a key that can only deploy this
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
Apache, so a passing health check also means the site is provisioned.

The web server (`deploy/apache.conf`):

- refuses `xmlrpc.php`, `wp-admin/install.php` and `wp-admin/setup-config.php`
- refuses PHP, PHTML and PHAR files under `wp-content/uploads`
- has directory listings, TRACE and `.htaccess` overrides off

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
EOF
    )
fi
```

To read the administrator's login and password: `sudo grep '^WP_ADMIN_' /opt/fixwell/website/.env`.

A changed value takes effect at the next deploy, and the administrator's password and email are
applied from the file at every start. Some values should stay as first written.
`WORDPRESS_DB_NAME`, `WORDPRESS_DB_USER` and `WORDPRESS_DB_PASSWORD` are used to create the database
only when its volume is empty. Do not change `WP_ADMIN_USER` either: the site refuses to start when
the existing administrator is not the configured one.

## First deploy

1. Write the `.env` file, as above.
2. Push to `main`, or re-run the workflow there. `build` pushes the first image; `deploy` is skipped.
3. Make the package public. Packages in an organisation start private and the server pulls without
   credentials. In the organisation's Packages, open `website`, then Package settings, and change
   the visibility to public. This is needed once.
4. Allow deploys: `gh variable set DEPLOY_ENABLED --body true`
5. Re-run the workflow on `main`, or push to it.
6. Check `https://site.fixwelldemo.com/`.

## Nightly reset

At 03:00 UTC the server runs the `reset` service. It drops the site's tables, empties `uploads` and
provisions again, so changes made on the server are lost. The site answers with errors for about
half a minute while it runs.

## Trying the production stack locally

`make test-image` builds the image, starts the production Compose file as the project
`website-deploy` on `http://localhost:8090`, checks it and removes it with its data. It needs Docker
with Compose, GNU Make, Node 22+, `jq`, `curl`, `openssl`, a free port 8090, and the test
dependencies (`make deps`).

## If a deploy fails

- The log of the `deploy` job shows each step and why a file was refused.
- Docker Compose output goes to the server's journal only: `journalctl -t fixwell-deploy`.
- `docker compose logs website`, run as root in `/opt/fixwell/website`, shows the provisioning step
  that stopped, as long as the container exists. A failed first deploy is removed from the server.
- Named volumes are kept after a failure, and changes the new version made to them are not undone.
