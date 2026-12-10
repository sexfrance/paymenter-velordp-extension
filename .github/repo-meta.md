# Repository metadata

Settings to enter on GitHub (Settings > General, and the "About" box on the
repository page) when the repository is published. Not used by the code.

## Name

paymenter-velordp-extension

## Description (340 of 350 characters)

Paymenter extension for VeloRDP: resell KVM VPS, LXC containers and Premium VDS from your own Paymenter billing panel. Servers are created, renewed and upgraded through the VeloRDP API, paid from your balance at your reseller discount. Client area with power, reinstall and root password, signed webhooks and safe retries. Open source, MIT.

## Website

https://velordp.cloud/dashboard/reseller

## Topics (20 of 20)

paymenter, paymenter-extension, billing, billing-panel, vps, vps-reseller,
reseller, reseller-hosting, hosting, kvm, lxc, proxmox, proxmox-reseller, vds,
white-label, provisioning, laravel, php, cloud-hosting, velordp

## Apply with gh

```bash
gh repo edit sexfrance/paymenter-velordp-extension \
  --description "Paymenter extension for VeloRDP: resell KVM VPS, LXC containers and Premium VDS from your own Paymenter billing panel. Servers are created, renewed and upgraded through the VeloRDP API, paid from your balance at your reseller discount. Client area with power, reinstall and root password, signed webhooks and safe retries. Open source, MIT." \
  --homepage "https://velordp.cloud/dashboard/reseller" \
  --add-topic paymenter,paymenter-extension,billing,billing-panel,vps,vps-reseller,reseller,reseller-hosting,hosting,kvm \
  --add-topic lxc,proxmox,proxmox-reseller,vds,white-label,provisioning,laravel,php,cloud-hosting,velordp
```

## Release

Tag `v1.0.0` and attach a zip of `extensions/` only (`git archive` leaves the
tests, stubs and CI out, see `.gitattributes`):

```bash
git archive --format=zip --prefix=paymenter-velordp-extension/ -o paymenter-velordp-extension-1.0.0.zip v1.0.0
```

## Other settings

- Features: Issues on, Discussions optional, Wiki off, Projects off.
- Pull requests: allow squash merging; delete head branches automatically.
- Branch protection on `main`: require the CI checks to pass.
