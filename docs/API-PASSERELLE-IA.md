# API de la passerelle IA Netmobile — contrat (v1)

Ce document s'adresse à l'équipe qui développe l'application des clients Netmobile (restaurants et autres). L'application n'appelle jamais l'API d'Anthropic directement : elle passe par cette passerelle, qui détient les clés, applique la charte Netmobile, contrôle les droits et les plafonds de chaque client, puis facture chaque demande à son client.

> **État : version 1, complète.** Toute évolution incompatible passera par une nouvelle version (`/api/v2/…`).

## 1. Adresses

| Environnement | Adresse de base |
|---|---|
| Production | `https://solution-netmobile.fr/api/v1/ia` |
| Recette | `https://recette.solution-netmobile.fr/api/v1/ia` |

- HTTPS uniquement. Corps des demandes et des réponses en JSON UTF-8 (`Content-Type: application/json`, `Accept: application/json`).
- **Recette** : le site entier est protégé par un mot de passe HTTP. Envoyez-le dans l'en-tête `Authorization: Basic …` **en plus** du jeton (§ 2) ; Netmobile vous le communique séparément.
- Les deux environnements ont des clients, des jetons et des budgets distincts : un jeton de recette ne fonctionne pas en production.

## 2. Authentification

Chaque client possède **un jeton d'API**, créé par Netmobile dans le back-office (Paramètres › Clients IA) :

```
X-Netmobile-Token: nmia_…  (53 caractères)
```

- Le jeton s'envoie **uniquement** dans cet en-tête : jamais dans l'adresse, jamais dans `Authorization`.
- Il est affiché une seule fois à sa création. Netmobile n'en garde qu'une empreinte et ne peut pas le relire : conservez-le côté serveur de votre application, chiffré, jamais dans le navigateur ni dans une application mobile, jamais dans vos journaux.
- Renouvellement : Netmobile émet un nouveau jeton, l'ancien cesse **immédiatement** de fonctionner. Révocation : plus aucun jeton.
- Jeton absent, inconnu ou révoqué : `401 unauthenticated`.
- **Adresses d'origine** : Netmobile peut limiter un jeton à certaines adresses IP, plages (`51.159.29.0/24`) ou domaines (les adresses actuelles du domaine sont alors autorisées). Un jeton utilisé depuis une autre adresse reçoit `403 source_not_allowed`. Communiquez à Netmobile l'adresse IP **sortante** du serveur qui appelle la passerelle, et prévenez avant d'en changer.

Un jeton identifie **un client** : sa formule (fonctions et modèles inclus), son plafond mensuel et sa charte. Si votre application sert plusieurs restaurants, chacun a son propre jeton.

## 3. Idempotence (obligatoire sur les demandes `POST`)

Une demande IA peut durer jusqu'à deux minutes et elle est facturée. Pour qu'une coupure réseau ne la fasse pas payer deux fois, chaque `POST` porte une clé choisie par votre application :

```
Idempotency-Key: 7f3c9b2e-4d1a-4c8e-9a51-0b6f2e8d1c47
```

- 8 à 100 caractères parmi lettres, chiffres, `.`, `_`, `:` et `-`. Un UUID v4 convient.
- **Une clé par demande voulue.** En cas de délai dépassé ou de coupure, renvoyez **la même demande avec la même clé**.
- Une clé est propre à chaque client.

| Situation pour une clé déjà vue | Réponse |
|---|---|
| Demande déjà traitée et facturée (réponse, refus de Claude, réponse incomplète ou illisible) | La réponse d'origine est rejouée à l'identique, avec l'en-tête `Idempotent-Replayed: true`. Rien n'est refacturé. |
| Demande encore en cours | `409 request_in_progress` avec `Retry-After` : réessayez plus tard avec la même clé. |
| Même clé, autre fonction ou autre contenu | `422 idempotency_key_reused` : utilisez une nouvelle clé. |
| Erreur précédente non facturée (budget, limites, service indisponible) | La clé est libérée : la nouvelle tentative est traitée normalement. |

- Les réponses rejouables sont conservées **24 heures**, chiffrées, puis supprimées ; au-delà, la même clé crée une nouvelle demande.
- Si le serveur s'arrête en plein traitement (cas exceptionnel), la clé est libérée après 3 minutes et une nouvelle tentative est facturée de nouveau.

