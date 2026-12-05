<?php

use App\Services\Ai\Gateway\Features\ReviewReply;
use App\Services\Ai\Gateway\Features\SeoGeoAnalysis;
use App\Services\Ai\Gateway\Features\SiteText;
use App\Services\Ai\Gateway\Features\SocialPost;
use App\Services\Ai\Gateway\Features\Translation;

/*
|--------------------------------------------------------------------------
| Claude API — prix et fonctions IA
|--------------------------------------------------------------------------
|
| Le compte Netmobile (clés API, taux, plafond global) est saisi dans
| Paramètres › IA (`ai_connections`), les réglages de chaque client dans
| Clients IA (`ai_customers`). Ce fichier ne contient aucun secret.
|
*/

return [

    /*
    | Grille de prix, en dollars par million de tokens (Claude API, routage
    | global, sans mode rapide ni traitement par lots). Un modèle absent de
    | cette grille ne peut pas être attribué à un client.
    |
    | Relevé du 2026-12-05 sur https://platform.claude.com/docs/en/about-claude/pricing
    | - cache_write : écriture de cache 5 minutes (1,25 × l'entrée) ;
    | - Claude Haiku 5.5 : tarif des requêtes jusqu'à 100 000 tokens d'entrée.
    |   Les limites d'entrée des fonctions (max_input_bytes) restent bien en
    |   dessous de ce seuil, au-delà duquel les prix sont 5 fois plus élevés.
    */
    'prices_checked_at' => '2026-12-05',

    'prices' => [
        'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
        'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125],
    ],

    /*
    | Fonctions IA. Chaque client se voit attribuer un modèle par fonction.
    | - scope : « site » pour les boutons du back-office de ce site (client
    |   interne Netmobile), « gateway » pour les clients de la passerelle ;
    | - max_tokens : plafond de sortie, réflexion comprise ;
    | - effort : profondeur de réflexion (low pour la rédaction courte) ;
    | - max_input_bytes : taille maximale du texte envoyé (HTML retiré) ;
    | - keeps_prices : les prix des données sont transmis et repris tels quels
    |   (sinon retirés et interdits) ; e-mails et téléphones toujours retirés ;
    | - handler (passerelle) : classe App\Services\Ai\Gateway\GatewayFeature ;
    |   tant qu'elle est absente, la fonction n'est pas proposée par l'API.
    */
    'features' => [
        'seo' => [
            'scope' => 'site',
            'label' => 'Référencement (balise title et meta description)',
            'max_tokens' => 2000,
            'effort' => 'low',
            'max_input_bytes' => 50000,
        ],
        'excerpt' => [
            'scope' => 'site',
            'label' => 'Description courte',
            'max_tokens' => 2000,
            'effort' => 'low',
            'max_input_bytes' => 50000,
        ],
        'alt_text' => [
            'scope' => 'site',
            'label' => 'Texte alternatif des images',
            'max_tokens' => 1500,
            'effort' => 'low',
            'max_input_bytes' => 10000,
        ],

        // Passerelle des clients (contrat : docs/API-PASSERELLE-IA.md). La sortie est
        // bornée pour tenir dans le délai de 60 s par tentative.
        'site_text' => [
            'scope' => 'gateway',
            'label' => 'Textes du site (plats, produits, services, pages)',
            'max_tokens' => 5000,
            'effort' => 'low',
            'max_input_bytes' => 16000,
            'keeps_prices' => false,
            'handler' => SiteText::class,
        ],
        'social_post' => [
            'scope' => 'gateway',
            'label' => 'Publications pour les réseaux sociaux',
            'max_tokens' => 4000,
            'effort' => 'low',
            'max_input_bytes' => 10000,
            'keeps_prices' => true,
            'handler' => SocialPost::class,
        ],
        'review_reply' => [
            'scope' => 'gateway',
            'label' => 'Réponses aux avis',
            'max_tokens' => 1500,
            'effort' => 'low',
            'max_input_bytes' => 8000,
            'keeps_prices' => false,
            'handler' => ReviewReply::class,
        ],
        'translation' => [
            'scope' => 'gateway',
            'label' => 'Traductions',
            'max_tokens' => 6000,
            'effort' => 'low',
            'max_input_bytes' => 6000,
            'keeps_prices' => true,
            'handler' => Translation::class,
        ],
        'seo_geo_analysis' => [
            'scope' => 'gateway',
            'label' => 'Analyse SEO/GEO',
            'max_tokens' => 5000,
            'effort' => 'medium',
            'max_input_bytes' => 60000,
            'keeps_prices' => false,
            'handler' => SeoGeoAnalysis::class,
        ],
    ],

    /*
    | Langues du site : une seule demande produit toutes ces langues.
    */
    'locales' => [
        'fr' => 'Français',
    ],

    /*
    | Langues par demande au plus : la réponse grandit avec leur nombre alors
    | que max_tokens est fixe.
    */
    'max_locales' => 5,

    /*
    | Langues proposées par la passerelle (code ISO 639-1 => nom).
    */
    'gateway_locales' => [
        'fr' => 'Français',
        'en' => 'Anglais',
        'es' => 'Espagnol',
        'de' => 'Allemand',
        'it' => 'Italien',
        'nl' => 'Néerlandais',
        'pt' => 'Portugais',
    ],

    /*
    | Passerelle : demandes par minute et par client, toutes fonctions confondues.
    */
    'gateway_requests_per_minute' => 30,

    /*
    | Charte imposée par Netmobile, prioritaire sur le complément saisi dans
    | le back-office. Modifiable uniquement par l'agence (déploiement).
    | La règle sur les prix est ajoutée selon la fonction (keeps_prices).
    */
    'agency_charter' => [
        'Écrire dans une langue correcte, claire et sans faute (en français sauf autre langue demandée), en vouvoyant le lecteur.',
        'Rester factuel : aucun superlatif gratuit, aucune promesse de résultat.',
        'N’utiliser que les faits fournis : ne jamais inventer de chiffre, de client, de référence, de certification ni de prix.',
        'Ne jamais mentionner de données personnelles de particuliers (nom, e-mail, téléphone, adresse) ; les coordonnées de l’établissement lui-même ne sont pas concernées.',
        'Respecter strictement les longueurs demandées.',
    ],

    /*
    | Le mois budgétaire est le mois civil dans ce fuseau horaire.
    */
    'timezone' => 'Europe/Paris',

    /*
    | Appel à l'API : délai par tentative (secondes) et nouvelles tentatives
    | du SDK (1 au plus : une tentative abandonnée peut être facturée).
    */
    'base_url' => 'https://api.anthropic.com',

    'timeout' => 60,

    'max_retries' => 1,

    /*
    | Demandes simultanées (statut « en cours ») : chacune occupe un processus
    | PHP-FPM jusqu'à ~2 minutes (2 essais de 60 s). Le pool de production
    | en compte 12 : la limite globale en laisse la moitié au reste du site.
    | Une demande « en cours » depuis plus de stale_after_seconds (processus
    | mort) n'est plus comptée ici, mais garde son coût maximal au budget.
    */
    'concurrency' => [
        'per_customer' => 2,
        'global' => 6,
        'stale_after_seconds' => 180,
    ],

];
