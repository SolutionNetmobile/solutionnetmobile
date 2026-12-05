<?php

/*
|--------------------------------------------------------------------------
| Claude API — raccordement, prix et fonctions IA
|--------------------------------------------------------------------------
|
| La fiche de raccordement (plafond, taux, modèles) et la clé API sont
| saisies dans Paramètres › IA et stockées dans `ai_connections`.
| Ce fichier ne contient aucun secret.
|
*/

return [

    /*
    | Versions de la fiche de raccordement prises en charge.
    */
    'sheet_versions' => [1],

    /*
    | Grille de prix, en dollars par million de tokens (Claude API, routage
    | global, sans mode rapide ni traitement par lots). Un modèle absent de
    | cette grille est refusé dans la fiche.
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
    | Fonctions IA du site (clés de `models` dans la fiche).
    | - max_tokens : plafond de sortie, réflexion comprise ;
    | - effort : profondeur de réflexion (low pour la rédaction courte) ;
    | - max_input_bytes : taille maximale du texte envoyé (HTML retiré).
    */
    'features' => [
        'seo' => [
            'label' => 'Référencement (balise title et meta description)',
            'max_tokens' => 2000,
            'effort' => 'low',
            'max_input_bytes' => 50000,
        ],
        'excerpt' => [
            'label' => 'Description courte',
            'max_tokens' => 2000,
            'effort' => 'low',
            'max_input_bytes' => 50000,
        ],
        'alt_text' => [
            'label' => 'Texte alternatif des images',
            'max_tokens' => 1500,
            'effort' => 'low',
            'max_input_bytes' => 10000,
        ],
    ],

    /*
    | Langues du site : une seule demande produit toutes ces langues.
    */
    'locales' => [
        'fr' => 'Français',
    ],

    /*
    | Charte imposée par Netmobile, prioritaire sur le complément saisi dans
    | le back-office. Modifiable uniquement par l'agence (déploiement).
    */
    'agency_charter' => [
        'Écrire en français correct, clair et sans faute, en vouvoyant le lecteur.',
        'Rester factuel : aucun superlatif gratuit, aucune promesse de résultat.',
        'N’utiliser que les faits fournis : ne jamais inventer de chiffre, de client, de référence, de certification ni de prix.',
        'Ne jamais mentionner de prix ni de données personnelles.',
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

];
