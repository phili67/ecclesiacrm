# EcclesiaCRM avec Podman rootless

Cette configuration est indépendante de `docker/docker-compose.yml`, réservé au développement.
Elle comprend Apache/PHP, MariaDB, Collabora et Caddy. Seul Caddy est publié sur
`127.0.0.1`; deux sockets systemd de l'hôte relaient les ports publics 80 et 443.
MariaDB n'est pas publiée. Les conteneurs n'utilisent ni le réseau ni le PID de l'hôte,
ni `privileged`, ni `SYS_ADMIN`.

**Limite importante de confidentialité :** le CRM actuel produit des URL directes vers
certains fichiers sous `private/` et des aperçus sous `Images/tmp/`. Ces URL ne garantissent
pas une autorisation par utilisateur. Conformément au périmètre choisi, cette configuration
ne modifie pas le CRM et ne prétend pas résoudre ce problème. En attendant une correction
applicative, ne l'utilisez qu'avec un réseau et des utilisateurs de confiance ; un accès
HTTPS public ouvert à tous n'offre pas une isolation satisfaisante des fichiers privés.

## 1. Prérequis

- Ubuntu 26.04, Podman, `podman-compose`, `uidmap`, `slirp4netns` ou `pasta`, GnuPG,
  OpenSSL, GNU tar et `flock`. Utiliser un compte **dédié non root**, avec plages
  `/etc/subuid` et `/etc/subgid` et une session systemd utilisateur.
- Deux noms DNS distincts, par exemple `crm.example.com` et `office.example.com`,
  pointant vers le serveur. Les exemples de sockets sont **IPv4 uniquement** : ne publiez
  pas d'enregistrement AAAA avant d'avoir ajouté les sockets et règles IPv6 correspondants.
- Ports 80 et 443 libres sur l'hôte. Le port 80 doit être accessible pour le défi HTTP
  Let's Encrypt ; le port 443 doit être limité aux réseaux autorisés **avant** le démarrage.
  Une configuration UFW existante peut contenir des règles plus permissives : vérifiez
  leur ordre, IPv4 et IPv6, depuis une autre machine. Ne modifiez pas aveuglément le
  pare-feu d'un serveur partagé et ne verrouillez pas votre accès SSH.
- Une distribution officielle `EcclesiaCRM-*.tar.gz` de confiance, dont l'origine et
  l'empreinte ont été vérifiées par un canal fiable. N'utilisez pas un répertoire de
  développement ou une archive contenant des données réelles non destinées à l'instance.
- Espace disque pour l'application, les volumes, les sauvegardes chiffrées et leur copie
  externe. Collabora nécessite environ 2 Go de RAM ; dimensionnez les limites selon l'hôte.

Installer les paquets avec les privilèges appropriés :

```bash
sudo -A apt update
sudo -A apt install podman podman-compose uidmap slirp4netns gpg openssl
```

Le compte dédié doit vérifier `podman info --format '{{.Host.Security.Rootless}}'`
qui doit afficher `true`. `podman info --format '{{json .Host.Security}}'` indique
également l'état de seccomp et d'AppArmor : vérifiez l'isolation effective sur **cet**
hôte avant une mise en production. En particulier, certains systèmes Ubuntu signalent
`apparmorEnabled:false` en rootless même si AppArmor est actif sur l'hôte ; ne supposez
pas qu'un profil AppArmor de conteneur est alors appliqué.

### AppArmor et MariaDB sur Ubuntu

Si l'hôte possède aussi un profil AppArmor `mariadbd`, celui-ci peut s'appliquer au
binaire du conteneur et refuser le signal envoyé par son processus d'initialisation.
Vérifiez les refus dans `journalctl -k` et le profil effectivement chargé. Pour le refus
`profile="mariadbd" ... signal=term peer="runc"` observé avec Podman rootless sur
Ubuntu 26.04, un administrateur peut ajouter **après examen de l'impact sur la base de
l'hôte** la règle suivante à `/etc/apparmor.d/local/mariadbd`, puis recharger le profil
avec `sudo -A apparmor_parser -r /etc/apparmor.d/mariadbd` :

```text
signal (receive) set=(term) peer=runc,
```

Cette règle modifie le profil de l'hôte, pas seulement le conteneur ; ne l'appliquez pas
sans accord du responsable de l'hôte. Elle ne remplace pas un profil AppArmor de conteneur.
Ne désactivez pas AppArmor et n'utilisez pas `apparmor=unconfined` pour contourner ce cas.

## 2. Préparer l'instance

Depuis une copie du dépôt, avec le compte dédié :

```bash
cd /chemin/vers/ecclesiacrm/docker/podman
bash prepare.sh "$HOME/ecclesiacrm" /chemin/vers/EcclesiaCRM-version.tar.gz
cd "$HOME/ecclesiacrm"
```

Le répertoire cible doit être nouveau. Le script extrait la distribution, prépare les
répertoires accessibles à l'utilisateur web dans le namespace rootless et génère des
secrets aléatoires dans `secrets/`. En cas d'échec, il laisse le répertoire incomplet
pour inspection. Ne rendez pas ce répertoire ou ses secrets accessibles à d'autres
utilisateurs. Ne placez pas l'instance ni ses sauvegardes dans le dépôt Git.

