#!/bin/bash
# Keeps the BSS's files private from the server's other users (owner, Dec 9 2026): every top-level folder except public/
# (the web server reads only public/, through public_html) and the git history are bssadmin-only (750); top-level files
# lose "others" access; .env stays 600. Run after every update (ops/deploy/bss-pull.sh) and after a manual git pull.
# Safe to run any time; changes only permissions, never contents. Must run as bssadmin (the owner of the files) or root.
set -euo pipefail
cd "${BSS_DIR:-/home/bssadmin/bss}"
for d in */ .git/; do
    [ -d "$d" ] || continue
    [ "$d" = "public/" ] && continue
    chmod 750 "$d"
done
find . -maxdepth 1 -type f ! -name .env -exec chmod o-rwx {} +
[ -f .env ] && chmod 600 .env
echo "Folders locked (public/ left open for the web server)."
