# API de la passerelle IA Netmobile — contrat (v1)

Ce document s'adresse à l'équipe qui développe l'application des clients Netmobile (restaurants et autres). L'application n'appelle jamais l'API d'Anthropic directement : elle passe par cette passerelle, qui détient les clés, applique la charte Netmobile, contrôle les droits et les plafonds de chaque client, puis facture chaque demande à son client.

> **État : version 1, partiellement disponible.**
> L'authentification, l'idempotence, les erreurs et `GET /compte` sont stables.
> Les fonctions IA elles-mêmes (§ 7) arrivent avec l'étape 4 : leurs champs ne sont **pas encore figés**. Tant qu'une fonction n'est pas livrée, son adresse répond `404 unknown_feature` et elle n'apparaît pas dans `GET /compte`. Ne développez rien contre les corps de demande du § 7 avant leur publication.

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
| Langues par demande | 5 | `422 invalid_request` |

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

### `GET /compte` — disponible

État du client authentifié, à appeler par exemple pour afficher les fonctions disponibles et le budget restant.

```json
{
  "data": {
    "name": "Restaurant Le Lavoir",
    "active": true,
    "features": [
      { "key": "review_reply", "label": "Réponses aux avis" }
    ],
    "budget": { "month": "2026-12", "cap_eur": 15, "spent_eur": 3.42, "remaining_eur": 11.58 }
  }
}
```

`features` ne contient que les fonctions incluses dans la formule **et** déjà livrées.

### `POST /{fonction}` — à venir (étape 4)

| `fonction` | Libellé | Données conservées dans la demande envoyée à Claude |
|---|---|---|
| `site_text` | Textes du site (plats, produits, services, pages) | à préciser |
| `social_post` | Publications pour les réseaux sociaux | prix conservés ; e-mails et téléphones retirés |
| `review_reply` | Réponses aux avis | nom de l'auteur de l'avis retiré ; e-mails et téléphones retirés |
| `translation` | Traductions | prix conservés ; e-mails et téléphones retirés |
| `seo_geo_analysis` | Analyse SEO/GEO | à préciser |

Les corps de demande et de réponse de chaque fonction seront publiés ici à leur livraison.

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
| v1 (partielle) | 2026-12-05 | Authentification, idempotence, limites, erreurs, `GET /compte`. Fonctions IA à venir. |
