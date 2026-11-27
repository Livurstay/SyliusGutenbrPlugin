---
sessionId: session-261125-142139-jbyr
---

# Objectifs

### Périmètre
Traiter les cinq risques prioritaires du bilan : affichage dangereux, migration étrangère au plugin, contournement des catégories, appels insuffisamment encadrés et perte de trace après un appel payant.

La migration `Version20261113083040.php` signalée dans le bilan est désormais absente du dépôt : vérifier l’historique des migrations et l’état des installations avant toute intervention ; ne pas supposer qu’elle n’a jamais été exécutée.

Les autres sujets du bilan restent hors périmètre, sauf modifications nécessaires aux corrections et à leurs tests.

# Conception

### Corrections
- Dans `templates/admin/gutenbr_generation/show.html.twig`, remplacer `|raw` par un affichage échappé : le HTML généré reste visible comme texte, sans exécution.
- Contrôler les migrations déclarées par `src/DependencyInjection/SyliusGutenbrExtension.php` et les schémas déjà déployés. Garder les migrations du plugin limitées à ses tables ; documenter une procédure de diagnostic et de réparation ciblée pour les installations ayant exécuté l’ancienne migration, sans modifier automatiquement les tables de l’hôte.
- Dans `src/Controller/Admin/GutenbrProductServiceController.php`, appliquer `hasAllowedCategory()` aux produits comme aux autres ressources, pour le chargement des champs et la génération, y compris les brouillons.
- Valider les champs côté serveur selon les définitions de services enregistrées : noms autorisés, champs obligatoires, types et contraintes disponibles, limites explicites de taille globale et d’images. Refuser les définitions ou types non pris en charge plutôt que transmettre sans contrôle. Construire explicitement l’enveloppe de génération dans `src/Client/GutenbrClient.php`, sans accepter de paramètres externes supplémentaires ; préserver les usages publics compatibles après examen des tests.
- Ajouter une limitation de fréquence configurable par administrateur et canal, avant tout appel distant, avec réponse claire en cas de dépassement. Prévoir une clé de requête unique fournie par l’interface et protégée par une contrainte unique en base pour bloquer les soumissions concurrentes ou répétées de la même action ; une action volontairement nouvelle reçoit une nouvelle clé.

### Suivi durable des tentatives
Créer un journal de tentatives séparé de `GutenbrGeneration`, conformément au choix retenu. Avant l’appel, persister la clé de requête, le canal, le service, la ressource ou l’identifiant de brouillon et l’état ; si cette écriture échoue, ne pas appeler Gutenbr. Après l’appel, enregistrer le résultat ou une erreur sûre puis relier la tentative à l’historique créé, y compris après association du brouillon par `GutenbrGenerationDraftListener`.

Distinguer les échecs certains des résultats inconnus après interruption ou erreur de transport. Ne pas relancer automatiquement une tentative incertaine ; afficher un avertissement et prévoir une réconciliation manuelle, ou automatique uniquement si l’API permet une correspondance fiable. Une panne entre la réponse et sa persistance peut toujours perdre le contenu ; l’idempotence locale ne garantit pas l’absence de double facturation côté Gutenbr.

### Fichiers concernés
- `templates/admin/gutenbr_generation/show.html.twig`, `templates/admin/product/translations.html.twig` et traductions : affichage sûr, clé de requête et messages.
- `src/Controller/Admin/GutenbrProductServiceController.php`, `src/Client/GutenbrClient.php`, `src/EventListener/GutenbrGenerationDraftListener.php` et configuration des services : validation, limitation et suivi.
- Nouvelle entité de tentative, migration additive et éventuels services dédiés sous `src/` ; tests correspondants sous `tests/` et procédure dans `README.md`.

### Flux
```mermaid
graph LR
Interface --> Controleur
Controleur --> Validation
Validation --> Tentatives
Tentatives --> Gutenbr
Gutenbr --> Tentatives
Tentatives --> Historique
```

# Validation

### Scénarios
- Vérifier qu’une réponse contenant balises et scripts est affichée sans exécution.
- Tester les migrations sur une base MariaDB neuve et un schéma représentatif existant ; vérifier l’absence de modification des tables étrangères.
- Tester les catégories autorisées et refusées pour produits, taxons, promotions et brouillons, en accès direct comme via la liste.
- Tester champs inconnus, obligatoires, types, tailles, images et enveloppe malformée ; confirmer qu’aucun appel distant n’est effectué en cas de rejet ou de limitation.
- Simuler soumissions concurrentes, erreurs réseau, interruption et échec de persistance ; vérifier la trace durable, l’absence de relance automatique et l’association ultérieure des brouillons.
- Exécuter les suites PHP et JavaScript concernées ainsi que les contrôles de qualité existants.

# Delivery Steps

### ✓ Step 1: Sécuriser l’affichage des réponses
Les réponses générées ne peuvent plus injecter de HTML actif dans le détail administrateur.

- Échapper les réponses dans `show.html.twig` en conservant leur lisibilité sous forme de texte.
- Ajouter un test de rendu avec une réponse contenant des balises et du JavaScript.

### ✓ Step 2: Sécuriser les migrations du plugin
Les nouvelles installations n’exécutent que des migrations relevant du plugin et les installations existantes disposent d’une procédure de diagnostic.

- Vérifier l’enregistrement des migrations et l’absence de la migration précédemment signalée.
- Tester les migrations restantes sur MariaDB neuve et sur un schéma existant représentatif.
- Documenter le diagnostic et la réparation ciblée des éventuels changements historiques, sans altérer automatiquement le schéma de l’hôte.

### ✓ Step 3: Contrôler les catégories et les champs
Les appels directs respectent les catégories et les données de génération sont validées avant tout appel payant.

- Uniformiser les contrôles dans `GutenbrProductServiceController` pour chaque ressource et les brouillons.
- Valider les champs et limites à partir des définitions configurées ; rejeter les valeurs non prises en charge.
- Sécuriser la construction de l’enveloppe dans `GutenbrClient` et couvrir les cas valides et invalides par des tests.

### ✓ Step 4: Journaliser les tentatives et limiter les doublons
Chaque appel autorisé possède une tentative durable et les requêtes répétées sont bloquées localement.

- Ajouter l’entité de tentative, sa migration additive, ses états et sa clé unique ; enregistrer la tentative avant l’appel.
- Ajouter une limitation de fréquence configurable et gérer les soumissions concurrentes sans appel distant supplémentaire.
- Enregistrer les résultats et les échecs certains ou incertains ; ne jamais relancer automatiquement une tentative incertaine.
- Tester les erreurs de stockage, de transport et les répétitions concurrentes.

### * Step 5: Relier les tentatives à l’historique et informer l’administrateur
Les tentatives, y compris les brouillons, restent consultables et reliées aux générations lorsqu’elles sont enregistrées.

- Adapter `GutenbrGenerationDraftListener` et le parcours de génération pour associer les tentatives à l’historique sans perdre leur trace initiale.
- Adapter l’interface, les traductions et la documentation pour les limites, les doublons et les résultats incertains, avec une procédure de réconciliation prudente.
- Tester les parcours de ressource existante et de brouillon, ainsi que l’échec après réponse distante ; exécuter les vérifications de qualité concernées.