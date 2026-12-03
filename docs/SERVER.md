# Server notes (GoDaddy VPS, until the move to Google Cloud)

No secrets in this file. Every server command is run by the owner.

## The machine

- AlmaLinux 9.9, cPanel / WHM 138. Data centre: Phoenix, Arizona.
- PHP: ea-php85 (8.5.13) for every site (portal, likeprod, oldportal; the BSS too). ea-php84 (8.4.28) is installed
  and unused. Leftover ea-php81/82/83 folders were removed on Dec 3 2026 (backup `/root/ea-php81-83-leftovers-20261203.tgz`).
- PWG accepts API calls from this server's IP (registered); the server's firewall allows outgoing port 22712.

## Redis (installed Dec 3 2026)

- Package `redis` 6.2 from AlmaLinux AppStream, service `redis` (enabled at boot).
- Listens on `127.0.0.1:6379` and `[::1]:6379` only. Password required; `maxmemory 256mb`, `maxmemory-policy noeviction`
  (queued jobs are never dropped).
- Settings: `/etc/redis/redis.conf` = the package's original (`/etc/redis/redis.conf.orig`) plus one block headed
  `# EcoMobile BSS (Dec 2026)`.
- The password lives only in `/root/bss-redis.secret` (root, mode 600) and in Redis's settings. The BSS install copies it
  into the BSS `.env` on the server; it is never printed or pasted.
- Check: `REDISCLI_AUTH="$(cat /root/bss-redis.secret)" redis-cli ping` → `PONG`.
- The BSS uses the Predis library (no PHP extension added to cPanel's PHP).
