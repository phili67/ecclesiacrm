#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

if (($# != 3)); then
    echo "Usage: bash restore.sh /chemin/sauvegarde /chemin/nouvelle-instance nouveau-stack-name" >&2
    exit 2
fi
backup=$(realpath -e -- "$1")
parent=$(realpath -e -- "$(dirname -- "$2")")
instance="$parent/$(basename -- "$2")"
stack=$3
[[ -d $backup && ! -e $instance && ! -L $instance && $stack =~ ^[a-z][a-z0-9_-]{0,31}$ ]] || {
    echo "Sauvegarde, nouvelle instance ou nom de stack invalide." >&2
    exit 1
}
[[ $(podman info --format '{{.Host.Security.Rootless}}') == true ]] || {
    echo "Exécutez la restauration avec un compte Podman rootless." >&2
    exit 1
}
for service in web collabora database proxy; do
    if podman container exists "$stack-$service"; then
        echo "Le conteneur $stack-$service existe déjà." >&2
        exit 1
    fi
done
for volume in database caddy-data caddy-config; do
    if podman volume exists "$stack-$volume"; then
        echo "Le volume $stack-$volume existe déjà." >&2
        exit 1
    fi
done

# Test both encrypted streams before creating the target or importing SQL.
gpg --batch --decrypt "$backup/files.tar.gpg" >/dev/null
gpg --batch --decrypt "$backup/database.sql.gpg" >/dev/null
mkdir -m 700 -- "$instance"
gpg --batch --decrypt "$backup/files.tar.gpg" |
    podman unshare tar --numeric-owner --acls --xattrs -C "$instance" -xf -
[[ -f $instance/compose.yaml && -f $instance/.env && -f $instance/secrets/root-client.cnf ]] || {
    echo "Sauvegarde incomplète dans $instance." >&2
    exit 1
}
[[ $(awk -F= '$1 == "STACK_NAME" { n++ } END { print n+0 }' "$instance/.env") == 1 ]] || {
    echo "STACK_NAME absent ou multiple dans la sauvegarde." >&2
    exit 1
}
sed -i "s/^STACK_NAME=.*/STACK_NAME=$stack/" "$instance/.env"
exec 9>"$instance/.operation.lock"
flock -n 9 || { echo "Une autre opération est en cours." >&2; exit 1; }

database_started=0
finish() {
    status=$?
    trap - EXIT
    if ((database_started)) && podman container exists "$stack-database"; then
        podman stop -t 60 "$stack-database" >/dev/null || status=1
    fi
    if ((status != 0)); then
        echo "Restauration incomplète ; ne démarrez pas l'application. Instance : $instance" >&2
        echo "Le volume $stack-database peut contenir un import partiel." >&2
    fi
    exit "$status"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
cd "$instance"
database_started=1
podman-compose --in-pod false -p "$stack" -f compose.yaml up -d database
ready=0
for ((attempt=0; attempt<90; attempt++)); do
    if podman exec --user root "$stack-database" \
        mariadb-admin --defaults-extra-file=/run/crm-secrets/root-client.cnf ping --silent >/dev/null 2>&1; then
        ready=1
        break
    fi
    sleep 2
done
((ready)) || { echo "MariaDB n'est pas prêt ; consultez ses logs." >&2; exit 1; }
gpg --batch --decrypt "$backup/database.sql.gpg" |
    podman exec -i --user root "$stack-database" mariadb --defaults-extra-file=/run/crm-secrets/root-client.cnf
echo "Restauration importée dans $instance. MariaDB sera arrêtée."
echo "Avant tout démarrage, isolez l'instance et vérifiez ses domaines et ports."
