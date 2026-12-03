<p align="center">
  <img src="public/logo.png" alt="anicpy logo" width="160">
</p>

<h1 align="center">anicpy</h1>

<p align="center">
  A self-hosted, read-only backup of your anime and manga lists.<br>
  Made for <a href="https://anica.jp">Anica</a>, and it works with MyAnimeList and AniList too.<br><br>
  Now in RUST. Fast, minimal container size and low memory usage.
</p>

## About

anicpy runs in a single Docker container. You connect your accounts, and it keeps dated snapshots of your lists as compressed JSON files that you own and can download at any time.

Manage your accounts from a dashboard in the browser. It shows every account at a glance, with its health, when it last synced and changed, when the next backup is due and its latest version, and you can back up an account on demand or browse its list from there.

<p align="center">
  <a href=".github/images/dashboard-light.png"><img src=".github/images/dashboard-light-thumb.png" alt="The anicpy dashboard in the light theme, with four backed-up accounts" width="390"></a>
  <a href=".github/images/dashboard-dark.png"><img src=".github/images/dashboard-dark-thumb.png" alt="The anicpy dashboard in the dark theme, with four backed-up accounts" width="390"></a><br>
  <sub>The dashboard in light and dark theme, shown with demo accounts.</sub>
</p>

- **Anica, MyAnimeList and AniList.** Anime lists from all three, manga lists from MyAnimeList and AniList. Anica connects with a one-time code and needs no setup. MyAnimeList and AniList need an API app that you register yourself.
- **Multiple accounts.** Connect as many accounts as you like, several on the same provider included, to back up lists for yourself, a partner or friends. Each account has its own schedule, snapshots and history. An account is connected by signing in to it, so its owner has to approve it.
- **Read-only.** It only reads your lists. It never changes anything on those services.
- **Scheduled or on demand.** Back up weekly, every two weeks, monthly or only by hand, separately for each account. A new snapshot is stored only when your list has changed.
- **Browse, compare, download.** Search your list offline, compare any two snapshots to see what was added, removed or changed, and download a snapshot as `.json.gz` or `.json`.
- **Yours.** The database, the snapshots and the logs live in one volume on your own server. Saved tokens and client secrets are encrypted.

If you connect an Anica account, you can also let anicpy tell Anica whether your latest backup succeeded and how often you back up, so the status shows on anica.jp. It is off by default, and nothing else is sent.

## Docker setup

You need Docker with Compose.

**1. Create a `compose.yaml`:**

Example config file, adjust it based on your own configuration.

```yaml
services:
  anicpy:
    image: ghcr.io/anikagami/anicpy:latest
    container_name: anicpy
    restart: unless-stopped
    stop_grace_period: 30s
    environment:
      APP_URL: http://localhost:8000
    ports:
      - "127.0.0.1:8000:8000"
    volumes:
      - anicpy-storage:/app/storage

volumes:
  anicpy-storage:
```

Set `APP_URL` to the address you open anicpy at.

**Map the storage to whatever folder or location you want.** The example keeps everything in a Docker volume called `anicpy-storage`, but you can point `/app/storage` at any folder on the host instead, such as a folder on your NAS or on a disk with more space. Replace the volume line with the path you want on the left of the colon, and keep `/app/storage` on the right:

```yaml
    volumes:
      - /path/to/your/storage:/app/storage
```

