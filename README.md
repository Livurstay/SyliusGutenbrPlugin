# Sylius Gutenbr Plugin

Plugin Sylius pour Gutenbr / SEO. Ce dépôt fournit le socle Symfony/Sylius du plugin ; il ne contient pas encore de fonctionnalité SEO métier.

## Compatibilité

Le plugin cible PHP `^8.2` et Sylius `^2.0`. La version de Symfony effectivement installée dépend de la version de Sylius et des contraintes de l’application hôte. L’application de test utilise le paquet de développement `sylius/test-application`, actuellement distribué en versions alpha.

## Installation dans une application Sylius

Lorsque le paquet est publié dans un dépôt Composer accessible, installez-le :

```bash
composer require tbreton/sylius-gutenbr-plugin
```

Enregistrez ensuite le bundle dans `config/bundles.php` de l’application :

```php
return [
    // ...
    SyliusGutenbrPlugin\SyliusGutenbrPlugin::class => ['all' => true],
];
```

Le bundle charge `config/services.yaml` et rend les services du namespace du plugin disponibles pour l’autowiring et l’autoconfiguration.

Dans l’édition d’un produit, le plugin remplace le template Sylius par défaut de la section **Translations** pour y ajouter le bouton **Rédiger avec Gutenbr**. Cette modification est limitée au hook de l’édition : elle préserve une surcharge personnalisée ou une désactivation déjà configurée, et ne modifie pas la création de produit. Si l’application hôte fournit son propre template pour cette section, celui-ci doit intégrer le bouton ou utiliser `@SyliusGutenbrPlugin/admin/product/translations.html.twig`. Après la mise à jour du plugin, videz le cache Symfony de l’environnement concerné (`php bin/console cache:clear --env=prod`).

Pour ajouter l’écran de gestion dans l’administration Sylius, importez ses routes dans `config/routes.yaml` de l’application hôte :

```yaml
gutenbr_plugin_admin:
    resource: '@SyliusGutenbrPlugin/config/routes.yaml'
```

La rubrique **Configuration Gutenbr** permet de créer, modifier et supprimer une configuration par canal. Dans l’édition, **Ajouter une locale** récupère les langues Gutenbr et permet d’ajouter une correspondance à partir des locales Sylius configurées ; **Mettre à jour les services Gutenbr** récupère pour chaque service son nom, sa catégorie et ses définitions de champs, conserve l’état d’activation des services déjà configurés et ajoute les nouveaux services activés par défaut, sans modifier les cibles existantes. La catégorie est stockée dans le JSON du service sous sa forme API (`{ "code": "product", "name": "Product" }`), avec ses propriétés additionnelles éventuelles ; les anciennes catégories au format chaîne restent prises en charge. Cette action alimente le formulaire sans l’enregistrer : vérifiez le JSON puis utilisez **Enregistrer**. Les services que vous souhaitez désactiver ensuite peuvent l’être directement dans le JSON. Dans la modale **Rédiger avec Gutenbr** d’un produit, seuls les services activés des catégories `product` et `seo` sont proposés, à partir de `category.code`. Les anciennes configurations doivent être mises à jour et enregistrées pour mettre en cache leurs catégories et apparaître dans cette liste. La clé API est chiffrée avec Sodium avant son stockage et n’est jamais réaffichée ; lors d’une modification, laissez le champ vide pour conserver la clé existante. Le chiffrement dérive sa clé de `APP_SECRET` (`kernel.secret`) : conservez ce secret de manière sécurisée et stable, car sa rotation rend les clés déjà enregistrées indéchiffrables sans ré-enregistrement ou migration préalable.

