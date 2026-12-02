<?php

namespace Tests\Feature;

use App\Services\MlBridge;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MlBridgeContractTest extends TestCase
{
    public function test_simulation_sends_an_object_for_empty_and_populated_overrides(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'rayventory-json-contract-');
        $this->assertNotFalse($script);
        File::put($script, <<<'PHP'
<?php
$payload = json_decode(base64_decode($argv[3]), false, 512, JSON_THROW_ON_ERROR);
echo json_encode([
    'success' => true,
    'overrides_is_object' => is_object($payload->overrides),
    'overrides_keys' => array_keys((array) $payload->overrides),
    'product_id' => $payload->product_id,
], JSON_THROW_ON_ERROR);
PHP);
        config(['rayventory.python' => PHP_BINARY, 'rayventory.engine_path' => $script]);

        try {
            $empty = app(MlBridge::class)->simulate(1);
            $this->assertTrue($empty['success']);
            $this->assertTrue($empty['overrides_is_object']);
            $this->assertSame([], $empty['overrides_keys']);
            $populated = app(MlBridge::class)->simulate(1, ['is_promo' => true]);
            $this->assertTrue($populated['overrides_is_object']);
            $this->assertSame(['is_promo'], $populated['overrides_keys']);
        } finally {
            File::delete($script);
        }
    }

    public function test_simulation_rejects_incomplete_null_and_negative_quantiles(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'rayventory-quantile-contract-');
        $this->assertNotFalse($script);
        File::put($script, <<<'PHP'
<?php
$payload = json_decode(base64_decode($argv[3]), true, 512, JSON_THROW_ON_ERROR);
$mode = $payload['product_id'];
$responses = [
    1 => ['demand' => [5.5], 'q10' => [2.5]],
    2 => ['demand' => [5.5], 'q10' => [null], 'q90' => [8.5]],
    3 => ['demand' => [-2.0], 'q10' => [-5.0], 'q90' => [-1.0]],
    4 => ['demand' => [-0.0000005], 'q10' => [0.0], 'q90' => [1.0]],
    5 => ['demand' => [5.5], 'q10' => [2.5], 'q90' => [8.5]],
];
echo json_encode($responses[$mode], JSON_THROW_ON_ERROR);
PHP);
        config(['rayventory.python' => PHP_BINARY, 'rayventory.engine_path' => $script]);

        try {
            $this->assertArrayHasKey('error', app(MlBridge::class)->simulate(1));
            $this->assertArrayHasKey('error', app(MlBridge::class)->simulate(2));
            $this->assertArrayHasKey('error', app(MlBridge::class)->simulate(3));
            $this->assertArrayHasKey('error', app(MlBridge::class)->simulate(4));
            $valid = app(MlBridge::class)->simulate(5);
            $this->assertArrayNotHasKey('error', $valid);
            $this->assertSame([5.5], $valid['demand']);
        } finally {
            File::delete($script);
        }
    }
}
