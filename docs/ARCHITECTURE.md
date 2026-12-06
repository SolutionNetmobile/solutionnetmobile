# Architecture — Solution Netmobile

## Vue d'ensemble

```
Navigateur ──► Laravel (routes/web.php)
                 ├─ Site public : contrôleurs fins → services → vues Blade (composants)
                 └─ /admin : panel Filament 5 (ressources, pages, widgets)
                        │
                 Services métier (app/Services)
                        │
                 Eloquent ──► MariaDB (InnoDB, utf8mb4)
                 Cache (database / redis) ← paramètres et contenus publics
```

## Organisation du code

| Dossier | Rôle |
| --- | --- |
| `app/Enums` | Statuts des prospects, types de projet, budgets, types de notes, statuts de page, rôles. |
| `app/Models` | Modèles Eloquent ; `Concerns/` : vidage du cache public et URLs des médias. |
| `app/Http/Controllers` | `HomeController`, `PrestationController`, `PageController`, `ContactController`, `SeoController`. |
| `app/Http/Requests` | `StoreContactRequest` : validation, nettoyage et anti-spam du formulaire. |
| `app/Services` | `SettingsService` (paramètres en cache), `PublicContentService` (contenus publics en cache), `ContactService` (enregistrement, notification, purge RGPD), `ContactExporter` (CSV), `DashboardStatistics`, `ImageOptimizer` (WebP, contrôle des SVG). `Ai/` : compte Netmobile (`AiSettingsService`), clients IA (`AiCustomerService` : réglages, jetons d’API, profil Anthropic du client), garde-fou budgétaire (`AiBudget`, `AiCost`), point d’appel unique (`AiAssistant` derrière l’interface `ClaudeGateway`, implémentée par `AnthropicClaudeGateway` avec le SDK officiel), fonctions IA du site (`AiWriter`). `Ai/Gateway/` : passerelle des clients (`AiIdempotency`, `GatewayError` et ses codes stables, interface `GatewayFeature` d’une fonction ; `Features/` : les cinq fonctions). `AiUsageReport` : consommation par mois (par client, par jour, par fonction), derniers refus et erreurs, export CSV pour la facturation. `AiDataCleaner` : données envoyées à Claude (texte brut ; e-mails et téléphones toujours retirés, prix selon la fonction, nom de l’auteur d’un avis). |
| `app/Policies` | `ModulePolicy` traduit les droits Laravel (viewAny, create…) en permissions `module.action`. |
| `app/Support` | `Permissions` (source unique des permissions par rôle), `Html` (nettoyage du texte riche). |
| `app/Filament` | Ressources, pages de paramètres, widgets, champs réutilisables (`Support/Fields`). |
| `resources/views/components` | Composants Blade : `layouts/app`, `site/header`, `site/footer`, `site/logo`, `site/icon`, `button`, `section-heading`, `prestation-card`, `client-logo`, `cta`, `contact-form`, `form/field`, `hero-illustration`. |
| `resources/views/pages` | Accueil, détail d'une prestation, page de contenu. |
| `config/site.php` | Couleurs de marque, valeurs par défaut des paramètres, icônes disponibles. |
| `config/ai.php` | Grille de prix Claude (date du relevé), fonctions IA (`scope` site ou passerelle, `max_tokens`, effort, taille d’entrée), langues, charte Netmobile, délai et nouvelles tentatives, demandes simultanées autorisées (par client et au total), langues par demande et langues de la passerelle, demandes par minute de la passerelle ; par fonction de la passerelle : `keeps_prices` et classe `handler`. |

Les couleurs du site public sont définies une seule fois dans `resources/css/app.css` (`@theme`).
Le panel Filament lit `config/site.php`.

## Modèle de données

