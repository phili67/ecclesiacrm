#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

if (($# != 2)); then
    echo "Usage: bash prepare.sh /chemin/nouvelle-instance /chemin/distribution.tar.gz" >&2
    exit 2
fi

source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
archive=$(realpath -e -- "$2")
parent=$(realpath -e -- "$(dirname -- "$1")")
instance="$parent/$(basename -- "$1")"
[[ -f $archive && ! -e $instance && ! -L $instance ]] || {
    echo "L'archive doit exister et le répertoire cible ne doit pas exister." >&2
    exit 1
}
[[ $(podman info --format '{{.Host.Security.Rootless}}') == true ]] || {
    echo "Utilisez un compte Podman rootless dédié, pas root." >&2
    exit 1
}

mkdir -m 700 -- "$instance"
cp -a -- "$source_dir/." "$instance/"
chmod 700 -- "$instance"
cp -- "$instance/sample.env" "$instance/.env"
mkdir -m 755 -- "$instance/app"
tar -xzf "$archive" --no-same-owner --same-permissions --strip-components=1 -C "$instance/app"
[[ -f $instance/app/vendor/autoload.php && -f $instance/app/Include/Config.php.example &&
   ! -e $instance/app/Include/Config.php ]] || {
    echo "Distribution invalide ou déjà configurée. Instance incomplète : $instance" >&2
    exit 1
}

for dir in Include Images private public data tmp_attach logs; do
    [[ -d $instance/app/$dir && ! -L $instance/app/$dir ]] || {
        echo "Répertoire applicatif absent ou symbolique : $dir" >&2
        exit 1
    }
    podman unshare chown -R 33:33 "$instance/app/$dir"
    podman unshare chmod -R u+rwX "$instance/app/$dir"
done

mkdir -m 700 -- "$instance/secrets"
root_password=$(openssl rand -hex 32)
user_password=$(openssl rand -hex 32)
printf '%s' "$root_password" > "$instance/secrets/root-password"
printf '%s' "$user_password" > "$instance/secrets/user-password"
printf '[client]\nuser=root\npassword=%s\n' "$root_password" > "$instance/secrets/root-client.cnf"
unset root_password user_password
echo "Instance préparée : $instance"
echo "Configurez .env, les images et le pare-feu avant de démarrer. Consultez README.md."
