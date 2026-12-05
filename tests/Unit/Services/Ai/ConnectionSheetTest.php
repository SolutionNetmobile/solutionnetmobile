<?php

namespace Tests\Unit\Services\Ai;

use App\Services\Ai\ConnectionSheet;
use App\Services\Ai\InvalidConnectionSheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConnectionSheetTest extends TestCase
{
    private const array PRICED_MODELS = ['claude-opus-5-5', 'claude-haiku-5-5'];

    private const array FEATURES = ['seo', 'excerpt', 'alt_text'];

    public function test_valid_sheet_is_parsed_and_keeps_its_exchange_format(): void
    {
        $json = json_encode(self::sheet());

        $sheet = ConnectionSheet::fromJson($json, [1], self::PRICED_MODELS, self::FEATURES);

        $this->assertSame(2.0, $sheet->monthlyCapEur);
        $this->assertSame(0.92, $sheet->usdToEur);
        $this->assertSame('claude-opus-5-5', $sheet->modelFor('seo'));
        $this->assertSame('2026-12-05T10:00:00+01:00', $sheet->issuedAt->format(DATE_ATOM));
        $this->assertSame(self::sheet(), $sheet->toArray());
    }

    public function test_integer_amounts_and_bounds_are_accepted(): void
    {
        $sheet = ConnectionSheet::fromArray(
            self::sheet(['monthly_cap_eur' => 0, 'alert_threshold' => 1, 'usd_to_eur' => 10]),
            [1], self::PRICED_MODELS, self::FEATURES,
        );

        $this->assertSame(0.0, $sheet->monthlyCapEur);
        $this->assertSame(1.0, $sheet->alertThreshold);
    }

    public function test_malformed_json_is_rejected(): void
    {
        $this->expectException(InvalidConnectionSheet::class);
        $this->expectExceptionMessage('La fiche n’est pas un JSON valide.');

        ConnectionSheet::fromJson('{"version": 1,', [1], self::PRICED_MODELS, self::FEATURES);
    }

    public function test_json_list_is_rejected(): void
    {
        $this->expectExceptionMessage('La fiche doit être un objet JSON.');

        ConnectionSheet::fromJson('[1, 2]', [1], self::PRICED_MODELS, self::FEATURES);
    }

    /**
     * @param  array<string, mixed>  $sheet
     */
    #[DataProvider('invalidSheets')]
    public function test_invalid_sheet_is_rejected_with_the_faulty_field(array $sheet, string $expectedMessage): void
    {
        $this->expectException(InvalidConnectionSheet::class);
        $this->expectExceptionMessage($expectedMessage);

        ConnectionSheet::fromArray($sheet, [1], self::PRICED_MODELS, self::FEATURES);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidSheets(): array
    {
        $withoutClient = self::sheet();
        unset($withoutClient['client']);

        return [
            'unsupported version' => [self::sheet(['version' => 2]), '« version »'],
            'version as string' => [self::sheet(['version' => '1']), '« version »'],
            'missing field' => [$withoutClient, 'Le champ « client » est manquant.'],
            'unknown field' => [self::sheet() + ['budget' => 5], 'Le champ « budget » n’existe pas'],
            'empty client' => [self::sheet(['client' => ' ']), '« client »'],
            'workspace prefix' => [self::sheet(['workspace_id' => 'ws_123']), '« workspace_id » doit commencer par « wrkspc_ »'],
            'bare workspace prefix' => [self::sheet(['workspace_id' => 'wrkspc_']), '« workspace_id »'],
            'api key id prefix' => [self::sheet(['api_key_id' => 'key_123']), '« api_key_id » doit commencer par « apikey_ »'],
            'negative cap' => [self::sheet(['monthly_cap_eur' => -1]), '« monthly_cap_eur »'],
            'cap above 1000' => [self::sheet(['monthly_cap_eur' => 1000.01]), '« monthly_cap_eur »'],
            'cap as string' => [self::sheet(['monthly_cap_eur' => '2.00']), '« monthly_cap_eur »'],
            'cap as boolean' => [self::sheet(['monthly_cap_eur' => true]), '« monthly_cap_eur »'],
            'rate too low' => [self::sheet(['usd_to_eur' => 0.09]), '« usd_to_eur »'],
            'rate too high' => [self::sheet(['usd_to_eur' => 10.5]), '« usd_to_eur »'],
            'threshold above 1' => [self::sheet(['alert_threshold' => 1.2]), '« alert_threshold »'],
            'threshold negative' => [self::sheet(['alert_threshold' => -0.1]), '« alert_threshold »'],
            'models as list' => [self::sheet(['models' => ['claude-opus-5-5']]), '« models »'],
            'model outside the price grid' => [
                self::sheet(['models' => ['seo' => 'claude-sonnet-4-6', 'excerpt' => 'claude-haiku-5-5', 'alt_text' => 'claude-haiku-5-5']]),
                'Le modèle « claude-sonnet-4-6 » de la fonction « seo » est absent de la grille de prix.',
            ],
            'missing feature' => [
                self::sheet(['models' => ['seo' => 'claude-opus-5-5', 'excerpt' => 'claude-haiku-5-5']]),
                'ne donne pas de modèle pour la fonction « alt_text »',
            ],
            'unknown feature' => [
                self::sheet(['models' => ['seo' => 'claude-opus-5-5', 'excerpt' => 'claude-haiku-5-5', 'alt_text' => 'claude-haiku-5-5', 'caption' => 'claude-opus-5-5']]),
                'La fonction « caption »',
            ],
            'date without time zone' => [self::sheet(['issued_at' => '2026-12-05 10:00:00']), '« issued_at »'],
            'impossible date' => [self::sheet(['issued_at' => '2026-02-30T10:00:00+01:00']), '« issued_at »'],
            'date as number' => [self::sheet(['issued_at' => 20261205]), '« issued_at »'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function sheet(array $overrides = []): array
    {
        return array_replace([
            'version' => 1,
            'client' => 'nom-du-client',
            'workspace_id' => 'wrkspc_01AbC',
            'api_key_id' => 'apikey_01XyZ',
            'monthly_cap_eur' => 2.0,
            'usd_to_eur' => 0.92,
            'alert_threshold' => 0.8,
            'models' => [
                'seo' => 'claude-opus-5-5',
                'excerpt' => 'claude-haiku-5-5',
                'alt_text' => 'claude-haiku-5-5',
            ],
            'issued_at' => '2026-12-05T10:00:00+01:00',
        ], $overrides);
    }
}
