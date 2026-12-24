#!/bin/bash
# Dodaje preusmjerenje na vrh .htaccess starog sajta. Nista drugo ne dira i cuva kopiju.
set -e
F="${1:-/home/koteksba/public_html}/.htaccess"
D="$(cd "$(dirname "$0")" && pwd)"
[ -d "$(dirname "$F")" ] || exit 0
[ -f "$F" ] || : > "$F"
[ -f "$F-prije-preusmjerenja" ] || cp -p "$F" "$F-prije-preusmjerenja"
T="$F.novi"
cat "$D/preusmjerenje.txt" > "$T"
sed '/^# KOTEKS PREUSMJERENJE POCETAK/,/^# KOTEKS PREUSMJERENJE KRAJ/d' "$F" >> "$T"
chmod 644 "$T"
mv -f "$T" "$F"