La modale **Rédiger avec Gutenbr** lit le JSON des services activés (`enabled: true`), les trie par clé et affiche la propriété `name` ; les services sans nom ne sont pas ajoutés à la liste, et un message unique indique comment les compléter. Elle lit les définitions de champs depuis le JSON enregistré pour le canal du produit, sans nouvel appel Gutenbr lors de la sélection. Les champs `lang` et `language` proposent les correspondances de langues enregistrées pour le canal ; configurez et enregistrez au moins une correspondance avant de générer. Les champs nommés `image` ou `images`, ou déclarés de type `image`/`file`, sont affichés comme sélecteurs de fichier ; un fichier choisi est encodé en URL de données et envoyé comme chaîne dans le JSON de génération, tandis qu’un champ fichier vide est omis. L’API Gutenbr doit accepter ce format dans la valeur du champ ; les images encodées augmentent la taille de la requête et restent soumises aux limites de taille du navigateur, du serveur et de l’API. Si un nom est indisponible, synchronisez les services du canal puis enregistrez la configuration, ou renseignez directement la propriété `name` dans le JSON. Si aucun service nommé n’est proposé, ou si une ancienne configuration ne contient pas les champs en cache, ouvrez **Configuration Gutenbr**, mettez à jour les services du canal concerné, puis enregistrez la configuration. En cas d’échec de génération, le message distingue maintenant une clé API refusée, un service inconnu, une limitation temporaire, des champs refusés ou une indisponibilité de l’API ; suivez l’indication affichée au lieu de synchroniser systématiquement les services. Si le produit est associé à plusieurs canaux configurés, choisissez d’abord le canal voulu. Une rédaction réussie est enregistrée dans **Générations Gutenbr** avec ses données d’entrée (y compris les images), sa réponse et la locale sélectionnée. Le résultat est affiché dans la modale et n’est pas appliqué automatiquement au produit. Si l’enregistrement échoue, copiez le résultat affiché et vérifiez la base avant de recommencer ; les échecs de l’API ne créent pas de génération.

Pendant la préparation et l’appel de génération, un overlay bloque les interactions et empêche la fermeture de la modale. À la fin de la requête, la modale se ferme et une notification fixe, fermable et accessible indique la réussite, l’échec ou l’échec d’enregistrement, même après défilement ou changement d’onglet. Fermer la notification ne supprime pas le résultat ; une génération suivante réaffiche sa notification. Les erreurs de saisie locales laissent la modale ouverte pour correction. Les champs déclarés `required: true` affichent un astérisque.

Pour une erreur de génération Gutenbr, la notification affichée après la fermeture de la modale indique le statut HTTP lorsqu’il est disponible, sans exposer la réponse brute de l’API. Seules les erreurs structurées qui identifient les champs sont présentées comme des erreurs de saisie ; une réponse générique comme `An error occurred during generation.` ne permet pas au plugin d’en connaître la cause interne. Vérifiez aussi que le sujet correspond au secteur d’activité et ajoutez des précisions utiles, par exemple la marque ou des mots-clés pertinents. Si l’échec persiste, transmettez au support Gutenbr le code du service et, s’il est affiché, le statut HTTP ; évitez les essais répétés qui pourraient consommer des crédits.

Le coût n’est enregistré dans l’historique que si le coût réel de Gutenbr est trouvé sur une seule rédaction correspondant exactement au service, aux réponses et à la date de la génération. Si l’historique est indisponible, incomplet, ambigu ou contient un coût invalide, le coût reste vide plutôt que d’être estimé ou attribué à tort ; il apparaît dans les écrans **Générations Gutenbr** lorsqu’il a pu être confirmé.

## Tentatives, limites et réconciliation

Le journal des tentatives est accessible depuis **Générations Gutenbr** aux administrateurs. Il comprend les tentatives sans génération liée, notamment celles au statut `unknown` : ce statut ne prouve ni l’échec ni l’absence de facturation. Une tentative peut être encore en cours ou son résultat avoir été perdu après l’appel.

Avant une nouvelle action, notez la clé, la date, le canal, le service et la ressource ou le brouillon, puis vérifiez l’historique et le solde Gutenbr et, si nécessaire, contactez son support. Comparez les éléments disponibles sans supposer qu’une correspondance est certaine ; en cas de doute, attendez ou demandez une vérification. Ne relancez pas automatiquement et ne modifiez pas directement les statuts en base pour masquer une incertitude.

Le quota local compte les tentatives réservées par administrateur et canal, quel que soit leur statut. Les paramètres Symfony `sylius_gutenbr.attempt_limit` et `sylius_gutenbr.attempt_window_seconds` valent respectivement 10 et 60 par défaut ; surchargez-les dans la configuration de l’application avec des entiers positifs selon vos besoins. Ce quota local ne remplace pas les limites ou quotas de Gutenbr.

