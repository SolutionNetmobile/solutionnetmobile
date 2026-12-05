<?php

namespace App\Services\Ai;

use DateTimeImmutable;
use JsonException;

/**
 * Connection sheet issued by the agency for this site (format version 1, no secret).
 *
 * @phpstan-type SheetShape array{
 *     version: int,
 *     client: string,
 *     workspace_id: string,
 *     api_key_id: string,
 *     monthly_cap_eur: float,
 *     usd_to_eur: float,
 *     alert_threshold: float,
 *     models: array<string, string>,
 *     issued_at: string
 * }
 */
final readonly class ConnectionSheet
{
    /**
     * Top-level fields of the format, in their documented order.
     *
     * @var array<int, string>
     */
    public const array FIELDS = [
        'version', 'client', 'workspace_id', 'api_key_id', 'monthly_cap_eur',
        'usd_to_eur', 'alert_threshold', 'models', 'issued_at',
    ];

    /**
     * @param  array<string, string>  $models  AI feature => model id
     */
    public function __construct(
        public int $version,
        public string $client,
        public string $workspaceId,
        public string $apiKeyId,
        public float $monthlyCapEur,
        public float $usdToEur,
        public float $alertThreshold,
        public array $models,
        public DateTimeImmutable $issuedAt,
    ) {}

    /**
     * @param  array<int, int>  $supportedVersions
     * @param  array<int, string>  $pricedModels
     * @param  array<int, string>  $features
     *
     * @throws InvalidConnectionSheet
     */
    public static function fromJson(string $json, array $supportedVersions, array $pricedModels, array $features): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidConnectionSheet::because('La fiche n’est pas un JSON valide.');
        }

        if (! is_array($data) || array_is_list($data)) {
            throw InvalidConnectionSheet::because('La fiche doit être un objet JSON.');
        }

        return self::fromArray($data, $supportedVersions, $pricedModels, $features);
    }

    /**
     * Validate every field; the first faulty field refuses the whole sheet.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<int, int>  $supportedVersions
     * @param  array<int, string>  $pricedModels
     * @param  array<int, string>  $features
     *
     * @throws InvalidConnectionSheet
     */
    public static function fromArray(array $data, array $supportedVersions, array $pricedModels, array $features): self
    {
        foreach (array_keys($data) as $field) {
            if (! in_array($field, self::FIELDS, true)) {
                throw InvalidConnectionSheet::because("Le champ « {$field} » n’existe pas dans le format de la fiche.");
            }
        }

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                throw InvalidConnectionSheet::because("Le champ « {$field} » est manquant.");
            }
        }

        if (! is_int($data['version']) || ! in_array($data['version'], $supportedVersions, true)) {
            throw InvalidConnectionSheet::because('Le champ « version » doit valoir '.implode(' ou ', $supportedVersions).' : cette version de fiche n’est pas prise en charge.');
        }

        if (! is_string($data['client']) || trim($data['client']) === '' || mb_strlen($data['client']) > 100) {
            throw InvalidConnectionSheet::because('Le champ « client » doit être un nom de 1 à 100 caractères.');
        }

        self::assertIdentifier($data, 'workspace_id', 'wrkspc_');
        self::assertIdentifier($data, 'api_key_id', 'apikey_');

        $monthlyCap = self::number($data, 'monthly_cap_eur', 0, 1000, 'Le champ « monthly_cap_eur » doit être un montant entre 0 et 1 000 €.');
        $usdToEur = self::number($data, 'usd_to_eur', 0.1, 10, 'Le champ « usd_to_eur » doit être un taux entre 0,1 et 10.');
        $alertThreshold = self::number($data, 'alert_threshold', 0, 1, 'Le champ « alert_threshold » doit être une proportion entre 0 et 1.');

        $models = self::models($data['models'], $pricedModels, $features);

        if (! is_string($data['issued_at'])) {
            throw InvalidConnectionSheet::because('Le champ « issued_at » doit être une date ISO 8601, par exemple 2026-12-05T10:00:00+01:00.');
        }

        $issuedAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $data['issued_at']);
        $warnings = DateTimeImmutable::getLastErrors();

        if ($issuedAt === false || ($warnings !== false && $warnings['warning_count'] > 0)) {
            throw InvalidConnectionSheet::because('Le champ « issued_at » doit être une date ISO 8601 valide, par exemple 2026-12-05T10:00:00+01:00.');
        }

        return new self(
            version: $data['version'],
            client: $data['client'],
            workspaceId: $data['workspace_id'],
            apiKeyId: $data['api_key_id'],
            monthlyCapEur: $monthlyCap,
            usdToEur: $usdToEur,
            alertThreshold: $alertThreshold,
            models: $models,
            issuedAt: $issuedAt,
        );
    }

    /**
     * The sheet in its exchange format.
     *
     * @return SheetShape
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'client' => $this->client,
            'workspace_id' => $this->workspaceId,
            'api_key_id' => $this->apiKeyId,
            'monthly_cap_eur' => $this->monthlyCapEur,
            'usd_to_eur' => $this->usdToEur,
            'alert_threshold' => $this->alertThreshold,
            'models' => $this->models,
            'issued_at' => $this->issuedAt->format(DATE_ATOM),
        ];
    }

    public function modelFor(string $feature): ?string
    {
        return $this->models[$feature] ?? null;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function assertIdentifier(array $data, string $field, string $prefix): void
    {
        if (! is_string($data[$field]) || preg_match('/^'.preg_quote($prefix, '/').'[A-Za-z0-9_-]+$/', $data[$field]) !== 1) {
            throw InvalidConnectionSheet::because("Le champ « {$field} » doit commencer par « {$prefix} ».");
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function number(array $data, string $field, float $min, float $max, string $message): float
    {
        $value = $data[$field];

        if ((! is_int($value) && ! is_float($value)) || $value < $min || $value > $max) {
            throw InvalidConnectionSheet::because($message);
        }

        return (float) $value;
    }

    /**
     * @param  array<int, string>  $pricedModels
     * @param  array<int, string>  $features
     * @return array<string, string>
     */
    private static function models(mixed $models, array $pricedModels, array $features): array
    {
        if (! is_array($models) || ($models !== [] && array_is_list($models))) {
            throw InvalidConnectionSheet::because('Le champ « models » doit associer chaque fonction IA à un modèle.');
        }

        foreach (array_keys($models) as $feature) {
            if (! in_array($feature, $features, true)) {
                throw InvalidConnectionSheet::because("La fonction « {$feature} » du champ « models » n’existe pas sur ce site (fonctions attendues : ".implode(', ', $features).').');
            }
        }

        foreach ($features as $feature) {
            if (! array_key_exists($feature, $models)) {
                throw InvalidConnectionSheet::because("Le champ « models » ne donne pas de modèle pour la fonction « {$feature} ».");
            }

            if (! is_string($models[$feature]) || ! in_array($models[$feature], $pricedModels, true)) {
                $model = is_string($models[$feature]) ? $models[$feature] : json_encode($models[$feature]);

                throw InvalidConnectionSheet::because("Le modèle « {$model} » de la fonction « {$feature} » est absent de la grille de prix.");
            }
        }

        return array_intersect_key($models, array_flip($features));
    }
}