The `compose.yaml` in this repository does this with `/srv/anicpy/storage`. You can then delete the `volumes:` block at the bottom of the file, since it only declares the named volume. When the container starts, it makes the folder belong to its web server user (`anicpy`, user ID 33), so you may need `sudo` to open the files from the host. [Your data](#your-data) describes what the folder holds.

**2. Start it and open [http://localhost:8000](http://localhost:8000):**

```sh
docker compose up -d
```

**3. Create the administrator.** On a fresh install, the login page shows a **Create the administrator account** link. Use it, or create the account from the command line. [Accounts](#accounts) covers both, and how to reset a forgotten password. Whoever reaches a fresh install first can create the administrator.

**4. Connect an account.** Open **Connections** and add one. Repeat for every account you want to back up.

- **Anica:** approve the one-time code on anica.jp.
- **MyAnimeList and AniList:** register an API app on their site, then enter its client ID (and client secret, where the app type has one). The connection page shows the redirect URL to register, such as `https://your-address/oauth/mal/callback` or `https://your-address/oauth/anilist/callback`. It is built from the address you opened anicpy at, so open it at its final address first, and change it on that page if it is wrong.

### Your data

Everything lives in the `/app/storage` volume: the SQLite database, your snapshots (in `lists/`), the logs, and `app.key`, which is generated on first start and encrypts the saved tokens and client secrets. Back up the whole volume. If `app.key` is lost, you have to connect your accounts again, but the snapshot files stay readable.

HTTP access logs are in `storage/logs/access/current` inside the application directory, with up to three rotated 10 MiB files. The daily application logs are in `storage/logs/`.

To keep the key out of the volume, set `APP_KEY` yourself. Generate one with `echo "base64:$(openssl rand -base64 32)"`.

### Updating

```sh
docker compose pull && docker compose up -d
```

Database migrations run on start. Use fresh storage for the Rust edition. The PHP edition has a different migration history. To control when you update, use a version tag such as `:0.2.0` instead of `:latest`.

### HTTPS

The container speaks plain HTTP on port 8000. For HTTPS, put a reverse proxy in front of it and read the next section.

## Trusted proxies

Behind a reverse proxy, anicpy only knows the visitor's real address, and whether they came in over HTTPS, from the `X-Forwarded-*` headers the proxy adds. Those headers are only believed from proxies you trust. That affects the redirect URLs shown for MyAnimeList and AniList and the address the login's attempt limit counts.

Set `TRUSTED_PROXIES` on the container:

| Value | Meaning |
| --- | --- |
| `*` (default) | Believe every sender. It works behind any proxy with no setup. Anything that can reach the container directly can then forge those headers, including the address the login's attempt limit counts, so the limit can be bypassed. |
| `none` | Believe no one and ignore the headers. Use it when visitors reach the container directly, with no proxy in front. |
| addresses or networks | Believe only these, separated by commas, such as `172.18.0.0/16,10.0.0.5`. Use it when a proxy sits in front and you know its address. |

An empty value also ignores forwarded headers.

```yaml
    environment:
      TRUSTED_PROXIES: 172.18.0.0/16
```

If the proxy shares a Docker network with anicpy, use that network's subnet. `docker network inspect <network>` shows it.

## Accounts

anicpy has a single administrator account.

### Creating the administrator

**In the browser.** On a fresh install, the login page shows a **Create the administrator account** link that leads to a registration form. Once the administrator exists, the form closes and its address answers 404. Whoever reaches a fresh install first can fill it in, so if other people can reach the port, use the command line instead.

**From the command line:**

```sh
docker exec -it -u anicpy anicpy with-contenv /app/anicpy admin:provision
```

It asks for a name, an email address and a password, which you type twice. Pass `--name=` or `--email=` to skip those questions. It refuses to run once an administrator exists.

A password needs at least 8 characters, with upper and lower case letters and a number.

Run the commands in this section exactly as shown. `-it` lets them ask questions, `-u anicpy` keeps the files in the volume writable by the web server, and `with-contenv` gives the command the container's environment, including the application key.

### Resetting a forgotten password

anicpy does not send password reset emails. Set a new password from the command line instead:

```sh
docker exec -it -u anicpy anicpy with-contenv /app/anicpy password:reset
```

It shows which account it is changing, then asks for the new password twice, under the same rules as above. If there is more than one account, it asks for the email address of the one to change. You can pass it up front with `--email=`.

### Running without a login

To run anicpy without a login, set `ACCOUNT` to `false`:

```yaml
    environment:
      ACCOUNT: "false"
```

`0`, `no` and `off` also turn the login off, in any capitalization. Any other value, an empty one included, keeps it on, so a typo never opens anicpy up.

Without accounts, everyone who can reach anicpy opens straight to the dashboard with full access to your backups, your connections and their saved client secrets, and the profile and security settings are not available. Only do this on a trusted network, or behind a reverse proxy or VPN that does its own authentication.

## Security

anicpy is intended to run on a secure, private network, such as your home network or behind a VPN. It stores the access tokens and client secrets of your accounts and a copy of your lists, so it is not recommended to make it reachable from the public internet. If you do, keeping your installation secure is your responsibility.

If you are unsure, these are the things to check:

- Keep it on a private network, or behind a VPN or a reverse proxy that does its own authentication.
- Leave the login on. See [Accounts](#accounts) before you use `ACCOUNT=false`.
- Create the administrator from the command line before other people can reach the port. See [Accounts](#accounts).
- Set `TRUSTED_PROXIES` to match your setup. The default trusts every sender, so anything that can reach the container directly can forge forwarded headers. See [Trusted proxies](#trusted-proxies).
- Use HTTPS unless you only reach anicpy over a network you trust. The container itself speaks plain HTTP. See [HTTPS](#https).
- Protect the storage volume and its backups. Unless you set `APP_KEY` yourself, they hold the encryption key together with the encrypted tokens. See [Your data](#your-data).
- Update the image now and then. See [Updating](#updating).

## License

anicpy is released under the [MIT License with one added condition](LICENSE): you may use, copy, modify and fork it, but you may not sell it or redistribute it for profit. Running it for yourself, a partner or friends is fine, and so is sharing copies for free, as long as they keep the license, that condition included. If you have a commercial use in mind, ask me first.

The license does not cover the branding. The Anica name and anica.jp branding, and the anicpy and Anica logos and icons (every image in `public/` except `mal.png` and `anilist.png`, plus the banner in `docker/banner.txt`), are not part of it.

The MyAnimeList and AniList logos belong to their respective owners. They are only used to identify those services, and anicpy is not affiliated with or endorsed by either of them.

## Contributing

You are free to fork anicpy, but I would much rather you open a pull request. This project is mostly hands-off, with sporadic updates, so contributions are how it improves. Expect slow replies to issues and pull requests. Or reach out on anica.jp discord if you want to help with maintaining the container.

To work on it you need Rust 1.99 or newer and Node.js 22.18 or newer (`engines` in `package.json` has the exact range). anicpy is built on Laravel for Rust, and the recommended way to run it is with the Laravel CLI. Install it by following the current Laravel for Rust installation guide.

Then, in the project folder:

```sh
cp .env.example .env
laravel key:generate   # puts an application key in .env
laravel migrate        # creates the SQLite database
npm ci                 # installs the frontend dependencies
laravel dev            # runs the server, queue worker and Vite, and restarts them when you edit
```

Then open [http://localhost:8000](http://localhost:8000). `laravel dev` does not start the scheduler, so run `laravel schedule:work` in a second terminal when you work on scheduled backups.

Without the Laravel CLI, `npm run dev` starts the same processes plus the scheduler, and `cargo run -- <command>` runs any command, such as `cargo run -- migrate`.

Before you open a pull request, run everything CI runs:

```sh
cargo fmt --check
cargo clippy --all-targets -- -D warnings
cargo test
npm run types:check
npm run check
npm run build
```

Please add or update tests for behavior changes, and make sure these pass.
