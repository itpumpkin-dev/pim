<?php

namespace App\Services\Marketplace;

use App\Models\Product;
use App\Models\SalesPlatformShop;
use RuntimeException;

/**
 * A marketplace sync service's payload preview (Raw JSON › Payload): buildPayload() as push() would
 * run it, but a problem with the product's data (no name / price / image / brand, a mandatory
 * attribute left empty, …) is collected instead of stopping the build, so the payload is shown
 * as far as it can be built, with what is still missing listed beside it.
 *
 * push() is unchanged: outside previewPayload() problem() throws, exactly like the `throw` it
 * replaced. Problems the build can't go past (no category, no site) still throw in both.
 */
trait PreviewsPayload
{
    /** null: a real push (problems throw); an array: a preview collecting them */
    private ?array $previewProblems = null;

    /**
     * @return array{payload: array<string, mixed>, problems: list<string>}
     */
    public function previewPayload(Product $product, SalesPlatformShop $shop): array
    {
        $this->previewProblems = [];
        try {
            $payload = $this->buildPayload($product, $shop);

            return ['payload' => $payload, 'problems' => $this->previewProblems];
        } finally {
            $this->previewProblems = null;
        }
    }

    /** a problem with the product's data: throws on a push, is noted in a preview */
    private function problem(string $message): void
    {
        if ($this->previewProblems === null) {
            throw new RuntimeException($message);
        }
        $this->previewProblems[] = $message;
    }
}
