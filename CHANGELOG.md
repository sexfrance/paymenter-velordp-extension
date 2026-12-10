# Changelog

All notable changes to the VeloRDP extension for Paymenter. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-10

First release.

### Added

- Server extension for Paymenter v1: create (order paid from your VeloRDP
  balance), suspend and unsuspend (stop and start), terminate (delete) and
  upgrade (bigger plan or custom size).
- Renewals: a paid renewal invoice extends the server by the plan's term, in a
  queued job. The invoice that paid for the order is never counted twice.
- Idempotency keys made from the Paymenter service id (and invoice id) on every
  order, renewal and upgrade, so retries never charge twice.
- Server settings with Test connection; product settings with the plan and OS
  loaded from the live VeloRDP catalogue, prepaid terms or pay as you go, and
  custom build sizes.
- Checkout fields: operating system (only those the plan's line can run) and
  an optional hostname.
- Config options for extra IPv4 addresses, port blocks, NVMe, traffic, backup
  slots, unmetered traffic, managed support and custom sizes.
- Plans longer than 12 months paid as an order plus 12-month extensions once
  the server is active.
- White-label "Server" tab on the client's service page: status, IP address,
  SSH port, OS, resources, root password after a reinstall, Start, Stop,
  Restart and Reinstall (run in a queued job).
- Signed webhook endpoint (HMAC-SHA256, five-minute window, duplicate events
  skipped) that links new servers and records suspensions, deletions and a
  low balance; a queued sync covers the first hour when no webhook is set up.
- Logging with the `[VeloRDP]` prefix, without the token and with root
  passwords masked.
- PHPUnit tests, PHPStan level 5 and `php -l` on PHP 8.2 to 8.4 in CI.