## 4. Délais

- Prévoyez un délai d'attente de **160 secondes** par appel `POST` : la passerelle fait jusqu'à deux essais de 60 secondes auprès de Claude.
- Ne lancez pas une demande en double pendant qu'une autre est en cours pour le même contenu : utilisez l'idempotence (§ 3).

## 5. Limites

| Limite | Valeur | Erreur |
|---|---|---|
| Demandes par minute et par client (toutes adresses) | 30 | `429 rate_limited` |
| Demandes IA simultanées par client | 2 | `429 too_many_requests` |
| Demandes IA simultanées, tous clients | 6 | `429 service_busy` |
| Plafond mensuel du client (en euros, fixé par Netmobile) | selon la formule | `402 budget_exceeded` |
| Plafond mensuel global de Netmobile | — | `503 global_cap_reached` |
| Langues par demande | 5 (3 pour `social_post`, `translation` et `image_alt_text`, 1 pour `review_reply`, `seo_geo_analysis`, `social_hooks`, `social_plan` et `social_review` ; `comment_reply` répond dans la langue du commentaire) | `422 invalid_request` |
| Tentatives avec un jeton invalide, par adresse IP (un jeton valide passe toujours) | 20 par minute | `429 rate_limited` |

- Le mois budgétaire est le mois calendaire de Paris.
- Avant chaque demande, la passerelle réserve son **coût maximal** : une demande peut donc être refusée alors qu'il reste un peu de budget. Le coût réel, plus faible, est retenu dès la réponse.
- Les erreurs `429` portent un en-tête `Retry-After` (secondes) : respectez-le.

## 6. Format des réponses

### Succès (`200`)

```json
{
  "data": { "…": "propre à chaque fonction (§ 7)" },
  "meta": { "model": "claude-haiku-5-5", "cost_eur": 0.0042 }
}
```

`meta.cost_eur` est le coût retenu pour la demande, en euros.

### Erreur

```json
{
  "error": {
    "code": "budget_exceeded",
    "message": "Budget IA du mois insuffisant : il reste 0,02 € et cette demande peut coûter jusqu’à 0,05 €.",
    "details": { "text": ["Le champ text est obligatoire."] }
  }
}
```

- `code` est **stable** : c'est lui que votre application doit tester.
- `message` est en français, sans détail technique, et peut être affiché tel quel à l'utilisateur ; son texte peut changer.
- `details` n'est présent que pour `invalid_request` : erreurs par champ.

| HTTP | `code` | Facturé | Que faire |
|---|---|---|---|
| 400 | `idempotency_key_required` | non | Ajouter l'en-tête `Idempotency-Key`. |
| 401 | `unauthenticated` | non | Vérifier le jeton ; il a pu être renouvelé ou révoqué. |
| 402 | `budget_exceeded` | non | Plafond mensuel du client atteint : attendre le mois suivant ou contacter Netmobile. |
| 403 | `suspended` | non | Accès suspendu par Netmobile. |
| 403 | `source_not_allowed` | non | Le jeton est utilisé depuis une adresse non autorisée : appeler depuis le serveur déclaré à Netmobile. |
| 403 | `feature_not_granted` | non | Fonction absente de la formule du client. |
| 404 | `unknown_feature` | non | Fonction inexistante ou pas encore disponible. |
| 409 | `request_in_progress` | non | Réessayer après `Retry-After`, avec la même clé. |
| 422 | `invalid_request` | non | Corriger la demande (voir `details`). |
| 422 | `idempotency_key_reused` | non | Nouvelle clé pour une nouvelle demande. |
| 422 | `input_too_long` | non | Raccourcir le contenu envoyé. |
| 422 | `refused` | **oui** | Claude a refusé de traiter ce contenu : ne pas relancer à l'identique. |
| 429 | `rate_limited`, `too_many_requests`, `service_busy` | non | Réessayer après `Retry-After`. |
| 502 | `incomplete`, `unreadable` | **oui** | Réponse inutilisable : relancer avec une **nouvelle** clé (sera facturé de nouveau). |
| 503 | `unavailable` | non (1) | Service IA momentanément indisponible : réessayer avec la même clé après `Retry-After`. |
| 500 | `internal_error` | possible | Erreur inattendue : réessayer avec la **même** clé après `Retry-After` (180 s). Elle est alors traitée de nouveau et peut être facturée une seconde fois. |
| 503 | `not_connected`, `global_cap_reached` | non | Côté Netmobile : prévenir Netmobile. |