Les métadonnées des tentatives et, en cas de succès, leur réponse sont stockées en base ; les générations conservent aussi leurs données d’entrée et réponses. Protégez les accès et sauvegardes et définissez une politique de conservation adaptée aux données traitées. La clé de tentative empêche localement la réutilisation d’une même clé, mais ne garantit pas l’idempotence chez Gutenbr ni l’absence de double facturation, notamment avec une nouvelle clé.

## Diagnostic de l’ancienne migration

La migration `SyliusGutenbrPlugin\Migrations\Version20261113083040` n’est plus distribuée. Son absence ne prouve pas qu’elle n’a pas été exécutée sur une installation existante. Ne réexécutez pas cette migration et ne supprimez pas sa ligne de suivi pour masquer son historique.

Avant toute intervention, sauvegardez la base et consultez la table de suivi Doctrine configurée par l’application (habituellement `doctrine_migration_versions`) pour rechercher cette version. Comparez également les définitions et index des tables de paiement Sylius et de `messenger_messages` avec le schéma attendu pour les versions et migrations propres à votre application, par exemple avec `SHOW CREATE TABLE` et `SHOW INDEX`. Une ligne absente ne garantit pas non plus qu’aucune modification partielle n’a été effectuée.

Si une différence est confirmée, faites établir par le responsable de l’application une correction ciblée selon son schéma attendu, après vérification des données et essai sur une copie de la base. N’appliquez pas aveuglément une migration inverse : les index et contraintes peuvent avoir évolué indépendamment. Le plugin ne répare pas automatiquement les tables de l’hôte.

## Application Sylius de test

L’application suit la structure de [Sylius/PluginSkeleton](https://github.com/Sylius/PluginSkeleton) : la configuration propre au plugin se trouve dans `tests/TestApplication` et le répertoire public dans `vendor/sylius/test-application/public`.

Prérequis : PHP avec les extensions `intl`, `gd`, `pdo_mysql` et `zip`, Composer, Docker Compose, Node.js 22 ou plus récent et Yarn 1.

Depuis la racine du projet, installez les dépendances et initialisez la boutique de démonstration :

```bash
composer install
docker compose -f compose.test-app.yaml up -d --wait database
php -d memory_limit=512M vendor/bin/console doctrine:database:create --if-not-exists --env=dev --no-interaction
php -d memory_limit=512M vendor/bin/console doctrine:migrations:migrate --env=dev --no-interaction
php -d memory_limit=512M vendor/bin/console sylius:fixtures:load --env=dev --no-interaction
(cd vendor/sylius/test-application && yarn install --non-interactive && yarn build)
php -d memory_limit=512M vendor/bin/console assets:install --env=dev --no-interaction
php -d memory_limit=512M -S 127.0.0.1:8089 -t vendor/sylius/test-application/public
```

La boutique est accessible sur <http://127.0.0.1:8089/> et l’administration sur <http://127.0.0.1:8089/admin/login>, avec l’identifiant `sylius` et le mot de passe `sylius` fournis par les fixtures.

La base Docker est accessible uniquement sur `127.0.0.1:13306`, avec `root` / `root` pour le développement local. Les bases `sylius_gutenbr_dev` et `sylius_gutenbr_test` sont distinctes. Pour utiliser une autre base, définissez `DATABASE_URL` dans `tests/TestApplication/.env.local` ; n’utilisez jamais ces identifiants ni les fixtures sur une base de production.

## Tests et qualité

Pour préparer la base de test séparée, puis exécuter les vérifications :

```bash
php -d memory_limit=512M vendor/bin/console doctrine:database:create --if-not-exists --env=test --no-interaction
php -d memory_limit=512M vendor/bin/console doctrine:migrations:migrate --env=test --no-interaction
composer test
composer analyse
composer lint
```

Les tests vérifient l’extension du bundle et démarrent le noyau Sylius avec les routes de la boutique. La CI GitLab exécute également ces vérifications. Pour arrêter la base sans supprimer ses données : `docker compose -f compose.test-app.yaml stop database`.

## Licence

Ce plugin est distribué sous licence MIT.
