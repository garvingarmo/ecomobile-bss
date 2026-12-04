# The BSS updates itself (owner, Dec 4 2026)

After every push to `main`, once the tests pass (PHP 8.5, 8.3 and the MySQL migration check), GitHub Actions
(`.github/workflows/deploy.yml`) logs in to the server as **bssadmin** with a key that can run only one thing:
`/home/bssadmin/bin/bss-pull.sh` (`ops/deploy/bss-pull.sh`), a fast-forward of `/home/bssadmin/bss` to `main`.
That key cannot open a shell, run other commands or forward ports.

The pull **refuses, changing nothing,** when the update brings a database migration or a change to composer.json /
composer.lock. The run then fails with "NOT UPDATED ... brings changes the owner runs by hand", and the owner does it as
before: `git pull`, `migrate --pretend`, `migrate --force` (and `composer install` when packages changed).
It also refuses when files were changed on the server, or when the server is not on `main`.

## One-time setup (owner, as root on the server)

```
cd /home/bssadmin/bss && runuser -u bssadmin -- env HOME=/home/bssadmin git pull --ff-only
install -d -o bssadmin -g bssadmin -m 700 /home/bssadmin/bin
install -o bssadmin -g bssadmin -m 700 /home/bssadmin/bss/ops/deploy/bss-pull.sh /home/bssadmin/bin/bss-pull.sh
ssh-keygen -t ed25519 -N '' -C github-bss-deploy -f /root/bss-deploy
install -d -o bssadmin -g bssadmin -m 700 /home/bssadmin/.ssh
echo "command=\"/home/bssadmin/bin/bss-pull.sh\",no-port-forwarding,no-agent-forwarding,no-X11-forwarding,no-pty $(cat /root/bss-deploy.pub)" >> /home/bssadmin/.ssh/authorized_keys
chown bssadmin:bssadmin /home/bssadmin/.ssh/authorized_keys && chmod 600 /home/bssadmin/.ssh/authorized_keys
```

bssadmin needs SSH access: WHM > Manage Shell Access > bssadmin: jailed or normal shell (the forced command still
limits the key to the pull script).

Then on GitHub: `garvingarmo/ecomobile-bss` > Settings > Secrets and variables > Actions > New repository secret.
Host, port and host key are the same server as the dealer portal's likeprod secrets:

| Secret | Value |
|---|---|
| `BSS_SSH_HOST` | the server's name or IP (same as `LIKEPROD_SSH_HOST`) |
| `BSS_SSH_PORT` | the SSH port (same as `LIKEPROD_SSH_PORT`) |
| `BSS_SSH_KNOWN_HOSTS` | the server's host key line (same as `LIKEPROD_SSH_KNOWN_HOSTS`) |
| `BSS_SSH_KEY` | the private key: `cat /root/bss-deploy` (all lines, BEGIN to END), pasted into GitHub only |

Then delete the private key from the server: `shred -u /root/bss-deploy` (the `.pub` half can stay).

Test: GitHub > Actions > Deploy BSS > Run workflow. The log ends with `BSS main: <old> -> <new>` or
`already up to date`.

## If a run fails

- `NOT UPDATED ... brings changes the owner runs by hand`: expected for an update with a migration; the owner runs it.
- `Permission denied (publickey)`: the authorized_keys line, or bssadmin has no SSH access (WHM > Manage Shell Access).
- `Connection timed out`: the server's firewall does not let GitHub reach the SSH port.
- `files were changed on the server`: `git status` in /home/bssadmin/bss; put them back, then the next push.
- To stop it: delete the `BSS_SSH_KEY` secret, or remove the line from `/home/bssadmin/.ssh/authorized_keys`.