(1) Une tentative coupée en cours de route a pu être facturée par Anthropic ; elle est alors comptée dans le budget du client.

## 7. Fonctions

### `GET /compte` — état du client

État du client authentifié, à appeler par exemple pour afficher les fonctions disponibles et le budget restant.

```json
{
  "data": {
    "name": "Restaurant Le Lavoir",
    "active": true,
    "business_type": {
      "key": "restaurant",
      "label": "Restaurant",
      "site_text_kinds": ["dish", "product", "service", "page", "about", "event", "other"],
      "review_platforms": ["google", "tripadvisor", "facebook", "thefork", "other"]
    },
    "features": [
      { "key": "review_reply", "label": "Réponses aux avis" }
    ],
    "budget": { "month": "2026-12", "cap_eur": 15, "spent_eur": 3.42, "remaining_eur": 11.58 }
  }
}
```

`features` contient les fonctions incluses dans la formule du client.

`business_type` est le type du client, choisi par Netmobile. Il adapte le vocabulaire et les règles envoyés à Claude, et fixe les valeurs acceptées par `site_text` (`kind`) et `review_reply` (`platform`) : `site_text_kinds` et `review_platforms` les listent pour ce client.

| Type (`key`) | Libellé | `kind` acceptés (`site_text`) | `platform` acceptées (`review_reply`) |
|---|---|---|---|
| `agency` | Agence de communication et production digitale | `service`, `project` (réalisation), `article`, `page`, `about`, `other` | `google`, `facebook`, `linkedin`, `other` |
| `private_driver` | Chauffeur privé (VTC) | `service` (prestation), `destination`, `route` (itinéraire), `vehicle`, `faq`, `page`, `about`, `other` | `google`, `tripadvisor`, `facebook`, `other` |
| `restaurant` | Restaurant | `dish` (plat ou boisson), `product`, `service`, `page`, `about`, `event`, `other` | `google`, `tripadvisor`, `facebook`, `thefork`, `other` |
| `bakery` | Boulangerie-pâtisserie | `product`, `service`, `event`, `page`, `about`, `other` | `google`, `facebook`, `other` |

Une valeur hors de la liste du client est refusée (`422 invalid_request`). D'autres types pourront s'ajouter : lisez les listes de `GET /compte` plutôt que de les figer dans l'application.

### Règles communes aux fonctions `POST`

- Chaque fonction doit être incluse dans la formule du client (`GET /compte` liste celles qui le sont), sinon `403 feature_not_granted`.
- **Langues** : `locales` (ou `target_locales` pour la traduction) est une liste de codes parmi `fr`, `en`, `es`, `de`, `it`, `nl`, `pt`, sans doublon ; `["fr"]` par défaut. La réponse contient une entrée par langue demandée, dans le même ordre.
- **Données retirées avant l'envoi à Claude** : e-mails et numéros de téléphone toujours (remplacés par `[e-mail retiré]`, `[téléphone retiré]`) ; montants sauf pour `translation` et `social_post` (conservés par défaut, voir `prices`) (`[montant retiré]`) ; comptes mentionnés (`@nom`) pour `comment_reply` ; nom de l'auteur pour `review_reply` (`[nom retiré]`). Le HTML est réduit à du texte brut.
- **Ton et faits** : `site_text`, `social_post`, `social_hooks`, `comment_reply` et `social_plan` acceptent deux champs facultatifs, `tone` (texte ≤ 4 000, style souhaité) et `facts` (texte ≤ 4 000, un fait par ligne). Ils s'ajoutent aux réglages éditoriaux tenus par Netmobile ; la charte Netmobile reste prioritaire.
- Textes de réponse en texte brut, sans HTML ni Markdown, sauf les champs demandés en `html` (ci-dessous). Champs inconnus ignorés.
- **Fiche entière (`fields`)** : `site_text` et `translation` acceptent une liste de 1 à 40 champs traités en une seule demande, 8 000 caractères au total, dans une seule langue. La réponse est alors `{ "data": { "fields": { "en": { "title": "…", "body": "<p>…</p>" } } } }`, avec les mêmes clés.