Éditez `.env` : noms DNS, adresse ACME, nom de stack, ports de boucle locale et images.
Les tags de `sample.env` sont des **points de départ**, pas des références immuables.
Avant le déploiement, sélectionnez des versions maintenues, vérifiez leur provenance et
remplacez chaque valeur `*_IMAGE` par son digest `...@sha256:...`. Exemple pour une image :

```bash
podman pull docker.io/library/mariadb:11.4
podman image inspect docker.io/library/mariadb:11.4 --format '{{index .RepoDigests 0}}'
```

Répétez pour PHP, MariaDB, Caddy et Collabora ; utilisez le digest vérifié dans `.env`.
L'image web est construite localement, sans Xdebug ni phpMyAdmin :

```bash
podman-compose --in-pod false -p ecclesiacrm -f compose.yaml build web
```

Si la résolution réseau du constructeur Podman échoue, corrigez d'abord le réseau de
l'hôte. Un build `podman build --network host` est un dépannage moins isolé, à réserver
à un Dockerfile vérifié. Le PHP de l'image conserve les extensions et outils nécessaires
à l'application ; maintenez aussi à jour les paquets et l'image de base.

## 3. HTTPS et premier démarrage

Les fichiers `systemd/ecclesiacrm-{http,https}.{socket,service}` relaient les ports
publics IPv4 vers les ports locaux par défaut `18080` et `18443`. Si ces derniers sont
modifiés dans `.env`, modifiez également les deux services correspondants.
Ces unités sont **globales à l'hôte** : assurez-vous que les ports et les noms d'unités
ne sont pas déjà utilisés avant de les installer.

Une fois le pare-feu préparé et les DNS en place :

```bash
sudo -A install -m 644 systemd/ecclesiacrm-http.socket systemd/ecclesiacrm-http.service \
  systemd/ecclesiacrm-https.socket systemd/ecclesiacrm-https.service /etc/systemd/system/
sudo -A systemctl daemon-reload
sudo -A systemctl enable --now ecclesiacrm-http.socket ecclesiacrm-https.socket
podman-compose --in-pod false -p ecclesiacrm -f compose.yaml up -d
podman ps
```

`ecclesiacrm` dans la commande doit correspondre à `STACK_NAME`. Contrôlez les logs
de chaque service et attendez la disponibilité de MariaDB et de Collabora.
Caddy obtient et renouvelle les certificats ; ses volumes doivent être conservés.
Depuis le réseau administrateur, ouvrez `https://crm.example.com` et configurez :

| Champ de l'assistant | Valeur |
|---|---|
| Serveur | `database` |
| Port | `3306` |
| Base et utilisateur | `ecclesiacrm` |
| Mot de passe | contenu de `secrets/user-password` |
| URL | `https://crm.example.com/` |

Ne mettez pas ce mot de passe dans une commande, un historique ou un ticket. Changez
immédiatement le mot de passe administrateur initial du CRM. Gardez le port 443 limité
au réseau de confiance tant que le problème des fichiers privés ci-dessus subsiste.
L'adresse IP d'origine n'est pas préservée par ce relais de sockets : les restrictions
IP doivent être appliquées **sur l'hôte ou en amont**, pas avec `remote_ip` dans Caddy.
Le journal d'accès Apache n'enregistre ni chaîne de requête ni référent, pour éviter
d'y inscrire les jetons WOPI. Protégez également les autres journaux et évitez
d'activer les logs de requêtes complets sur les proxys.

Après installation, ajoutez dans le bloc CRM du `Caddyfile`, avant `reverse_proxy` :

```caddyfile
@setup path /setup /setup/*
respond @setup 403
```

Puis `podman restart ecclesiacrm-proxy` (adaptez le nom). Vérifiez que `/setup/` renvoie
403 et que la connexion fonctionne. Passez `INCLUDE_MODE=ro` dans `.env`, puis recréez
le conteneur web avec `podman-compose --in-pod false -p ecclesiacrm -f compose.yaml
up -d --force-recreate web`. La vérification CRM « Config file is writeable » peut alors
signaler un avertissement : la configuration est volontairement en lecture seule.

## 4. Collabora

Dans **Administration → Réglages → Intégration**, configurez `sCollaboraURL` avec
`https://office.example.com` et, si nécessaire, `sCollaboraWopiURL` avec
`https://crm.example.com`. `aliasgroup1` désigne le CRM et `server_name` Collabora.
Les alias DNS internes du proxy permettent à PHP et à Collabora de joindre les deux
domaines en HTTPS ; les certificats doivent rester valides et vérifiables.

La console d'administration Collabora est bloquée par Caddy et aucun mot de passe
administrateur Collabora n'est configuré. Le conteneur Collabora conserve uniquement
`CHOWN`, `FOWNER`, `MKNOD` et `SYS_CHROOT` dans son ensemble de capacités. Contrairement
aux autres services, il n'utilise pas `no-new-privileges` : le binaire de confinement
Collabora doit obtenir ses capacités de fichier pour créer ses jails. Il reste rootless ;
ne compensez pas un échec en ajoutant `SYS_ADMIN` ou en désactivant le confinement.

