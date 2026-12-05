#!/usr/bin/env bash
# Ticket 1 : 10 utilisateurs tentent de s'inscrire EN MÊME TEMPS au même événement.
# Usage (Git Bash ou WSL, stack démarrée) : bash scripts/concurrence.sh [id_evenement]
# Par défaut l'événement 3 = « Atelier réparation vélo », jauge 3.
# Attendu : autant de 201 que de places restantes, des 409 pour les autres, jamais de surréservation.
set -euo pipefail
API=${API:-http://localhost:8000}
EVENT_ID=${1:-3}
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
token() { sed -E 's/.*"token":"([^"]+)".*/\1/'; }

echo "0) Création des comptes user1..user10 (idempotent)"
docker compose exec -T api php bin/console app:seed > /dev/null

echo "1) Connexion de user1..user10"
for i in $(seq 1 10); do
  curl -s -X POST "$API/api/login" -H 'Content-Type: application/json' \
    -d "{\"email\":\"user$i@eventflow.test\",\"password\":\"password\"}" | token > "$TMP/token$i"
done
grep -q '^eyJ' "$TMP/token1" || { echo "Échec de connexion : $(cat "$TMP/token1")"; exit 1; }

ADMIN=$(curl -s -X POST "$API/api/login" -H 'Content-Type: application/json' \
  -d '{"email":"admin@eventflow.test","password":"password"}' | token)
places() { curl -s "$API/api/events/$EVENT_ID" -H "Authorization: Bearer $ADMIN" | sed -E 's/.*"remainingPlaces":([0-9]+).*/\1/'; }

echo "2) Places restantes avant : $(places)"
echo "3) 10 inscriptions lancées en parallèle sur /api/events/$EVENT_ID"
seq 1 10 | xargs -P 10 -I{} sh -c "curl -s -o /dev/null -w '%{http_code}\n' -X POST '$API/api/registrations' \
  -H \"Authorization: Bearer \$(cat '$TMP/token{}')\" -H 'Content-Type: application/ld+json' \
  -d '{\"event\":\"/api/events/$EVENT_ID\"}'" | sort | uniq -c
echo "4) Places restantes après : $(places)"