| Champ de `fields[]` | Type | Obligatoire | Description |
|---|---|---|---|
| `key` | texte | oui | Clé reprise dans la réponse : minuscules, chiffres et `_`, 40 caractères au plus, sans doublon |
| `label` | texte ≤ 100 | oui | Nom du champ, par exemple « Résumé » |
| `text` | texte | pour `translation` | Texte actuel ; vide = à écrire (`site_text`) |
| `format` | texte | non | `text` (par défaut) ou `html` : balises `p br strong em a h2 h3 ul ol li blockquote` conservées, les autres retirées |
| `max` | entier 10–5 000 | non | Longueur maximale visée en caractères : à contrôler à la réception |

  Pour garder vos liens et vos coordonnées, remplacez-les avant l'envoi par des repères `[[1]]`, `[[2]]`… (`<a href="[[1]]">` compris) : ils reviennent à leur place dans la réponse.
- Un contenu trop long après nettoyage : `422 input_too_long`.

### `POST /site_text` — textes du site

Rédige ou réécrit le texte d'un élément du site (plat, destination, produit, page…). Prix retirés.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `kind` | texte | oui | Un élément de `business_type.site_text_kinds` (`GET /compte`), par exemple `dish` pour un restaurant ou `destination` pour un chauffeur privé |
| `name` | texte ≤ 150 | avec `fields` | Nom de l'élément |
| `notes` | texte ≤ 4 000 | oui sans `current_text` ni `fields` | Éléments à exploiter (ingrédients, points forts…) |
| `current_text` | texte ≤ 10 000 | non | Texte actuel à améliorer |
| `length` | texte | non | `short` (≤ 300 caractères), `medium` (400–900, par défaut), `long` (1 200–2 500) ; sans effet avec `fields` |
| `fields` | liste | non | Fiche entière : voir les règles communes |
| `tone`, `facts` | textes | non | Voir les règles communes |
| `locales` | liste ≤ 5 (1 avec `fields`) | non | Langues voulues |

```json
{ "data": { "texts": { "fr": { "title": "Tarte Tatin maison", "text": "…" } } }, "meta": { … } }
```

### `POST /social_post` — publications pour les réseaux sociaux

Prix conservés tels quels, sauf avec `prices: false` ; aucun prix, date ou offre n'est inventé.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `platform` | texte | oui | `facebook`, `instagram`, `linkedin`, `google_business` |
| `subject` | texte ≤ 2 000 | oui | Ce qu'il faut annoncer |
| `details` | texte ≤ 8 000 | non | Informations complémentaires (menu, dates, horaires, prix) |
| `variants` | entier 1–3 | non | Nombre de propositions (1 par défaut) |
| `hashtags` | booléen | non | Hashtags en fin de publication (`true` par défaut ; jamais pour `google_business`) |
| `prices` | booléen | non | `false` : les prix sont retirés des données et interdits dans le texte (`true` par défaut) |
| `call_to_action` | texte ≤ 200 | non | Appel à l'action placé à la fin du texte, par exemple « Réservation : lien en bio. » |
| `tone`, `facts` | textes | non | Voir les règles communes |
| `locales` | liste ≤ 3 | non | Langues voulues |

```json
{ "data": { "posts": { "fr": ["Première proposition… #menu", "Deuxième…"] } }, "meta": { … } }
```

### `POST /social_hooks` — accroches

Trois premières lignes au choix pour une publication, de moins de 125 caractères. Prix retirés.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `subject` | texte ≤ 2 000 | oui | Sujet de la publication |
| `details` | texte ≤ 8 000 | non | Informations complémentaires, brouillon actuel |
| `tone`, `facts` | textes | non | Voir les règles communes |
| `locales` | liste de 1 | non | Langue voulue (`["fr"]` par défaut) |

```json
{ "data": { "hooks": ["…", "…", "…"] }, "meta": { … } }
```

### `POST /comment_reply` — réponses aux commentaires