| Table | Contenu | Points clés |
| --- | --- | --- |
| `users` | Comptes du back-office | `is_active`, `last_login_at` |
| `roles`, `permissions`, `model_has_roles`, `role_has_permissions`… | Spatie Permission | 3 rôles, 29 permissions |
| `prestations` | Prestations | `slug` unique, `sort_order`, `is_published`, SEO, soft deletes |
| `methodologies` | Étapes de la démarche | `sort_order`, `is_active` |
| `clients` | Références clients | logo, URL, `sort_order`, `is_active`, soft deletes |
| `pages` | Pages de contenu (légales…) | `slug` unique, `status` (brouillon/publié), `published_at`, SEO, soft deletes |
| `contacts` | Demandes / prospects | statut, `archived_at`, `privacy_accepted_at`, soft deletes, index de recherche |
| `contact_notes` | Notes internes et historique | FK `contact_id` (cascade), FK `user_id` (null on delete), `type` |
| `site_settings` | Paramètres clé/valeur | `key` unique, `group` |
| `ai_connections` | Compte Netmobile (une ligne) | clés API chiffrées des organisations Netmobile et Clients (jamais réaffichées), taux $ → €, plafond global et seuil d’alerte |
| `ai_customers` | Clients IA | type de client (`business_type`, liste dans `config/ai.php` : vocabulaire et règles du secteur), plafond mensuel, seuil, fonctions accordées avec leur modèle, complément de charte, faits autorisés, statut, empreinte SHA-256 du jeton d’API ; `is_internal` = le site de l’agence ; jamais supprimés (suspendus) |
| `ai_connection_logs` | Journal du compte et des clients IA | auteur, client concerné, type de changement, réglages enregistrés (jamais une clé ni un jeton) |
| `ai_gateway_requests` | Clés d’idempotence de la passerelle | client, clé, fonction, empreinte SHA-256 de la demande, réponse facturée chiffrée ; supprimées après 24 h (`ai:purge-gateway-requests`, toutes les heures) |
| `ai_calls` | Registre des appels à Claude | client, statut, tokens, coût en $ et en €, objet concerné ; aucun contenu de demande ; modifié une seule fois (réserve → coût réel), jamais supprimé |

Relations : `Contact hasMany ContactNote`, `ContactNote belongsTo Contact` et `belongsTo User (author)`,
`User` ↔ `Role` via Spatie.

Chaque changement de statut d'un prospect crée automatiquement une entrée `status_change` dans son historique.

## Rôles et permissions

| Permission | Super admin | Admin | Éditeur |
| --- | :---: | :---: | :---: |
| Prestations, méthodologie, clients, pages (consulter/créer/modifier/supprimer) | ✓ | ✓ | ✓ |
| Présentation de l'agence | ✓ | ✓ | ✓ |
| Prospects (consulter/modifier/supprimer/exporter) | ✓ | ✓ | — |
| Paramètres du site | ✓ | ✓ | — |
| Paramètres › IA : clés API, taux, plafond global | ✓ | lecture | — |
| Clients IA : création, plafond, fonctions, suspension, jeton | ✓ | lecture | — |
| Clients IA : complément de charte, faits autorisés | ✓ | ✓ | — |
| Suivi IA : consommation par mois, export CSV | ✓ | ✓ | — |
| Boutons « Proposer avec l’IA » (`ai.use`) | ✓ | ✓ | ✓ |

Les clients de la passerelle ne sont pas des utilisateurs du back-office : ils appellent `/api/v1/ia/…` avec leur jeton (en-tête `X-Netmobile-Token`, contrat : `docs/API-PASSERELLE-IA.md`).
| Utilisateurs | ✓ | ✓ (sauf super admins) | — |
| Rôles & permissions | ✓ | — | — |

Les permissions des rôles Administrateur et Éditeur se modifient dans *Administration → Rôles & permissions*.
Le super administrateur a tous les droits (`Gate::before`). Un compte désactivé perd immédiatement l'accès.

## Cache

- `site_settings.all` : paramètres, vidé à chaque enregistrement depuis l'administration.
- `public.prestations`, `public.methodologies`, `public.clients` : vidés automatiquement à chaque création,
  modification, suppression ou restauration (trait `FlushesPublicContentCache`).
- Le cache ne stocke que des tableaux, jamais d'objets PHP sérialisés (`cache.serializable_classes = false`).

## Sécurité

- CSRF sur tous les formulaires ; validation serveur systématique ; requêtes Eloquent paramétrées.
- Texte riche nettoyé par `symfony/html-sanitizer` avant affichage ; tout le reste est échappé par Blade.
- Téléversements : types MIME autorisés, taille maximale, renommage aléatoire, conversion des JPG/PNG en WebP,
  refus des SVG contenant scripts, gestionnaires d'événements ou liens externes.
- Connexion à l'administration limitée en nombre de tentatives (Filament). Mots de passe d'au moins
  12 caractères avec majuscules, minuscules et chiffres.
- En-têtes `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, et HSTS en HTTPS.
- Export CSV protégé contre l'injection de formules.
