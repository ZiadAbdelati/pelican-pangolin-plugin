# Pangolin Sync

A [Pelican Panel](https://pelican.dev) plugin that gives tagged game servers a sidebar page to claim a subdomain (and public port) and automatically manages the corresponding raw TCP/UDP public resources and targets through the [Pangolin](https://pangolin.net) Integration API.

Designed for non-HTTP game servers such as Palworld, Valheim, Factorio, Terraria, Satisfactory, Rust, and similar titles running behind Pangolin + Newt.

## Features

- **Egg-tag gated sidebar menu**: Tag eggs in Pelican (e.g. `pangolin`, `pangolin-udp`, `pangolin-tcp`, `pangolin-both`) to automatically enable **Pangolin Proxy** in the server sidebar and pick TCP/UDP without user intervention.
- **Automatic Pangolin API reconciliation**: Creates, updates, and deletes Pangolin raw TCP/UDP public resources and targets via the Integration API (`/v1/org/{orgId}/public-resource` and `/v1/public-resource/{resourceId}/target`).
- **Automatic sync on server changes**: Updates Pangolin whenever a subdomain or proxy port changes, a server's primary allocation IP or port changes, a server moves to another node, an egg's tags change, or a server is deleted.
- **Smart port defaults**: Public `proxyPort` defaults to the server's primary allocation port, with an optional override field for admins and owners.
- **Per-node Site ID overrides**: Configure one default Pangolin Site ID plus optional per-node overrides if your Pelican nodes sit behind different Newt tunnels.
- **Self-healing**: If a Pangolin resource or target is removed outside Pelican (`404`), the next sync recreates it automatically. Sync status and errors are surfaced directly in the UI.

## How Pangolin raw TCP/UDP works with subdomains

Unlike HTTP or Minecraft (Gate), raw UDP and TCP game traffic does not carry a hostname header. In Pangolin, raw TCP/UDP resources bind to a public `proxyPort` on your Pangolin server and forward traffic through your Newt site to `<allocation_ip>:<allocation_port>`.

To let players connect with a friendly address such as `palworld.play.example.com:8211`:

1. Create a wildcard DNS `A` (and/or `AAAA`) record pointing `*.play.example.com` to your Pangolin server's public IP.
2. Set **Domain suffix** to `.play.example.com` in plugin settings.
3. Ensure your Pangolin VPS firewall and Traefik/Gerbil entrypoints allow the game ports you expose.

## Requirements

- Pelican Panel (Filament v4).
- Pangolin with the **Integration API** and **raw TCP/UDP resources** enabled in `config/config.yml`:
  ```yaml
  flags:
    enable_integration_api: true
    allow_raw_resources: true
  ```
- A Pangolin Organization or Root API key (generated in Pangolin under **Organization → API Keys** or **Server Admin → API Keys**).
- At least one Pangolin Site (Newt/WireGuard) able to reach your Pelican node allocation IPs.

## Installation

### Manual

Pelican requires the plugin folder name to match `id` in `plugin.json` (`pangolin-sync`).

1. Clone this repository into a folder named `pangolin-sync` inside your panel's `plugins` directory:
   ```bash
   cd /var/www/pelican/plugins
   git clone https://github.com/ZiadAbdelati/pelican-pangolin-plugin.git pangolin-sync
   ```
2. Install the plugin and run its migration:
   ```bash
   php artisan p:plugin:install   # select "pangolin-sync"
   ```

## Configuration

Open **Admin → Plugins → Pangolin Sync → Settings**.

| Setting | Env var | Example | Meaning |
| --- | --- | --- | --- |
| Pangolin Integration API URL | `PANGOLIN_API_URL` | `https://api.example.com` | Base URL of your Pangolin Integration API (`/v1` is appended automatically if omitted). |
| Pangolin API key | `PANGOLIN_API_KEY` | `...` | Bearer token for the Integration API. |
| Organization ID | `PANGOLIN_ORG_ID` | `my-org` | Pangolin `orgId`. |
| Default Pangolin Site ID | `PANGOLIN_SITE_ID` | `1` | Numeric ID of the default Pangolin Site reaching your Pelican nodes. |
| Per-node Site ID overrides | `PANGOLIN_NODE_SITE_MAP` | `2:5,3:8` | Optional mapping of Pelican Node ID → Pangolin Site ID. |
| Domain suffix | `PANGOLIN_DOMAIN_SUFFIX` | `.play.example.com` | Appended to each subdomain for the copyable connect address. |
| Egg tag | `PANGOLIN_EGG_TAG` | `pangolin` | Base Pelican egg tag that enables the sidebar menu. Leave blank to enable for all eggs. |
| Default protocol | `PANGOLIN_DEFAULT_PROTOCOL` | `both` | Protocol(s) used when an egg has only the base tag (`both`, `udp`, or `tcp`). |

Saving settings tests connectivity against Pangolin (`GET /v1/org/{orgId}/sites`) and resyncs all existing subdomains.

## Egg Tags

Add one of the following tags to any Egg in **Admin → Eggs** (assuming the default egg tag `pangolin`):

| Egg tag | Pangolin resources created | Example games |
| --- | --- | --- |
| `pangolin-udp` | UDP only | Palworld, Factorio, Rust, Enshrouded |
| `pangolin-tcp` | TCP only | Terraria, Vintage Story, Minecraft |
| `pangolin-both` (or both `pangolin-tcp` + `pangolin-udp`) | TCP + UDP on the same port | Valheim, Satisfactory |
| `pangolin` | Uses **Default protocol** (defaults to TCP + UDP) | Any game — zero extra setup |

If you change the **Egg tag** setting (for example to `proxy`), the protocol suffixes follow automatically (`proxy-udp`, `proxy-tcp`, `proxy-both`).

## Usage

- **Server owner / subuser**: Open **Pangolin Proxy** in the server sidebar (visible on servers whose egg has a matching tag), enter a subdomain (e.g. `palworld`), optionally override the public proxy port, and save. Subusers need `allocation.read` to view and `allocation.update` to modify.
- **Admin**: Open any server in the admin panel and manage its entry in the **Pangolin Proxy** relation manager.

Servers with wildcard allocation IPs (`0.0.0.0` or `::`) cannot be targeted by Pangolin and cannot create new entries, though existing entries remain visible so they can be removed.

## Development

Unit tests cover egg tag resolution, node-to-site mapping, endpoint formatting, the Pangolin API client, and the resource reconciler:

```bash
composer install
vendor/bin/phpunit
```

The Filament UI, migrations, and Eloquent event hooks require a live Pelican panel to test.

## License

MIT. See [LICENSE](LICENSE).
