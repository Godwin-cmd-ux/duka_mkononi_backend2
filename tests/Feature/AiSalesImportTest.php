<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AiImportController;
use ReflectionMethod;
use Tests\TestCase;

class AiSalesImportTest extends TestCase
{
    public function test_fractional_ocr_quantity_is_not_silently_floored(): void
    {
        $method = new ReflectionMethod(AiImportController::class, 'validateSaleItem');
        $productId = '22222222-2222-4222-8222-222222222222';

        $item = $method->invoke(new AiImportController(), [
            'handwrittenName' => 'Uzi',
            'matchedProductId' => $productId,
            'status' => 'MATCHED',
            'quantity' => 1.5,
            'unitPrice' => 2500,
        ], [$productId => ['id' => $productId, 'name' => 'Uzi', 'stock' => 10, 'expected_selling_price' => 2500]]);

        $this->assertNull($item['quantity']);
        $this->assertTrue($item['needsReview']);
        $this->assertContains('Idadi ya mauzo ipaswe kuwa nambari nzima kubwa kuliko sifuri', $item['warnings']);
        $this->assertSame(2500.0, $item['unitPrice']);
    }

    public function test_whole_ocr_quantity_is_preserved(): void
    {
        $method = new ReflectionMethod(AiImportController::class, 'validateSaleItem');
        $productId = '22222222-2222-4222-8222-222222222222';

        $item = $method->invoke(new AiImportController(), [
            'handwrittenName' => 'Uzi',
            'matchedProductId' => $productId,
            'status' => 'MATCHED',
            'quantity' => 2,
            'unitPrice' => 2500.5,
        ], [$productId => ['id' => $productId, 'name' => 'Uzi', 'stock' => 10, 'expected_selling_price' => 2500]]);

        $this->assertSame(2, $item['quantity']);
        $this->assertSame(2500.5, $item['unitPrice']);
        $this->assertSame([], $item['warnings']);
    }
}
