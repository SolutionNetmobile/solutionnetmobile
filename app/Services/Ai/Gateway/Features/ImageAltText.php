<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiImage;
use App\Services\Ai\AiTask;
use Closure;

/**
 * Alternative text of an image sent in the request (base64), never stored.
 */
class ImageAltText extends GatewayFeatureBase
{
    /**
     * Base64 characters accepted (about 1.5 MB of image).
     */
    private const int MAX_BASE64_LENGTH = 2_000_000;

    private const int MAX_SIDE_PIXELS = 2000;

    protected function feature(): string
    {
        return 'image_alt_text';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'image' => ['bail', 'required', 'string', 'max:'.self::MAX_BASE64_LENGTH, function (string $attribute, string $value, Closure $fail): void {
                $image = AiImage::fromBase64($value);

                if ($image === null) {
                    $fail('L’image doit être un JPEG, un PNG ou un WebP encodé en base64.');
                } elseif (max($image->width, $image->height) > self::MAX_SIDE_PIXELS) {
                    $fail('L’image dépasse '.self::MAX_SIDE_PIXELS.' pixels de côté : réduisez-la avant l’envoi.');
                }
            }],
            'context' => ['nullable', 'string', 'max:1000'],
            ...$this->localesRules(max: 3),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Rédige le texte alternatif de cette image pour les personnes malvoyantes :',
                'ce qu’elle montre, du plus important au détail, en une phrase de 80 à 150 caractères, sans commencer par « Image de » ni « Photo de ».',
                'N’identifie aucune personne et ne devine ni marque ni lieu qui ne soit visible ou indiqué dans les données.',
            ]),
            data: $this->data(['Contexte' => $input['context'] ?? null]),
            localeSchema: $this->objectSchema(['text' => ['type' => 'string']]),
            images: array_filter([AiImage::fromBase64($input['image'])]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        return ['texts' => array_map(fn (array $fields): string => $fields['text'], $answer)];
    }
}
