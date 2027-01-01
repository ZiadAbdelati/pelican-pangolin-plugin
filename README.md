# Pangolin Sync for Pelican Panel

A [Pelican Panel](https://pelican.dev/) plugin that automatically exposes game server allocations through [Pangolin](https://pangolin.net/) raw TCP/UDP public resources using the Pangolin Integration API.

Designed for non-HTTP game servers such as **Palworld**, **Valheim**, **Factorio**, **Satisfactory**, and **Terraria** where players connect with `yourdomain.com:<port>`.

## How it works

1. **Tag your game eggs** in Pelican with `pangolin` (or `pangolin-udp`, `pangolin-tcp`, `pangolin-both`) so protocol selection is 100% automatic.
2. **Primary allocation auto-sync:** Whenever a server uses a tagged egg, the plugin automatically creates a Pangolin raw TCP and/or UDP public resource matching the server's primary allocation port and forwards it over your Pangolin Site (Newt) tunnel to the server's internal IP and port.
3. **Server sidebar (`Pangolin Proxy`):** Displays the copyable `yourdomain.com:<port>` connect address, active protocols, sync status, an **Enabled** toggle (turning it off deletes the Pangolin resource to free the port while keeping the toggle state saved), and an **Add allocation** button to expose any additional allocations assigned to the server.
4. **Automatic lifecycle sync:** Keeps Pangolin in sync when allocations change IP/port, are unassigned/deleted, servers switch primary allocation/node/egg/name, egg tags change, or servers are deleted.

## Prerequisites on your Pangolin instance

1. **Integration API & raw resources enabled** in your Pangolin `config.yml`:
   ```yaml
   flags:
     enable_integration_api: true
     allow_raw_resources: true
   ```
2. **An Integration API key** (Organization or Root key) created in Pangolin, plus your **Organization ID (`orgId`)** and **Site ID (`siteId`)**.
3. **DNS record:** Point your public domain (e.g. `play.example.com` or `example.com`) `A` record to your Pangolin server IP.
4. **Pre-allocated game ports in Gerbil & Traefik:** Because Traefik cannot open brand-new listening entrypoints dynamically at runtime, expose a pool of game ports matching your Pelican allocations once:
   - In `docker-compose.yml` under `gerbil` `ports:` (TCP and UDP can share the same port range):
     ```yaml
     ports:
       - 51820:51820/udp # Site tunnels (Newt)
       - 21820:21820/udp # Client tunnels
       - 443:443
       - 80:80
       - 7000-7020:7000-7020/tcp
       - 7000-7020:7000-7020/udp
     ```
   - In `config/traefik/traefik_config.yml` under `entryPoints:`, add `tcp-<port>` and `udp-<port>` entries for each port in the pool:
     ```yaml
     entryPoints:
       tcp-7000:
         address: ":7000/tcp"
       udp-7000:
         address: ":7000/udp"
       # ... through 7020
     ```
   - Open the port range on your VPS firewall (e.g., `sudo ufw allow 7000:7020/tcp && sudo ufw allow 7000:7020/udp`) and restart the Pangolin stack.

## Egg tags & automatic protocol selection

Set the base egg tag in plugin settings (default: `pangolin`). Add one of these tags to any Pelican Egg:

| Egg tag | Protocols created in Pangolin |
| --- | --- |
| `pangolin-udp` | UDP only (e.g. Palworld, Valheim) |
| `pangolin-tcp` | TCP only |
| `pangolin-both` or `pangolin-tcp-udp` (or both `-tcp` and `-udp`) | Separate TCP and UDP resources on the same port |
| `pangolin` (base tag only) | Falls back to **Default protocol** setting (default: `TCP + UDP`) |

Leave the **Egg tag** setting blank to enable Pangolin Proxy for all eggs.

## Installation

Install directly from Pelican Panel (**Admin -> Plugins -> Install** using the release zip `pangolin-sync.zip`), or clone/extract into `plugins/pangolin-sync` and run migrations via Pelican's plugin installer.

Then open **Admin -> Plugins -> Pangolin Sync -> Settings** and configure:

- **Pangolin Integration API URL** (e.g. `https://api.example.com`)
- **Pangolin API key** (Bearer token)
- **Organization ID** (`orgId`)
- **Default Pangolin Site ID** (and optional per-node `Node ID -> Site ID` overrides)
- **Public domain** (e.g. `play.example.com` or `example.com`)
- **Egg tag** (default `pangolin`) & **Default protocol**

Saving settings tests the Pangolin API connection, automatically provisions primary allocation routes for existing tagged servers, and syncs all active routes.

## Testing

```bash
composer install
vendor/bin/phpunit --testdox
```
