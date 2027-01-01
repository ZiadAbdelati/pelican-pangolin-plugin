# Pangolin Sync

A [Pelican Panel](https://pelican.dev/) plugin that exposes game server allocations through [Pangolin](https://pangolin.net/) raw TCP/UDP public resources via the Pangolin Integration API. It is built for non-HTTP game servers like Palworld, Valheim, Factorio, Satisfactory, and Terraria, where players connect to `example.com:<port>`.

## How it works

Tag a game egg in Pelican with `pangolin` (or a protocol-specific variant like `pangolin-udp`). When a server uses a tagged egg, the plugin creates a Pangolin raw TCP and/or UDP resource on the server's primary allocation port and points its target at the node's internal IP and port over your Pangolin site tunnel.

Each tagged server gets a `Pangolin Proxy` page in the sidebar showing the copyable `domain:port` address, active protocols, and sync status. From there you can toggle any route on or off (turning a route off deletes the resource in Pangolin so the port is freed, while keeping the toggle state saved) and add or remove extra allocations assigned to the server.

Routes stay in sync automatically when an allocation's IP or port changes, an allocation is unassigned or deleted, a server switches primary allocation, node, egg, or name, an egg's tags are edited, or a server is deleted.

## Pangolin setup

1. Enable both the Integration API and raw TCP/UDP resources in your Pangolin `config/config.yml`, then restart Pangolin:

   ```yaml
   flags:
     enable_integration_api: true
     allow_raw_resources: true
   ```

   Both flags are required on self-hosted Pangolin instances. Without `enable_integration_api` the API endpoints return 404/disabled, and without `allow_raw_resources` Pangolin rejects TCP/UDP public resource creation.

2. Expose the Integration API through Traefik (self-hosted Pangolin serves the Integration API on port `3003`, separate from the dashboard). Point an `A` record such as `api.example.com` to your Pangolin VPS and add a router and service in `config/traefik/dynamic_config.yml`:

   ```yaml
   http:
     routers:
       int-api-router-redirect:
         rule: "Host(`api.example.com`)"
         service: int-api-service
         entryPoints:
           - web
         middlewares:
           - redirect-to-https
       int-api-router:
         rule: "Host(`api.example.com`)"
         service: int-api-service
         entryPoints:
           - websecure
         tls:
           certResolver: letsencrypt
     services:
       int-api-service:
         loadBalancer:
           servers:
             - url: "http://pangolin:3003"
   ```

3. Create an Integration API key in the Pangolin web dashboard:

   - Open Organization -> API Keys (or Server Admin -> API Keys for a root key) and click Create API Key.
   - Enable these permissions on the key:
     - Sites: List Sites
     - Resources: Create, Update, Delete
     - Targets: Create, Update
     - Labels (optional, only if you want resources tagged with a Pangolin label): List Labels, Attach Label, Detach Label
   - Copy the key immediately (Pangolin only displays it once).
   - Note your Organization ID (`orgId`), which is the org slug in your Pangolin dashboard URL (for example, `my-org` in `https://pangolin.example.com/my-org/...`).

4. Point an `A` record for your public domain (for example, `play.example.com` or `example.com`) to your Pangolin server IP.

5. Pre-allocate a pool of game ports in Gerbil and Traefik. Traefik cannot open new listening entrypoints at runtime, so expose the port range you plan to assign in Pelican once:

   In `docker-compose.yml` under `gerbil` `ports:` (TCP and UDP can share the same port numbers):

   ```yaml
   ports:
     # ...your existing Pangolin/Gerbil ports
     - 8211-8220:8211-8220/tcp
     - 8211-8220:8211-8220/udp
   ```

   In `config/traefik/traefik_config.yml` under `entryPoints:`, add a `tcp-<port>` and/or `udp-<port>` entry for each port in the range:

   ```yaml
   entryPoints:
     tcp-8211:
       address: ":8211/tcp"
     udp-8211:
       address: ":8211/udp"
     # ...through 8220
   ```

   Allow that port range through your VPS firewall and cloud security group, then restart the Pangolin stack.

## Installation

### Built-in installer (Import from URL)

1. In Pelican, open Admin -> Plugins and click Import from URL.
2. Paste the latest release archive URL:

   ```text
   https://github.com/ZiadAbdelati/pelican-pangolin-plugin/releases/latest/download/pangolin-sync.zip
   ```

3. Click Install. Pelican downloads the archive, runs the database migrations, and uses `update.json` for future updates.

Do not use GitHub's "Source code (zip)" link. GitHub wraps source archives in a repository subfolder that Pelican rejects with a folder-name mismatch error.

### Upload ZIP

Download `pangolin-sync.zip` from the [Releases](https://github.com/ZiadAbdelati/pelican-pangolin-plugin/releases) page, open Admin -> Plugins -> Import in Pelican, upload the zip, and click Install.

### Manual (CLI)

Pelican expects the folder name to match `id` in `plugin.json` (`pangolin-sync`):

```bash
cd /var/www/pelican/plugins
git clone https://github.com/ZiadAbdelati/pelican-pangolin-plugin.git pangolin-sync
php artisan p:plugin:install   # select "pangolin-sync"
```

If Pelican runs in Docker, clone into the host directory mounted to `plugins/` and run `docker compose exec <panel-service> php artisan p:plugin:install`.

## Configuration

Open Admin -> Plugins -> Pangolin Sync -> Settings.

Once you enter your API URL, API key, and Organization ID, the Default Pangolin Site and Per-node Site overrides dropdowns load your Pangolin sites automatically by name (no manual `siteId` lookup required). You can also save credentials first and pick a site right after.

| Setting | Env var | Example | Notes |
| --- | --- | --- | --- |
| Pangolin Integration API URL | `PANGOLIN_API_URL` | `https://api.example.com` | Base URL of your Pangolin Integration API. |
| Pangolin API key | `PANGOLIN_API_KEY` | — | Organization or Root Integration API key (Bearer token). |
| Organization ID | `PANGOLIN_ORG_ID` | `my-org` | Your Pangolin `orgId` slug from the dashboard URL. |
| Default Pangolin Site | `PANGOLIN_SITE_ID` | `Homelab (#1)` | Loaded from Pangolin once API credentials are entered. |
| Per-node Site overrides | `PANGOLIN_NODE_SITE_MAP` | `2:5,3:8` | Optional Pelican node to Pangolin site picker for multi-node setups. |
| Resource labels | `PANGOLIN_LABEL_IDS` | `pelican (#5)` | Optional Pangolin label(s) attached to every resource created or synced by the plugin. Create the label in Pangolin under Organization -> Labels first. |
| Public domain | `PANGOLIN_DOMAIN` | `play.example.com` | Hostname shown with each proxied port (`play.example.com:8211`). |
| Egg tag | `PANGOLIN_EGG_TAG` | `pangolin` | Base egg tag that enables syncing. Leave blank to match all eggs. |
| Default protocol | `PANGOLIN_DEFAULT_PROTOCOL` | `both` | Used when an egg has only the base tag (`both`, `udp`, or `tcp`). |

Saving settings checks the Pangolin API connection, creates primary allocation routes for any existing tagged servers that do not have one yet, and syncs all active routes.

## Egg tags

Add one of these tags to a Pelican egg (assuming the default base tag `pangolin`):

| Egg tag | Protocols created in Pangolin |
| --- | --- |
| `pangolin-udp` | UDP only (e.g. Palworld, Valheim) |
| `pangolin-tcp` | TCP only |
| `pangolin-both` or `pangolin-tcp-udp` (or both `-tcp` and `-udp`) | Separate TCP and UDP resources on the same port |
| `pangolin` (base tag only) | Uses the Default protocol setting (`both` by default) |

Subusers need `allocation.read` to view the `Pangolin Proxy` page and `allocation.update` to toggle routes or add and remove allocations.

## Development

```bash
composer install
vendor/bin/phpunit --testdox
```

The Filament UI, migrations, and Eloquent model hooks require a live Pelican panel to test.

## License

MIT. See [LICENSE](LICENSE).
