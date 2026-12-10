# 📖 WIKI & REGISTRE DES MODIFICATIONS

> **Projet :** Système de Gestion du Permis de Conduire (DGTT)  
> **Branche de travail :** `yaf-test-branch`  
> **Dernière mise à jour :** 9 Décembre 2026  
> **Auteur / Suivi :** Équipe Projet & Antigravity  

Ce document constitue le **Wiki officiel et le journal de bord** de la branche `yaf-test-branch`. Il centralise l'architecture, la configuration des environnements, l'état des bases de données Supabase, les comptes d'accès, ainsi que le registre exhaustif de toutes les améliorations et corrections apportées.

---

## 📑 Sommaire
1. [Architecture & Dépôts](#1-architecture--dépôts)
2. [Bases de Données Supabase & Restauration](#2-bases-de-données-supabase--restauration)
3. [Serveur de Cache Redis (Docker)](#3-serveur-de-cache-redis-docker)
4. [Authentification & Comptes de Test](#4-authentification--comptes-de-test)
5. [Journal des Modifications & Optimisations (Changelog)](#5-journal-des-modifications--optimisations-changelog)
6. [Procédure de Démarrage Local](#6-procédure-de-démarrage-local)
7. [Guide pour les Prochaines Modifications](#7-guide-pour-les-prochaines-modifications)

---

## 1. Architecture & Dépôts

Le projet est composé de deux briques applicatives principales :

* **Backend (`projet04-backend-permis-conduire`)** :
  * Framework : **Laravel 12**
  * Runtime PHP : PHP 8.5.0
  * Rôle : API REST, gestion des candidats, des auto-écoles, des circuits de validation de dossiers, paiements, authentification, notifications.
  * URL locale de dev : `http://127.0.0.1:8000`

* **Frontend (`projet07-frontend-auto-ecole-b`)** :
  * Framework : **React 18 + TypeScript + Vite 5**
  * Gestionnaire de paquets : **pnpm** (v10)
  * Composants UI : MUI (Material-UI) + Tailwind CSS + DaisyUI
  * Rôle : Interface portail Auto-école & Administration DGTT / CNEPC.
  * URL locale de dev : `http://localhost:3000` (Reverse proxy Vite vers `http://127.0.0.1:8000/api`)

---

## 2. Bases de Données Supabase & Restauration

Deux bases de données PostgreSQL sont hébergées sur le Cloud **Supabase** et connectées via SSL :

| Base | Hôte Supabase Pooler (IPv4) | Fichier Dump Associé | État & Contenu |
| :--- | :--- | :--- | :--- |
| **Principale (Métier)** | `aws-0-eu-north-1.pooler.supabase.com:5432` | `permisdc_roles_test.dump` | **Restaurée** : 37 tables (`utilisateurs`, `auto_ecoles`, `candidats`, `dossiers`, `roles`, `role_has_permissions`, etc.) |
| **Registre Permis** | `aws-0-eu-west-1.pooler.supabase.com:5432` | `registre_permis_test.dump` | **Restaurée** : 2 tables (`registre_permis`, `migrations`), 100 dossiers dans `registre_permis` |

### Configuration `.env` Backend :
```ini
DB_CONNECTION=pgsql
DB_HOST=aws-0-eu-north-1.pooler.supabase.com
DB_PORT=5432
DB_DATABASE=postgres
DB_USERNAME=postgres.kuhjyhkmretjwoyxpjkz
DB_PASSWORD=AHhqfG43M91Cez4y
DB_SSLMODE=require

REGISTRE_DB_HOST=aws-0-eu-west-1.pooler.supabase.com
REGISTRE_DB_PORT=5432
REGISTRE_DB_DATABASE=postgres
REGISTRE_DB_USERNAME=postgres.tqwilvmlzwajlipxczgr
REGISTRE_DB_PASSWORD=ZDCzdwDSo60FkZbC
REGISTRE_DB_SSLMODE=require
```

---

## 3. Serveur de Cache Redis (Docker)

Afin d'éliminer la latence réseau vers Supabase (hébergé en Europe du Nord) et de décharger le serveur PHP local, un serveur de cache **Redis** a été intégré au système.

### Caractéristiques du Conteneur :
* **Nom du conteneur :** `redis-server`
* **Image :** `redis:7-alpine`
* **Port :** `6379:6379`
* **Politique de redémarrage :** `--restart unless-stopped`
* **Commande de démarrage :**
  ```powershell
  docker run -d --name redis-server -p 6379:6379 --restart unless-stopped redis:7-alpine
  ```

### Configuration Laravel (`.env`) :
```ini
CACHE_STORE=redis
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
```

### Mécanisme de Caching & Tags :
* **Client Predis :** Utilisé car PHP 8.5 sous Laragon ne dispose pas de l'extension C compilée `phpredis`, tandis que `predis/predis: ^3.3` est intégré dans les dépendances du projet.
* **Cache Tags (`Cache::tags([...])`) :** Redis permet l'étiquetage fin des clés de cache par entité métier (`referentiels`, `roles`, `role_has_permissions`, `dossiers`, `auto_ecoles`, `candidats`, etc.). Lors de toute action d'écriture (création, mise à jour, suppression), seul le tag correspondant est invalidé sans vider tout le cache applicatif.

---

## 4. Authentification & Comptes de Test

### Mode de connexion
L'interface de connexion utilise la route API **`POST /api/auth/login-direct`**.
* **Fonctionnement :** La méthode vérifie directement l'identifiant (email ou téléphone) et le mot de passe (via `Hash::check` bcrypt) dans la table `utilisateurs` de la base Supabase.
* **Tokens :** Génère un `access_token` (durée 1h) et un `refresh_token` (durée 30 jours) via Laravel Sanctum.
* **Autonomie :** Aucun conteneur Docker ni serveur Authentik externe n'est requis pour la connexion locale.

### Identifiants actifs :

| Identifiant / Email | Téléphone | Rôle | Mot de passe | Statut |
| :--- | :--- | :--- | :--- | :--- |
| **`admin@permis.local`** | `0600000000` | `ROLE_ADMIN` | **`123456`** | ✅ Validé & Fonctionnel |
| **`axel@rd.com`** | `0778046` | `ROLE_ADMIN` | *(Hash bcrypt personnalisé)* | Compte actif en base |
| **`obame@gmail.com`** | `0772985406` | `ROLE_RESPONSABLE_AUTO_ECOLE` | *(Hash bcrypt personnalisé)* | Compte actif en base |
| **`erwinobame@gmail.com`** | `077804665` | `ROLE_CNEPC` | *(Hash bcrypt personnalisé)* | Compte actif en base |
| **`cloclo@rd.com`** | `060384444` | `ROLE_ENREGISTREUR` | *(Hash bcrypt personnalisé)* | Compte actif en base |

---

## 5. Journal des Modifications & Optimisations (Changelog)

### [2026-11-01] - Implémentation du Cache Redis Global & Résolution des Latences

* **Contexte & Diagnostic :**
  * Les requêtes vers Supabase souffraient d'une latence réseau incompressible (distance géographique Europe du Nord + résolveur DNS IPv6 avec retransmissions TCP SYN de 14 secondes).
  * Sur Windows, le serveur de développement `php artisan serve` est strictement **mono-thread** (pas de `fork`), sérialisant toutes les requêtes frontend.
  * Chaque requête authentifiée déclenchait 3 requêtes SQL distantes rien que pour valider le jeton Sanctum (`personal_access_tokens`, `utilisateurs`, `personnes`), ajoutant ~3,6 secondes de temps incompressible à chaque appel d'API.
  * Les requêtes lourdes (comme `/api/dossiers` avec 9 jointures) prenaient plus de 11 secondes, causant des timeouts (30s) côté frontend.

* **Solutions Mises en Œuvre :**
  1. **Déploiement du conteneur Redis Docker** :
     * Démarrage du conteneur `redis-server` (`redis:7-alpine`) sur le port standard `6379`.
     * Configuration de Laravel (`.env`) avec `CACHE_STORE=redis` et `REDIS_CLIENT=predis`.
  2. **Cache Redis des Jetons Sanctum (`AuthentikTokenMiddleware.php`)** :
     * Mise en cache Redis (`Cache::tags(['auth_tokens'])->remember(...)` pendant 10 minutes) de la résolution du token vers l'utilisateur et sa personne associée.
     * Élimine 3 requêtes réseau distantes par appel d'API.
  3. **Implémentation du Cache Redis dans l'ensemble des Contrôleurs Backend** :
     * `ReferentielController.php` : Tag `referentiels`.
     * `RoleHasPermissionController.php` : Tag `role_has_permissions`.
     * `RoleController.php` : Tag `roles`.
     * `TypeDemandeController.php` : Tag `type_demandes`.
     * `CircuitController.php` : Tag `circuits`.
     * `AutoEcoleController.php` : Tag `auto_ecoles` (`index`, `indexComplets`, `showCnepc`, `show`).
     * `StatutController.php` : Tag `statuts`.
     * `EtapeController.php` : Tag `etapes`.
     * `TransitionController.php` : Tag `transitions`.
     * `PieceJustificativeController.php` : Tag `pieces_justificatives`.
     * `ProgrammeSessionController.php` : Tag `programme_sessions`.
     * `FormationAutoEcoleController.php` : Tags `formations`, `auto_ecoles`.
     * `CandidatController.php` : Tag `candidats`.
     * `UtilisateurController.php` : Tag `utilisateurs` (`indexAgents`, `indexCandidats`).
     * `DossierController.php` : Tag `dossiers` (`index` indexé par utilisateur/centre, `show`).
     * `ResultatController.php` : Tag `resultats`.
  4. **Invalidation Granulaire Automatique** :
     * À chaque action d'écriture (`store`, `update`, `destroy`, validation, rejet, transfert), le contrôleur concerné appelle `Cache::tags([...])->flush()`, garantissant la fraîcheur immédiate des données sans affecter les autres caches.
  5. **Bascule des Hôtes Supabase vers les Poolers IPv4** :
     * Remplacement de `db.<ref>.supabase.co` par `aws-0-eu-north-1.pooler.supabase.com:5432` et `aws-0-eu-west-1.pooler.supabase.com:5432` dans `.env`, supprimant définitivement le délai DNS/IPv6 de 14 secondes.
  6. **Augmentation du Timeout Axios (`api.ts`)** :
     * Timeout porté de 30 secondes à 60 secondes pour absorber les éventuelles charges de travail froides initiales.

* **Mesures de Performances Réelles :**
  | Endpoint | Avant Cache Redis | Avec Cache Redis | Gain / Réduction |
  | :--- | :--- | :--- | :--- |
  | `GET /api/referentiels` | ~4 545 ms | **121 ms** | **-97.3%** |
  | `GET /api/roles` | ~5 132 ms | **72 ms** | **-98.6%** |
  | `GET /api/dossiers` | ~11 521 ms | **60 ms** | **-99.5%** |

---

### [2026-11-01] - Optimisation Performances Initiales, Dumps & Stabilisation

#### 1. Backend (`projet04-backend-permis-conduire`)
* **Compatibilité PHP 8.5 dans `AuthentikService.php`** :
  * Déclaration de `$baseUrl` et `$apiToken` en types nullables (`?string`) pour éviter une `TypeError` au démarrage lorsque l'API token n'est pas encore configuré.
* **Correction SSL PDO dans `config/database.php`** :
  * Utilisation sécurisée de `\Pdo\Mysql::ATTR_SSL_CA` avec vérification `defined()` pour prévenir les plantages sous PHP 8.5.
* **Validation de la persistance Supabase** :
  * Contrôle des 37 tables et 100 enregistrements du registre via `psql`.

#### 2. Frontend (`projet07-frontend-auto-ecole-b`)
* **Correction écran blanc Page Statuts (`StatutPage.tsx`, `StatutTable.tsx`, `statut.service.ts`)** :
  * *Problème :* La page `Workflow > Statuts` affichait un écran blanc complet sans erreur visible. Le backend Laravel renvoyait un objet paginé `{ current_page, data: [], total }`. `StatutPage` stockait cet objet directement dans `statuts`. Lors du rendu de `StatutTable`, l'appel `data.map()` échouait avec `TypeError: data.map is not a function`, provoquant le crash complet du composant React.
  * *Solution :*
    * Normalisation du service `statut.service.ts` pour extraire systématiquement le tableau (`res.data.data ?? res.data`).
    * Sécurisation du `useState<Statut[]>` dans `StatutPage.tsx` avec fallback sur tableau vide.
    * Ajout d'une garde défensive `statutsList` dans `StatutTable.tsx` évitant tout crash même en cas de payload inattendu.
    * Ajout de la méthode `show(Statut $statut)` manquante dans `StatutController.php` (backend).
* **Optimisation majeure RBAC (`RolePermissionsContext.tsx` & `rolePermissionsService.ts`)** :
  * Refactorisation pour charger l'intégralité des rôles et permissions en requêtes groupées.
* **Caches mémoire côté client (`referentiel.services.ts`, `type-demande.service.ts`, `circuit.service.ts`)** :
  * Déduplication des requêtes frontend pour éliminer les appels redondants lors du montage des composants React.

---

### [2026-11-01] - Correction écran blanc à la sélection des Rôles dans la configuration d'Étape de Circuit

* **Composant/Projet concerné :** `projet07-frontend-auto-ecole-b` (Module Circuit Workflow)
  * **Fichiers modifiés :**
    * `src/modules/circuit/pages/CircuitDetailPage.tsx`
  * **Description du Problème :**
    * Dans la gestion du détail d'un circuit (`/workflow/circuits/:id`), lors de l'ouverture du dialogue *"Ajouter une étape"* ou *"Modifier l'étape"*, cliquer sur le menu déroulant à choix multiples **"Rôles"** provoquait un plantage immédiat et complet de l'application React avec écran blanc.
    * **Cause technique racine :**
      * L'API backend renvoie une collection d'objets `Role` : `[{ code: "ROLE_ADMIN", libelle: "Administrateur" }, ...]`.
      * Le state local `roles` était typé `string[]`, mais recevait le tableau d'objets `Role[]`.
      * Dans le composant MUI `<Select multiple>`, chaque élément était rendu ainsi :
        `<Typography>{role}</Typography>` avec `value={role}`.
      * En React 18, injecter directement un objet JavaScript comme enfant de `<Typography>` lève une exception fatale non rattrapée :  
        `Uncaught Error: Objects are not valid as a React child (found: object with keys {code, libelle})`.
      * Cette exception démontait l'ensemble de l'arbre de composants, produisant un écran blanc.
  * **Solution Mise en Œuvre :**
    * **Typage & Normalisation robuste :** Import de l'interface `Role` depuis `role.service.ts`, typage du state `const [roles, setRoles] = useState<Role[]>([])`, et normalisation automatique des rôles reçus (supporte aussi bien des objets `{code, libelle}` que des chaînes simples).
    * **Correction des `<MenuItem>` et `<Select multiple>` (Ajout & Édition) :**
      * Utilisation de `role.code` pour la `key` et la `value` du `MenuItem`.
      * Affichage textuel sécurisé : `<Typography>{role.libelle || role.code}</Typography>`.
      * Vérification du toggle : `<Checkbox checked={formEtape.roles?.includes(role.code) ?? false} />`.
      * Rendu lisible personnalisé : `renderValue` affiche les libellés conviviaux (`libelle`) plutôt que les codes bruts.
    * **Gestion sécurisée du formulaire d'édition :**
      * `handleOpenEditEtape` normalise `etape.roles` en tableau de strings (`role.code`).
      * Ajout des champs `ordre` et `auto_advance` dans le payload de mise à jour d'étape.
    * **Affichage des rôles associés dans la fiche d'étape :** Ajout des libellés de rôles autorisés directement dans la carte de chaque étape de circuit.
  * **Résultat :** Plus aucun plantage. La sélection multiple des rôles fonctionne de manière fluide et intuitive dans les modales d'ajout et d'édition d'étape, et la persistance en base Supabase / cache Redis s'effectue correctement.

---

### [2026-11-01] - Correction erreur `Call to undefined relationship [etapes]` lors de la mise à jour d'étape

* **Composant/Projet concerné :** `projet04-backend-permis-conduire` (Contrôleur API Etape)
  * **Fichiers modifiés :**
    * `app/Http/Controllers/Api/EtapeController.php`
    * `app/Http/Requests/Etape/UpdateEtapeRequest.php`
  * **Description du Problème :**
    * Lors de l'ajout de pièces justificatives à une étape existante ou de la modification d'une étape de circuit (`PUT /api/workflow/etapes/{id}`), le backend levait une erreur 500 :
      `Call to undefined relationship [etapes] on model [App\Models\Etape].`
    * **Cause technique racine :**
      * Dans la méthode `update()` de `EtapeController.php`, la ligne retournait `$etape->load('etapes')`.
      * Il s'agissait d'une coquille de copier-coller depuis `CircuitController` (où `$circuit->load('etapes')` est valide). Le modèle `Etape` ne possède évidemment pas de relation vers lui-même nommée `etapes`.
  * **Solution Mise en Œuvre :**
    * Remplacement de `$etape->load('etapes')` par `$etape->load('statut')` dans `EtapeController::update()`, cohérent avec la méthode `show()`.
    * Sécurisation de l'extraction de l'ID d'étape dans `UpdateEtapeRequest::rules()` pour gérer à la fois les objets de binding et les chaînes d'identifiants.
  * **Résultat :** La mise à jour d'étape avec ajout ou retrait d'exigences de pièces justificatives s'enregistre avec succès (code HTTP 200).

---

### [2026-11-18] - Intégration complète de MinIO (Docker S3) et abandon d'Alfresco

* **Composant/Projet concerné :** `projet04-backend-permis-conduire` & Infrastructure Docker Locale
  * **Fichiers modifiés :**
    * `projet04-backend-permis-conduire/.env`
    * `projet04-backend-permis-conduire/config/filesystems.php`
    * `projet04-backend-permis-conduire/app/Services/MinioService.php`
    * `projet04-backend-permis-conduire/app/Http/Controllers/Api/DocumentController.php`
    * `projet04-backend-permis-conduire/app/Http/Controllers/Api/DossierController.php`
  * **Solution Mise en Œuvre :**
    * **Conteneur Docker MinIO (`minio-server`)** : Déploiement local sur les ports `9000` (API S3) et `9001` (Console Web) avec volume persistant `minio_data` et redémarrage automatique (`--restart unless-stopped`).
    * **Configuration S3/MinIO** : Définition de `AWS_ACCESS_KEY_ID=minioadmin`, `AWS_SECRET_ACCESS_KEY=minioadmin`, `AWS_DEFAULT_REGION=us-east-1`, `AWS_BUCKET=documents`, `AWS_ENDPOINT=http://127.0.0.1:9000`, `AWS_USE_PATH_STYLE_ENDPOINT=true`.
    * **Robustification de `MinioService.php`** : Création automatique du bucket (`ensureBucketExists()`), assainissement des noms de dossiers/fichiers et gestion fiable des URLs temporaires.
    * **Suppression d'Alfresco** : Remplacement de `AlfrescoCrudService` par `MinioService` dans `DossierController::uploadDocument()` et `DocumentController::store()` / `download()`.
  * **Résultat :** Tous les documents téléversés (pièces justificatives, dossiers) sont désormais stockés et servis via MinIO local sans aucune dépendance envers Alfresco.

---

### [2026-12-02] - Assouplissement et correction de la validation d'unicité des Circuits

* **Composant/Projet concerné :** `projet04-backend-permis-conduire` (Validation Workflow Circuits)
  * **Fichiers modifiés :**
    * `projet04-backend-permis-conduire/app/Http/Requests/Circuit/StoreCircuitRequest.php`
    * `projet04-backend-permis-conduire/app/Http/Requests/Circuit/UpdateCircuitRequest.php`
  * **Description du Problème :**
    * La création d'un nouveau circuit échouait en HTTP 422 (`The libelle has already been taken.`) dès qu'un autre circuit portait déjà le même nom (`libelle`), même pour une entité (`nom_entite`), un type de permis ou une nationalité différente. De plus, `StoreCircuitRequest` et `UpdateCircuitRequest` utilisaient à tort le champ `nom` au lieu de `libelle`.
  * **Solution Mise en Œuvre :**
    * Scoping de la règle `Rule::unique('circuits', 'libelle')` sur le quadruplet `(libelle, nom_entite, type_permis, nationalite)`.
    * Correction du message français `libelle.unique` et alignement de `UpdateCircuitRequest` sur la colonne réelle `libelle`.
  * **Résultat :** Il est désormais possible de créer plusieurs circuits partageant un même libellé dès lors qu'ils ciblent une entité, un type de permis ou une nationalité distincts.

---

### [2026-12-05] - Centralisation Serveur des Règles de Création de Dossier (`DUPLICATA` & `DUPLICATAFICHEENREGISTREMENT`)

* **Composants/Projets concernés :** `projet04-backend-permis-conduire` & `projet07-frontend-auto-ecole-b`
  * **Fichiers créés / modifiés :**
    * Backend :
      * `app/Services/HPermisService.php` & `app/Http/Controllers/HPermisController.php`
      * `app/Services/DossierCreationService.php` *(nouveau)*
      * `app/Http/Requests/Dossier/StoreDossierRequest.php`
      * `app/Http/Controllers/Api/DossierController.php`
      * `routes/api.php`
      * `tests/Feature/DossierCreationRulesTest.php` *(nouveau)*
    * Frontend :
      * `src/modules/demande/types/index.ts`
      * `src/modules/demande/services/demande.service.ts`
      * `src/modules/demande/pages/NouvelleDemandeePage.tsx`
      * `src/modules/cnepc/forms/CreateDossierForm.tsx`, `types.ts`, `utils.ts`, `validation.ts`, `dossierCreationReadiness.ts`
      * `src/modules/cnepc/forms/steps/NumeroPermisStep.tsx`, `PermisInfoStep.tsx`, `PersonneFormStep.tsx`, `CandidatFormStep.tsx`, `FinalisationStep.tsx`
  * **Description du Problème :**
    * La logique métier de création de dossier était exécutée côté frontend, provoquant notamment la substitution du `X` en `B` sur les fiches d'enregistrement (`19991X00004`), l'obligation manuelle du permis `B` pour `F`/`A1`/`A`, l'absence d'interrogation unifiée de `h_e_permis` dans `HPermisController::index()`, et l'édition libre de champs devant provenir en lecture seule de `h_permis`.
  * **Solution Mise en Œuvre :**
    * **`HPermisService::search()` unifié :** Interrogation combinée et extensible de `h_permis`, `h_e_permis` et `registre_permis` avec déduplication et respect exact du caractère `X`.
    * **Moteur serveur `DossierCreationService` + `POST /api/dossiers/creation/verifier-permis` + validation dans `POST /api/dossiers` :**
      * **`DUPLICATAFICHEENREGISTREMENT` :** Format strict `^\d{5}X\d{5}$` (5 chiffres + `X` + 5 chiffres), conservation intégrale du `X` jusqu'à `dossiers.numero_permis`, `data_categorie` et transfert CNEDDT (`numero_driving_license`), et `numero_origine_permis` obligatoire (format libre selon pays).
      * **`DUPLICATA` & `DUPLICATAFICHEENREGISTREMENT` (règle de catégories) :** Sur les deux circuits, les catégories `C`, `D` et `E` exigent la présence du permis `B` dans l'historique (`h_permis` / `h_e_permis`), tandis que `F`, `A1` et `A` restent autorisées sans `B`.
      * **`DUPLICATA` (Permis rose) :** Rejet bloquant de tout numéro contenant `X`.
      * **Étapes 3, 4 et 5 :** Identité (`nom`, `prenom`, `date_naissance`, `lieu_naissance`, `nationalite`) et métadonnées permis (`lieu_obtention`, `date_obtention`, `date_validite`) verrouillées en lecture seule depuis les tables historiques (valeurs nulles tolérées) ; correspondance multi-catégories strictement filtrée sur `(nom, prenom, date_naissance, lieu_naissance)` avec pré-sélection par défaut ; conservation de `auto_ecole_id` et retrait de `formation_id` de tout le processus de création ; sélection obligatoire de `derniere_categorie` validée contre `h_permis` / `h_e_permis` pour déduire `referenciel_id` sans altérer `X`.
    * **Tests & Vérifications :** `tests/Feature/DossierCreationRulesTest.php` (`5 tests, 32 assertions`) et build frontend validés (`CreateDossierForm` + `NouvelleDemandeePage`).
  * **Résultat :** Les deux circuits de création de dossier sur permis existant sont désormais pilotés de façon déterministe et sécurisée par le backend.

---

### [2026-12-09] - Verrous de Création (Âge ≥ 17 ans / `h_permis`) & Suivi Complet des Paiements (`410` / `420` / `421`)

* **Composant/Projet concerné :** `projet04-backend-permis-conduire`
  * **Fichiers créés / modifiés :**
    * `database/migrations/2026_12_09_090000_add_statut_to_paiements_table.php` *(nouveau)*
    * `app/Exceptions/DossierHttpException.php` *(nouveau)*
    * `app/Models/Paiement.php`, `app/Models/Dossier.php`, `app/Http/Resources/PaiementResource.php`
    * `app/Services/DossierCreationService.php`, `app/Services/PaiementHistoriqueService.php`, `app/Services/WorkflowService.php`
    * `app/Http/Controllers/Api/DossierController.php`, `app/Http/Controllers/Api/DossierWorkflowController.php`, `app/Http/Controllers/Api/PaiementController.php`, `app/Http/Requests/Dossier/TransfertDossierRequest.php`
    * `tests/Feature/DossierCreationRulesTest.php`, `tests/Feature/WorkflowEngineTest.php`
  * **Fonctionnalités ajoutées :**
    * **Âge minimum à l'obtention (HTTP `410`) :** Vérification que l'usager avait au moins 17 ans à la date d'obtention de **toutes** les catégories sélectionnées (fallback sur `date_de_dobtention_du_permis` du dossier si `date_obtention` est `null` en base ; refus en `410` si absente ou `< 17` ans).
    * **Concordance `h_permis` (HTTP `421`) :** Vérification de correspondance `numero_permis`, `date_naissance`, `nom`, `prenom` contre `h_permis`/`h_e_permis`, en tolérant les corrections auditées par `MISE_A_JOUR` (`workflow_context['mise_a_jour_audits']`).
    * **Cycle de vie `paiements.statut` (`'non payer'` / `'payer'`) & verrou CNEDDT (HTTP `420`) :**
      * Écriture initiale (`ATTENTE-{code_paiement}`, `statut = 'non payer'`) dès le passage en `EN_ATTENTE_PAIEMENT` (`Dossier::saved`, `WorkflowService::executeTransition()`, `integrerSousCircuits()`).
      * Passage automatique à `'payer'` à la confirmation de paiement (`PaiementHistoriqueService::creerPaiement()`, `PaiementController::store()`).
      * En cas de `bypass_payment` / `force_bypass` autorisé, écriture/maintien de la ligne `'non payer'` faisant foi tout en laissant avancer ou transférer le dossier.
      * Blocage en **HTTP `420`** avant tout envoi CNEDDT (`/workflow/finaliser-cneddt` et `/dossiers/transfert`) si aucun paiement `'payer'` ne correspond au titulaire du dossier.

* **Composants/Projets concernés :** `projet04-backend-permis-conduire` & `projet07-frontend-auto-ecole-b`
  * **Modifications complémentaires (`2026-12-09`) :**
    * **Priorité au numéro de permis catégorie `B` (`DossierCreationService::prepareDuplicata`) :** En multi-catégories (`DUPLICATA`), la sélection de `derniere_categorie` sert uniquement à résoudre `referenciel_id` ; `dossiers.numero_permis` conserve systématiquement le numéro de la catégorie `B` dès lors que l'usager la détient dans la sélection (fallback sur le permis sélectionné uniquement si l'usager ne détient pas `B`).
    * **Bouton « Modifier » dossier réservé aux administrateurs :** Dans [`GestionDossierTable.tsx`](projet07-frontend-auto-ecole-b/src/modules/cnepc/tables/GestionDossierTable.tsx), [`ArchivedDossiersTable.tsx`](projet07-frontend-auto-ecole-b/src/modules/cnepc/tables/ArchivedDossiersTable.tsx) et [`CandidatsTable.tsx`](projet07-frontend-auto-ecole-b/src/modules/cnepc/tables/CandidatsTable.tsx), l'action « Modifier » / « Modifier dossier » est grisée (`disabled={!isAdmin}`) et bloquée dans le handler pour tout rôle non administrateur (`isAdminRole` élargi à `admin`, `superadmin`, `super_admin` dans [`roleHelpers.ts`](projet07-frontend-auto-ecole-b/src/modules/reception/utils/roleHelpers.ts)).

---

### [2026-12-09] - Optimisations Performances "Piste A" (Caches Redis Workflow/Schéma, Déduplication SQL, PDO Persistant & Frontend)

* **Composants/Projets concernés :** `projet04-backend-permis-conduire` & `projet07-frontend-auto-ecole-b`
  * **Diagnostic initial (mesures live vers Supabase `eu-north-1`) :**
    * Latence réseau de base mesurée : `~609 ms` par requête SQL (`SELECT 1`), `~2 349 ms` sur connexion froide, `~12 338,6 ms` (**14 requêtes SQL**) sur `WorkflowService::getWorkflowState()`, et `~2 025,8 ms` (**3 requêtes SQL**) sur `CircuitController::show()`.
    * 4 requêtes de schéma (`pg_class` / `pg_attribute`) partaient à chaque appel de `getWorkflowState()`, les contrôleurs de transitions/étapes ne partageaient pas de cache Redis pour les graphes de circuits/sous-circuits/tarifs, et `CircuitDetailPage.tsx` rechargeait les 6 endpoints après chaque édition.
  * **Optimisations appliquées :**
    1. **Cache schéma sécurisé (`PaiementHistoriqueService.php`, `DossierCreationService.php`) :** Mémorisation statique + Redis des sondes `Schema::hasTable` / `Schema::hasColumn` sur PostgreSQL (désactivée automatiquement sur driver `sqlite` pour préserver les tests en mémoire). Supprime 4 requêtes système (~3,2 s).
    2. **Cache Redis structures Workflow & RBAC (`WorkflowService.php`, `CircuitController.php`, `StatutController.php`, `Utilisateur.php`) :**
       * Mise en cache taggée `circuits` / `referentiels` / `role_has_permissions` pour `loadCircuitFull()`, candidats principaux `resolveCircuitForDossier()`, carte des sous-circuits `loadSousCircuitsMap()`, tarifs `loadSousCircuitTariffs()`, `CircuitController::show()` et `Utilisateur::canBypassWorkflow()`.
       * Création du trait [`FlushesCacheTags.php`](projet04-backend-permis-conduire/app/Models/Concerns/FlushesCacheTags.php) appliqué aux modèles `Circuit`, `Etape`, `Transition`, `Statut`, `Referentiel` et `RoleHasPermission` pour invalider automatiquement les tags Redis sur toute écriture Eloquent.
    3. **Déduplication intra-requête (`WorkflowService::getWorkflowState`) :** Mémo `requestEvalMemo` évitant de ré-interroger `paiements`, `documents` et `resultats` entre `$currentCheck` et chaque transition sortante.
    4. **Connexions PDO persistantes (`config/database.php`) :** Ajout de `PDO::ATTR_PERSISTENT => true` configurable via `DB_PERSISTENT` (défaut `true`) sur la connexion `pgsql` (session pooler port `5432`).
    5. **Refetch ciblé frontend (`CircuitDetailPage.tsx`) :** Chargement unique de `statuts`, `typeDocuments` et `roles` au montage (`fetchStaticRefs`) ; les ajouts/modifications/suppressions d'étapes ou transitions ne rechargent plus que `circuit`, `etapes` et `transitions` (`fetchCircuitData`).
  * **Mesures de Performances Réelles (Backend à chaud avec Redis) :**
    | Opération | Avant Piste A | Après Piste A | Gain |
    | :--- | :--- | :--- | :--- |
    | `WorkflowService::getWorkflowState()` | `12 338,6 ms` (**14 SQL**) | **`1 038,8 ms`** (**2 SQL**) | **-91,6 % (~12× plus rapide)** |
    | `CircuitController::show()` | `2 025,8 ms` (**3 SQL**) | **`4,1 ms`** (**0 SQL**) | **-99,8 % (~500× plus rapide)** |

---

## 6. Procédure de Démarrage Local

### Étape 0 - S'assurer que le conteneur Docker Redis tourne :
```powershell
docker start redis-server
# Si le conteneur n'existe pas encore :
# docker run -d --name redis-server -p 6379:6379 --restart unless-stopped redis:7-alpine

# MinIO (Stockage documents S3 port 9000 + Console Web port 9001)
docker start minio-server
# Si le conteneur n'existe pas encore :
# docker run -d --name minio-server -p 9000:9000 -p 9001:9001 -e MINIO_ROOT_USER=minioadmin -e MINIO_ROOT_PASSWORD=minioadmin --restart unless-stopped -v minio_data:/data elestio/minio:latest server /data --console-address :9001
```

### Étape 1 - Backend Laravel :
```powershell
cd "c:\Users\gervi\Desktop\Dossier Rengus\code-test\projet04-backend-permis-conduire"
php artisan serve --port=8000
```

### Étape 2 - Frontend React / Vite :
```powershell
cd "c:\Users\gervi\Desktop\Dossier Rengus\code-test\projet07-frontend-auto-ecole-b"
pnpm run dev
```

Accès à l'application dans le navigateur : **`http://localhost:3000`**

---

## 7. Guide pour les Prochaines Modifications

À chaque nouvelle modification, amélioration ou correctif sur cette branche `yaf-test-branch`, veillez à consigner l'entrée dans la section **5. Journal des Modifications** en suivant ce modèle :

```markdown
### [AAAA-MM-JJ] - Titre court de l'intervention
* **Composant/Projet concerné** :
  * Description du problème ou du besoin.
  * Solution mise en place (fichiers modifiés, fonctions ajoutées/ajustées).
  * Résultat ou impact sur les performances / fonctionnalités.
```

