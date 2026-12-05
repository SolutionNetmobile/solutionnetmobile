<?php

namespace Tests\Unit\Services\Ai;

use App\Services\Ai\AiDataCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AiDataCleanerTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function contactDetails(): array
    {
        return [
            'e-mail' => ['Écrivez à contact@le-lavoir.fr.', 'Écrivez à [e-mail retiré].'],
            'téléphone français' => ['Réservez au 04 78 12 34 56 !', 'Réservez au [téléphone retiré] !'],
            'téléphone collé' => ['Tél. 0478123456', 'Tél. [téléphone retiré]'],
            'téléphone international' => ['Appelez le +33 6 12 34 56 78', 'Appelez le [téléphone retiré]'],
            'téléphone belge' => ['Ou le +32 2 123 45 67.', 'Ou le [téléphone retiré].'],
        ];
    }

    #[DataProvider('contactDetails')]
    public function test_contact_details_are_always_removed(string $text, string $expected): void
    {
        $cleaner = new AiDataCleaner;

        $this->assertSame($expected, $cleaner->clean($text));
        $this->assertSame($expected, $cleaner->clean($text, keepPrices: true));
    }

    public function test_prices_are_removed_unless_kept(): void
    {
        $cleaner = new AiDataCleaner;
        $text = 'Menu à 24,50 € ou 30 euros, dessert €6.';

        $this->assertSame('Menu à [montant retiré] ou [montant retiré], dessert [montant retiré].', $cleaner->clean($text));
        $this->assertSame($text, $cleaner->clean($text, keepPrices: true));
    }

    public function test_dates_hours_and_quantities_are_kept(): void
    {
        $text = 'Ouvert du 12/12/2026 au 05/01/2027, de 12 h à 14 h 30, 250 g de bœuf, 45 couverts.';

        $this->assertSame($text, (new AiDataCleaner)->clean($text));
    }

    public function test_html_is_turned_into_plain_text(): void
    {
        $this->assertSame("Entrée\nPlat & dessert", (new AiDataCleaner)->clean('<p>Entrée</p><p><strong>Plat</strong> &amp; dessert</p>'));
    }

    public function test_text_that_merely_looks_like_a_tag_is_kept(): void
    {
        $this->assertSame('J’adore <3 ce resto, 2 < 3 et a<b, merci', (new AiDataCleaner)->clean('J’adore <3 ce resto, 2 < 3 et a<b, merci'));
        $this->assertSame('Bon', (new AiDataCleaner)->clean('<!-- note --><script>alert(1)</script><em class="x">Bon</em>'));
    }

    public function test_author_name_is_removed_in_full_and_by_parts(): void
    {
        $cleaner = new AiDataCleaner;

        $this->assertSame(
            'Merci, signé [nom retiré]. [nom retiré] reviendra avec [nom retiré]. Leo est venu.',
            $cleaner->withoutName('Merci, signé Jean-Marc Dupont. DUPONT reviendra avec jean-marc. Leo est venu.', 'Jean-Marc Dupont'),
        );
        $this->assertSame('Très bon accueil de Léa', $cleaner->withoutName('Très bon accueil de Léa', 'Lé'));
        $this->assertSame('Dupontel est venu', $cleaner->withoutName('Dupontel est venu', 'Dupont'));
    }

    public function test_labelled_fields_skip_the_empty_ones(): void
    {
        $this->assertSame(
            "Nom :\nTarte\n\nNotes :\nMaison",
            (new AiDataCleaner)->fields(['Nom' => 'Tarte', 'Vide' => '  ', 'Absent' => null, 'Notes' => 'Maison']),
        );
    }
}