Vérifiez depuis le réseau autorisé :

```bash
curl -fsS https://office.example.com/hosting/discovery | head -c 300
```

Testez ensuite l'ouverture, l'édition, la sauvegarde et la réouverture d'un document
de test, y compris les WebSockets et les appels WOPI. Ces essais exigent les vrais DNS,
certificats et règles réseau de l'installation.

## 5. Démarrage automatique

Pour une instance située à `$HOME/ecclesiacrm`, copiez l'unité utilisateur, puis activez
la persistance de la session et le service. Adaptez `WorkingDirectory` et
`EnvironmentFile` si l'instance est ailleurs.

```bash
mkdir -p "$HOME/.config/systemd/user"
cp systemd/ecclesiacrm.service "$HOME/.config/systemd/user/"
systemctl --user daemon-reload
sudo -A loginctl enable-linger "$(id -un)"
systemctl --user enable --now ecclesiacrm.service
```

Les politiques de redémarrage des conteneurs ne remplacent pas la surveillance : alertez
sur les échecs de service, le stockage, l'expiration des certificats et les sauvegardes.
Ne lancez pas simultanément une maintenance systemd et une sauvegarde/restauration.

## 6. Sauvegarde externe chiffrée

Créez une clé GPG de sauvegarde sur une machine de confiance distincte, conservez et
testez sa clé privée hors ligne, puis importez seulement la clé publique sur le serveur
Podman. Vérifiez son **empreinte complète** par un canal indépendant. Sans la clé privée,
les sauvegardes sont irrécupérables.

Fermez d'abord tous les documents Collabora et faites enregistrer les utilisateurs.
Créez un répertoire de sauvegarde privé **extérieur** à l'instance, puis :

```bash
mkdir -m 700 "$HOME/sauvegardes"
bash "$HOME/ecclesiacrm/backup.sh" "$HOME/ecclesiacrm" "$HOME/sauvegardes" EMPREINTE_GPG_COMPLETE
```

Le script verrouille l'opération, arrête Collabora puis le CRM, effectue un dump SQL avec
verrouillage des tables, chiffre séparément la base et l'ensemble de l'instance, puis
redémarre les deux conteneurs même en cas d'erreur. L'instance inclut notamment
`private/`, `public/`, les images, plugins, configuration et secrets ; les sessions,
fichiers temporaires et logs peuvent également y figurer. Aucun dump ni archive en clair
n'est écrit intentionnellement sur disque. Un arrêt brutal de l'hôte ou un `SIGKILL`
peut néanmoins laisser les services arrêtés : surveillez l'état après chaque sauvegarde.

Le résultat est un nouveau dossier contenant `database.sql.gpg`, `files.tar.gpg` et
`SHA256SUMS`. Copiez ce dossier chiffré vers un stockage externe séparé, contrôlez les
sommes après transfert, gérez la rétention et testez régulièrement une restauration.
Les sommes ne sont pas signées et le chiffrement à clé publique n'authentifie pas
l'émetteur : protégez l'intégrité et la provenance des sauvegardes, par exemple avec
une signature séparée et un stockage immuable. Ne restaurez que des archives de confiance.
Les comptes SQL supplémentaires et services externes ne sont pas sauvegardés.

## 7. Restauration vers une instance neuve

Sur un hôte disposant des mêmes outils rootless et de la clé privée GPG de restauration :

```bash
bash /chemin/vers/ecclesiacrm/docker/podman/restore.sh \
  /chemin/vers/backup-... "$HOME/ecclesiacrm-restaure" crmrestore
```

Le chemin et le nom de stack doivent être nouveaux ; les conteneurs et volumes portant
ce nom ne doivent pas déjà exister. Le script vérifie le déchiffrement avant de créer
la cible, restaure les fichiers, initialise une base neuve et importe le dump. Il laisse
la base arrêtée et ne démarre ni le CRM, ni Collabora, ni le proxy. En cas d'échec,
l'instance et le volume peuvent être partiels : ne les mettez pas en service.

Avant de démarrer quoi que ce soit, isolez l'environnement de restauration : les
domaines, SMTP, tâches et paramètres Collabora copiés sont ceux de la production. Vérifiez
les fichiers publics et privés, les images, la base et les permissions, puis testez
l'application dans un environnement sans envoi de messages ni accès aux services réels.
Pour une reprise en production, arrêtez l'ancienne instance et adaptez explicitement
DNS, ports, unités systemd, domaine et réglages d'intégration avant la bascule.

## 8. Mises à jour

Le code applicatif et les plugins sont montés en lecture seule ; les mises à jour et
installations de plugins depuis l'interface ne sont pas prises en charge dans ce mode.
Prévoyez une sauvegarde et un essai de restauration, puis déployez une distribution et
des images vérifiées, effectuez les migrations CRM nécessaires et reconstruisez l'image
PHP. Ne remplacez pas silencieusement les répertoires persistants ni le volume MariaDB.
Vérifiez après chaque changement les aperçus, l'eDrive, le WOPI, les sauvegardes et
la restauration.