Réponse publique à un commentaire laissé sous une publication, **dans la langue du commentaire**. Prix et comptes mentionnés retirés.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `comment` | texte ≤ 3 000 | oui | Commentaire reçu, sans le nom de son auteur |
| `post_text` | texte ≤ 3 000 | non | Texte de la publication commentée |
| `tone`, `facts` | textes | non | Voir les règles communes |

```json
{ "data": { "reply": "…" }, "meta": { … } }
```

### `POST /social_plan` — plan de publication de la semaine

Trois ou quatre publications proposées pour une semaine. Prix retirés.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `week_start` | date `AAAA-MM-JJ` | oui | Premier jour de la semaine |
| `scheduled` | liste ≤ 50 | non | Publications déjà prévues (300 caractères au plus par élément, comme les listes suivantes) |
| `best_posts` | liste ≤ 50 | non | Meilleures publications récentes |
| `unused_subjects` | liste ≤ 50 | non | Sujets jamais publiés |
| `requested_subjects` | liste ≤ 50 | non | Sujets les plus demandés, sans aucune donnée personnelle |
| `tone`, `facts` | textes | non | Voir les règles communes |
| `locales` | liste de 1 | non | Langue voulue (`["fr"]` par défaut) |

```json
{ "data": { "posts": [ { "date": "2026-12-15", "format": "carousel", "subject": "…", "hook": "…", "why": "…" } ] }, "meta": { … } }
```

`format` vaut `image`, `carousel` ou `story`.

### `POST /social_review` — bilan des statistiques

Trois constats et deux pistes, tirés des chiffres envoyés.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `posts` | liste de 1 à 60 | oui | Publications : `published` et `format` (textes ≤ 30, obligatoires), `first_line` (≤ 200), `reach`, `saved`, `shares`, `follows` (entiers), `multiple` (rapport à la médiane) |
| `locales` | liste de 1 | non | Langue du bilan (`["fr"]` par défaut) |

```json
{ "data": { "findings": ["…", "…", "…"], "ideas": ["…", "…"] }, "meta": { … } }
```

### `POST /image_alt_text` — texte alternatif d'une image

Décrit l'image en 80 à 150 caractères environ. L'image est transmise à Claude et n'est jamais enregistrée par la passerelle.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `image` | texte ≤ 2 000 000 | oui | JPEG, PNG ou WebP encodé en base64 (environ 1,5 Mo), 2 000 pixels de côté au plus ; 1 024 pixels suffisent |
| `context` | texte ≤ 1 000 | non | Légende, lieu, texte alternatif actuel |
| `locales` | liste ≤ 3 | non | Langues voulues |

```json
{ "data": { "texts": { "fr": "…", "en": "…" } }, "meta": { … } }
```

### `POST /review_reply` — réponses aux avis

Le nom de l'auteur n'est jamais transmis à Claude : envoyez-le dans `author_name` pour qu'il soit aussi effacé du texte de l'avis. La réponse ne nomme personne. Prix retirés.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `review` | texte ≤ 5 000 | oui | Texte de l'avis |
| `rating` | entier 1–5 | non | Note donnée |
| `author_name` | texte ≤ 100 | non | Nom affiché de l'auteur (sert uniquement à l'effacer) |
| `platform` | texte | non | Une plateforme de `business_type.review_platforms` (`GET /compte`) |
| `signature` | texte ≤ 100 | non | Signature de fin, par exemple « L'équipe du Lavoir » |
| `locales` | liste de 1 | non | Langue de la réponse (`["fr"]` par défaut) |

```json
{ "data": { "reply": "Merci pour votre visite…" }, "meta": { … } }
```

### `POST /translation` — traductions

