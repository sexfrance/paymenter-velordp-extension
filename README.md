<p align="center"><img src="assets/banner.png" alt="Paymenter extension: Resell VeloRDP VPS from your own Paymenter" width="100%"></p>

# VeloRDP extension for Paymenter: resell KVM VPS, LXC and VDS

A free, open-source [Paymenter](https://paymenter.org) server extension for
[VeloRDP](https://velordp.cloud). Sell VeloRDP KVM VPS, LXC containers and
Premium VDS from your own Paymenter, under your own brand and prices. When a
client pays you, the extension orders, renews or upgrades their server through
the VeloRDP API, paid from your VeloRDP balance at your reseller discount. Your
clients get start, stop, restart and reinstall on their service page, and never
see VeloRDP or your cost.

A **Paymenter VPS reseller extension** and **Proxmox reseller** setup without
running hypervisors yourself: VeloRDP runs the KVM and LXC hosts and the
network, you run the shop.

[CI](.github/workflows/ci.yml) · [Changelog](CHANGELOG.md) · [VeloRDP API docs](https://velordp.cloud/docs/api) · MIT licence

## What it does

| Paymenter event | What happens on VeloRDP |
| --- | --- |
| Service created (first invoice paid) | Orders the plan with the client's OS, hostname and add-ons, paid from your balance. Labels the server "Paymenter #&lt;service id&gt; &lt;client name&gt;" in your VeloRDP dashboard. |
| Renewal invoice paid | Extends the server by the plan's term (a queued job, retried safely). |
| Upgrade | Upgrades the server to the new plan (or custom size), prorated, from your balance. |
| Suspend / Unsuspend | Stops / starts the server. |
| Terminate | Deletes the server. |
| Service page ("Server" tab) | Status, IP address, SSH port, OS, resources, root password after a reinstall (Show and Copy), Start / Stop / Restart, Reinstall with an OS picker. |
| Checkout | The client picks the OS (only the ones the plan's line can run) and, if they like, a hostname. |
| Test connection | Checks the token, that your account is an approved reseller, and that your balance is not paused. |

Also included:

- **Safe retries.** Every order, renewal and upgrade carries an idempotency key
  made from the Paymenter service id (and the invoice id for renewals), so a
  retried job or a double payment notification never charges you twice.
- **Webhook endpoint** (`/extensions/velordp/webhook`): links new servers to
  their services as soon as they are ready, and records suspensions,
  deletions and a low balance in the Paymenter log. Every delivery's HMAC
  signature is checked. Without it, a queued job checks every two minutes for
  the first hour after an order.
- **Reinstalls run in a queued job**, so the client's browser never waits for
  the rebuild; the new root password is stored encrypted on the service.
- **White label.** The client page never names VeloRDP and never shows prices.
  Errors shown to clients are neutral; the details go to the Paymenter log,
  with your token never logged and root passwords masked.

## Requirements

- Paymenter v1 (PHP 8.2 or newer, as Paymenter needs) with its queue worker
  running, as Paymenter's install guide sets up.
- A VeloRDP account approved as a reseller. Apply in your dashboard under
  [Reseller](https://velordp.cloud/dashboard/reseller); a person reads every
  application.
- An API token with these scopes: Account (read), Read servers, Power control,
  Provisioning, Billing (read), Orders & renewals. The Reseller page creates a
  token with exactly these.
- Money on your VeloRDP balance. Orders and renewals are paid from it.

## Install

1. **Copy the extension.** Put the `extensions/Servers/VeloRDP` folder into
   your Paymenter folder, so you have
   `<paymenter>/extensions/Servers/VeloRDP/VeloRDP.php`, and make sure the
   files belong to your web server user. If VeloRDP does not show up in the
   server list, run `composer dump-autoload` in the Paymenter folder.
2. **Add the server.** In the Paymenter admin go to Servers > New server and
   choose **VeloRDP**:
   - API token: your `velo_...` token (stored encrypted).
   - Webhook signing secret: from step 4; you can add it later.
   - Client label prefix: `Paymenter` unless you prefer another.
   - Save, then use **Test connection**.
3. **Create a product.** Products > New product, choose the VeloRDP server,
   then pick the **VeloRDP plan**, the **default operating system** and the
   **VeloRDP billing** mode. Add plans (prices and billing periods) as usual;
   monthly and yearly periods work.
4. **Webhook (recommended).** In your VeloRDP dashboard, Reseller > Webhooks,
   add `https://<your Paymenter>/extensions/velordp/webhook` and paste the
   signing secret it shows into the server settings (step 2). Send a test
   event: "test webhook received" appears in the Paymenter log.

### Product settings

| Setting | What it is |
| --- | --- |
| VeloRDP plan | The plan this product sells, such as `kvm-basic`. The `*-custom` entries are slider-built servers: set Custom size. |
| Default operating system | Preselected at checkout. |
| VeloRDP billing | **Prepay the same term** (default): VeloRDP is paid for the plan's term and extended when your client pays a renewal. **Pay as you go**: VeloRDP charges your balance by the hour while the server exists; renewals do nothing on VeloRDP. |
| Custom size | Custom plans only: `vCPU,RAM GB,storage GB`, for example `2,4,50`. Config options with the environment variables `vcpu`, `ramGb` and `storageGb` override it. |

### Config options (add-ons)

Create config options in Paymenter and set their **environment variable** as
below; the option value's environment variable (or its name) is the amount.
Names are matched loosely ("ipv4", "extra_ipv4" and "dedicatedIpv4" all work).

| Environment variable | Value | Applies to |
| --- | --- | --- |
| `os` | Image id, e.g. `debian-12` (the checkout picker sets it already) | All servers |
| `dedicatedIpv4` | Extra IPv4 addresses | KVM, LXC, VDS, OpenClaw |
| `extraPortBlocks` | Blocks of 10 more ports | LXC on the shared IPv4 |
| `extraNvmeGb` | Extra NVMe in GB (steps of 10) | All servers |
| `extraTrafficTb` | Extra traffic in TB | KVM, LXC, OpenClaw |
| `backupSlots` | Extra backup slots | All servers |
| `unmeteredTraffic` | `1` for unmetered bandwidth | KVM, LXC, OpenClaw |
| `managedSupport` | `1` for managed support | All servers |
| `vcpu`, `ramGb`, `storageGb` | Size of a custom build | `*-custom` plans |

## How billing works

- Each order, renewal and upgrade is paid from your VeloRDP balance at your
  reseller discount, when Paymenter runs it. What your client pays you is up
  to you.
- Terms: monthly plans of 1 to 12 months and yearly plans map to the same
  VeloRDP term. A plan longer than 12 months orders 12 and pays the rest in
  12-month extensions once the server is active (VeloRDP sells at most 12
  months at a time). Daily, weekly, free and one-time plans need "Pay as you
  go".
- The invoice that pays for the order never extends the server again: only
  invoices made after the server was ordered count as renewals.
- **Suspending stops the server but does not pause VeloRDP billing.** The
  server stays paid until its VeloRDP term ends, so an unsuspended client is
  back at once. Terminating deletes the server on VeloRDP.
- A server whose VeloRDP term ends without a renewal is suspended by VeloRDP
  itself. Extend it in your VeloRDP dashboard, or it starts again when the
  client's renewal is paid.
- When your balance is too low, the job fails with VeloRDP's message (for
  example "Your balance is €3.20, which does not cover €9.00"), nothing is
  charged, and a note is left on the service. Renewals are tried three times
  over ten minutes with the same idempotency key.

## Root password and console

The VeloRDP API does not hand out a new server's first root password: VeloRDP
e-mails it to you and shows it in your VeloRDP dashboard. A **reinstall** from
the client's service page sets a new password, which the extension stores
encrypted and shows to the client.

There is no browser console (VNC/noVNC) link: the VeloRDP API does not offer
one yet.

## Where to look when something goes wrong

- **Paymenter log** (`storage/logs/laravel.log`): every action is logged with
  a `[VeloRDP]` prefix. API calls are logged at debug level, without the
  token and with root passwords masked.
- **Service properties** (admin service page): the VeloRDP server and order
  ids, and a "VeloRDP note" when something needs your attention.
- **"not an approved reseller"**: your application is still being reviewed,
  or the token belongs to another account.
- **"insufficient_scope"**: create a new token on the Reseller page; it
  selects the right scopes.
- **Failed jobs**: `php artisan queue:failed` lists renewals that could not be
  paid; top up and extend the server in your VeloRDP dashboard.

Known limits: Paymenter has no hook for one-off admin e-mails, so
suspensions and a low balance are written to the log (VeloRDP can also tell
you on Discord or in the dashboard bell: Settings > Notifications).
Add-ons cannot be changed after the order through the API yet.

## Screenshots

_Placeholders, to be added before the marketplace listing:_

1. `docs/screenshots/server-settings.png`: the VeloRDP server settings with Test connection.
2. `docs/screenshots/product-settings.png`: the product settings with the plan and OS lists.
3. `docs/screenshots/client-tab.png`: the client's Server tab with status, password and power buttons.

## Development

```bash
composer install
composer test      # PHPUnit: request building, signatures, order mapping, terms, class loading
composer analyse   # PHPStan level 5 (Paymenter and Laravel are stubbed in stubs/paymenter.php)
composer lint      # php -l on every file
```

<p align="center"><img src="assets/demo.png" alt="paymenter-velordp-extension example" width="90%"></p>

CI runs `php -l` and PHPUnit on PHP 8.2, 8.3 and 8.4, and PHPStan.

Layout:

```
extensions/Servers/VeloRDP/
  VeloRDP.php                  the extension (settings, lifecycle, client tab, webhook, renewals)
  routes.php                   webhook and client form routes
  Jobs/                        sync after an order, renewals, reinstalls
  Support/                     API client, order mapping, webhook check (no Laravel needed)
  resources/views/server.blade.php
```

## Support

Questions about the extension or your reseller account: open an issue here,
or write to support@velordp.cloud and a person on the VeloRDP team answers.

## Licence

MIT, see [LICENSE](LICENSE).
