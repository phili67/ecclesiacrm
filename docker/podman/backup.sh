#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

if (($# != 3)); then
    echo "Usage: bash backup.sh /chemin/instance /repertoire/sauvegardes EMPREINTE_GPG" >&2
    exit 2
fi
instance=$(realpath -e -- "$1")
destination=$(realpath -e -- "$2")
fingerprint=${3^^}
[[ -d $instance && -d $destination && $fingerprint =~ ^([0-9A-F]{40}|[0-9A-F]{64})$ ]] || {
    echo "Instance, destination ou empreinte GPG complète invalide." >&2
    exit 1
}
case "$destination/" in "$instance/"*) echo "La destination doit être extérieure à l'instance." >&2; exit 1;; esac
[[ $(podman info --format '{{.Host.Security.Rootless}}') == true ]] || {
    echo "Exécutez la sauvegarde avec le compte Podman rootless de l'instance." >&2
    exit 1
}
stack=$(awk -F= '$1 == "STACK_NAME" { n++; value=$2 } END { if (n == 1) print value; else exit 1 }' "$instance/.env")
[[ $stack =~ ^[a-z][a-z0-9_-]{0,31}$ ]] || { echo "STACK_NAME invalide." >&2; exit 1; }
gpg --batch --with-colons --fingerprint --list-keys "$fingerprint" |
    awk -F: -v f="$fingerprint" '$1 == "fpr" && $10 == f { found=1 } END { exit !found }' || {
    echo "La clé publique correspondant à cette empreinte est absente." >&2
    exit 1
}
for service in web collabora database; do
    [[ $(podman inspect --format '{{.State.Running}}' "$stack-$service") == true ]] || {
        echo "Le conteneur $stack-$service doit être actif." >&2
        exit 1
    }
done
exec 9>"$instance/.operation.lock"
flock -n 9 || { echo "Une autre opération est en cours." >&2; exit 1; }

partial=$(mktemp -d -- "$destination/.${stack}-backup.XXXXXXXX")
office_stopped=0
web_stopped=0
finish() {
    status=$?
    trap - EXIT
    if ((web_stopped)); then podman start "$stack-web" >/dev/null || status=1; fi
    if ((office_stopped)); then podman start "$stack-collabora" >/dev/null || status=1; fi
    if [[ -d $partial ]]; then
        rm -f -- "$partial/files.tar.gpg" "$partial/database.sql.gpg" "$partial/SHA256SUMS"
        rmdir -- "$partial" || status=1
    fi
    if ((status != 0)); then echo "Échec de sauvegarde ou de redémarrage : vérifiez les conteneurs." >&2; fi
    exit "$status"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

office_stopped=1
podman stop -t 60 "$stack-collabora" >/dev/null
web_stopped=1
podman stop -t 60 "$stack-web" >/dev/null

podman exec --user root "$stack-database" \
    mariadb-dump --defaults-extra-file=/run/crm-secrets/root-client.cnf \
    --lock-all-tables --routines --events --triggers --hex-blob --databases ecclesiacrm |
    gpg --batch --yes --trust-model always --recipient "$fingerprint" --encrypt --output "$partial/database.sql.gpg"
podman unshare tar --numeric-owner --acls --xattrs -C "$instance" \
    --exclude='./.operation.lock' -cf - . |
    gpg --batch --yes --trust-model always --recipient "$fingerprint" --encrypt --output "$partial/files.tar.gpg"
(cd "$partial" && sha256sum database.sql.gpg files.tar.gpg > SHA256SUMS)
final="$destination/backup-${stack}-$(date -u +%Y%m%dT%H%M%SZ)-${partial##*.}"
mv -T -- "$partial" "$final"
echo "Sauvegarde chiffrée créée : $final"