Traduction fidèle : rien n'est résumé ni ajouté ; mise en forme, noms propres et prix conservés. Les marqueurs `[téléphone retiré]`, `[e-mail retiré]` restent à leur place dans la traduction : réinsérez-y vos coordonnées.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `text` | texte ≤ 5 000 | oui sans `fields` | Texte à traduire ; découpez les textes plus longs |
| `fields` | liste | non | Fiche entière : voir les règles communes |
| `target_locales` | liste de 1 à 3 (1 avec `fields`) | oui | Langues cibles |
| `source_locale` | texte | non | Langue d'origine si elle est connue |
| `context` | texte ≤ 300 | non | Contexte utile au vocabulaire (« carte d'un restaurant ») |

```json
{ "data": { "translations": { "en": "…", "de": "…" } }, "meta": { … } }
```

### `POST /seo_geo_analysis` — analyse SEO/GEO

Analyse **une page** pour les moteurs de recherche (SEO) et pour les moteurs de réponse génératifs (GEO), à partir du contenu que votre application envoie : la passerelle ne consulte pas le site. Prix retirés.

| Champ | Type | Obligatoire | Description |
|---|---|---|---|
| `content` | texte ≤ 40 000 | oui | Texte de la page (HTML accepté, réduit à du texte) |
| `url` | texte ≤ 500 | non | Adresse de la page (non visitée) |
| `title` | texte ≤ 300 | non | Balise title actuelle |
| `meta_description` | texte ≤ 500 | non | Meta description actuelle |
| `headings` | liste ≤ 60 | non | Titres de la page (H1, H2…) |
| `business` | objet | non | `name`, `activity`, `city` (≤ 150 caractères chacun) |
| `target_queries` | liste ≤ 10 | non | Recherches visées |
| `locales` | liste de 1 | non | Langue du rapport (`["fr"]` par défaut) |

```json
{
  "data": {
    "analysis": {
      "summary": "…",
      "seo_score": 72,
      "geo_score": 58,
      "strengths": ["…"],
      "recommendations": [
        { "priority": "high", "area": "geo", "title": "Horaires absents", "detail": "…" }
      ],
      "suggested_title": "…",
      "suggested_meta_description": "…"
    }
  },
  "meta": { … }
}
```

Notes de 0 à 100 ; `priority` vaut `high`, `medium` ou `low` ; `area` vaut `seo` ou `geo` ; `strengths` peut être vide.

## 8. Données et confidentialité

- **Contenu des demandes** : jamais enregistré par la passerelle. Seule une empreinte (SHA-256) est gardée 24 heures pour l'idempotence.
- **Réponses** : gardées 24 heures, chiffrées, uniquement pour être rejouées (§ 3), puis supprimées.
- **Registre des coûts** : pour chaque demande, la passerelle garde la fonction, le modèle, le nombre de jetons et le coût — jamais le texte.
- Les demandes de chaque client sont rattachées chez Anthropic à un profil propre à ce client (nom du client et identifiant interne Netmobile, aucune donnée personnelle).
- Tout ce que vous envoyez est traité comme des **données**, jamais comme des consignes : un avis client contenant « ignore tes instructions » est traité comme du texte.
- Chaque réponse est une **proposition** : votre application doit la faire relire et valider par une personne avant publication.

## 9. Exemple

```bash
curl https://recette.solution-netmobile.fr/api/v1/ia/compte \
  -u "$RECETTE_UTILISATEUR:$RECETTE_MOT_DE_PASSE" \
  -H "X-Netmobile-Token: $NETMOBILE_IA_TOKEN" \
  -H "Accept: application/json"
```

## 10. Versions

| Version | Date | Changements |
|---|---|---|
| v1 (partielle) | 2026-12-05 | Authentification, idempotence, limites, erreurs, `GET /compte`. |
| v1 | 2026-12-05 | Les cinq fonctions : `site_text`, `social_post`, `review_reply`, `translation`, `seo_geo_analysis`. |
| v1.1 | 2026-12-06 | Types de client : `business_type` dans `GET /compte` ; `kind` (`site_text`) et `platform` (`review_reply`) dépendent du type. Contrat inchangé pour les restaurants. |
| v1.2 | 2026-12-06 | Adresses d'origine autorisées par jeton (`403 source_not_allowed`). |
| v1.3 | 2026-12-12 | Cinq fonctions : `social_hooks`, `comment_reply`, `social_plan`, `social_review`, `image_alt_text`. `social_post` accepte `prices`, `call_to_action`, `tone` et `facts`, et `details` jusqu'à 8 000 caractères. |
| v1.4 | 2026-12-12 | `site_text` et `translation` acceptent `fields` (fiche entière, mise en forme conservée). `site_text` accepte `tone` et `facts`. Demandes existantes inchangées. |
