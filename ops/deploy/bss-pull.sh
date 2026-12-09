#!/bin/bash
# Automatic BSS update (owner, Dec 4 2026: "push updates yourself, like the dealer portal").
# The ONLY command GitHub's deploy key may run on the server: installed as /home/bssadmin/bin/bss-pull.sh and forced in
# bssadmin's ~/.ssh/authorized_keys (command="..."), so the key cannot open a shell or run anything else.
# Called by .github/workflows/deploy.yml after the tests pass on main. It fast-forwards /home/bssadmin/bss to origin/main,
# and REFUSES (changing nothing) when the update brings a database migration or new packages: those stay with the owner
# (migrate --pretend, then --force; composer install), then a normal git pull.
set -euo pipefail
cd "${BSS_DIR:-/home/bssadmin/bss}"

branch=$(git rev-parse --abbrev-ref HEAD)
[ "$branch" = "main" ] || { echo "STOP: the BSS is on '$branch', not main: not updated"; exit 1; }
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then echo "STOP: files were changed on the server (git status): not updated"; exit 1; fi

git fetch --quiet origin main
before=$(git rev-parse --short HEAD)
after=$(git rev-parse --short origin/main)
if [ "$before" = "$after" ]; then echo "BSS main: already up to date ($before)"; exit 0; fi

needs=$(git diff --name-only HEAD origin/main -- database/migrations composer.json composer.lock)
if [ -n "$needs" ]; then
    echo "NOT UPDATED: $before -> $after brings changes the owner runs by hand:"
    printf '  %s\n' $needs
    echo "Owner: git pull, then migrate --pretend / --force (and composer install if composer.lock changed)."
    exit 2
fi

git merge --ff-only --quiet origin/main
bash ops/deploy/lock-folders.sh || echo "warning: folders not re-locked"
echo "BSS main: $before -> $after"
git --no-pager log --oneline "$before..$after" | head -20
