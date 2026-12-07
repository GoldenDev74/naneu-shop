#!/bin/sh
# Mise à jour automatique de Naneu Shop (VPS), même méthode que la clinique.
#
# GitHub teste puis publie l'image à chaque fusion dans main. Ce script, lancé
# toutes les 5 minutes, regarde si une nouvelle image existe ; si oui :
# sauvegarde la base, applique les migrations, redémarre l'application,
# vérifie /up, et revient à l'image précédente si le site ne répond pas.
# Aucun secret ni accès SSH à donner à GitHub : c'est le VPS qui va chercher.
#
# Installation (une fois) :
#   sudo install -m 700 mise-a-jour-auto.sh /usr/local/sbin/naneu-mise-a-jour
#   echo '*/5 * * * * root /usr/local/sbin/naneu-mise-a-jour' | sudo tee /etc/cron.d/naneu-mise-a-jour
#
# Suivi   : journalctl -t naneu-maj
# Pause   : touch ~/naneu-shop/PAUSE-MAJ   (supprimer le fichier pour reprendre)
# Figer   : NANEU_IMAGE_TAG=sha-xxxxxxx dans le .env (les mises à jour sont alors ignorées ;
#           « latest » ou l'absence de la variable laisse les mises à jour actives)

set -eu

DOSSIER_APP="${NANEU_DOSSIER_APP:-/home/felikoadk/naneu-shop}"
IMAGE="ghcr.io/goldendev74/naneu-shop:latest"
SAUVEGARDE="/usr/local/sbin/naneu-sauvegarde-base"
REFUSEE="$DOSSIER_APP/.maj-refusee"
SANTE="http://127.0.0.1:8088/up"

journal() { logger -t naneu-maj "$1"; echo "$1"; }

cd "$DOSSIER_APP"
[ -e PAUSE-MAJ ] && exit 0
# Version figée (autre que « latest ») : on ne touche à rien.
# (tr : un .env copié depuis Windows a des fins de ligne CRLF.)
tr -d '\r' < .env | grep -E '^NANEU_IMAGE_TAG=.+' | grep -qv '=latest$' && exit 0

# Une seule exécution à la fois.
exec 9>/run/naneu-maj.lock
flock -n 9 || exit 0

dc="docker compose -f docker-compose.prod.yml"

avant=$(docker image inspect -f '{{.Id}}' "$IMAGE" 2>/dev/null || echo "")
docker pull -q "$IMAGE" >/dev/null 2>&1 || { journal "GHCR injoignable, nouvel essai plus tard"; exit 0; }
apres=$(docker image inspect -f '{{.Id}}' "$IMAGE")

[ "$avant" = "$apres" ] && exit 0

# Image déjà essayée et refusée : on garde la version qui tourne.
if [ -f "$REFUSEE" ] && [ "$(cat "$REFUSEE")" = "$apres" ]; then
    [ -n "$avant" ] && docker tag "$avant" "$IMAGE"
    exit 0
fi

journal "Nouvelle image ${apres#sha256:} : mise à jour"

retour() {
    journal "ÉCHEC ($1) : retour à l'image précédente"
    echo "$apres" > "$REFUSEE"
    if [ -n "$avant" ]; then
        docker tag "$avant" "$IMAGE"
        $dc up -d --remove-orphans >/dev/null 2>&1 || true
    fi
    exit 1
}

if [ -x "$SAUVEGARDE" ]; then
    "$SAUVEGARDE" >/dev/null || retour "sauvegarde de la base"
fi

$dc run --rm -T app php artisan migrate --force >/dev/null 2>&1 || retour "migrations"
$dc up -d --remove-orphans >/dev/null 2>&1 || retour "démarrage"

essais=0
until [ "$(curl -s -o /dev/null -w '%{http_code}' "$SANTE")" = "200" ]; do
    essais=$((essais + 1))
    [ "$essais" -ge 12 ] && retour "le site ne répond pas sur /up"
    sleep 5
done

rm -f "$REFUSEE"
docker image prune -f >/dev/null 2>&1 || true
journal "Mise à jour OK (${apres#sha256:})"
