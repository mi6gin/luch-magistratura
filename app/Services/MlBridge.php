<?php

namespace App\Services;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

class MlBridge
{
    public function __construct(private readonly BranchContext $branches) {}

    public function simulate(int $productId = 1, array $overrides = []): array
    {
        return $this->run('simulate', [
            'product_id' => $productId,
            'branch_id' => $this->branches->id(),
            'overrides' => (object) $overrides,
        ]);
    }

    public function generateReport(string $type = 'standard', array $formats = ['pdf', 'pptx']): array
    {
        return $this->run('report', [
            'type' => $type,
            'formats' => $formats,
            'branch_id' => $this->branches->id(),
        ]);
    }

    public function planning(): array
    {
        return $this->run('planning', ['scope' => 'portfolio', 'branch_id' => $this->branches->id()]);
    }

    private function run(string $action, array $payload): array
    {
        $arguments = [
            (string) config('rayventory.python', 'py'),
            (string) config('rayventory.engine_path'),
            $action,
            '--payload-b64',
            base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)),
        ];

        $process = new Process($arguments, base_path(), [
            'ML_DB_PATH' => (string) config('rayventory.database_path'),
            'ML_BRANCH_ID' => (string) $this->branches->id(),
            'ML_REPORTS_PATH' => $this->branches->scopedPath((string) config('rayventory.reports_path')),
            'ML_MODEL_REGISTRY_PATH' => $this->branches->scopedPath(dirname((string) config('rayventory.model_registry_path'))).'/registry.json',
            'ML_MODELS_PATH' => $this->branches->scopedPath((string) config('rayventory.models_path')),
        ]);
        $process->setTimeout((float) config('rayventory.timeout', 120));
        try {
            $process->run();
        } catch (ProcessTimedOutException $exception) {
            report($exception);

            return ['error' => 'ML engine timed out'];
        } catch (Throwable $exception) {
            report($exception);

            return ['error' => 'ML engine failed'];
        }

        $result = $this->lastJsonLine($process->getOutput())
            ?? $this->lastJsonLine($process->getErrorOutput());
        if (! $process->isSuccessful()) {
            report(new RuntimeException('ML engine exited with code '.($process->getExitCode() ?? 'unknown')));

            return [
                'error' => is_string($result['error'] ?? null) && $result['error'] !== ''
                    ? $result['error']
                    : 'ML engine failed',
            ];
        }

        if ($result === null) {
            report(new RuntimeException('ML engine returned invalid output'));

            return ['error' => 'Invalid output format from ML engine'];
        }

        if ($action === 'simulate' && ! $this->hasValidSimulationContract($result)) {
            report(new RuntimeException('ML engine returned invalid simulation quantiles'));

            return ['error' => 'Invalid forecast contract from ML engine'];
        }

        return $result;
    }

    private function hasValidSimulationContract(array $result): bool
    {
        $hasForecastField = array_key_exists('demand', $result)
            || array_key_exists('q10', $result)
            || array_key_exists('q90', $result)
            || array_key_exists('dates', $result);
        if (! $hasForecastField) {
            return true;
        }
        if (
            ! array_key_exists('demand', $result)
            || ! array_key_exists('q10', $result)
            || ! array_key_exists('q90', $result)
        ) {
            return false;
        }
        if (! is_array($result['demand']) || ! is_array($result['q10']) || ! is_array($result['q90'])) {
            return false;
        }
        $horizon = count($result['demand']);
        if ($horizon === 0 || count($result['q10']) !== $horizon || count($result['q90']) !== $horizon) {
            return false;
        }
        for ($index = 0; $index < $horizon; $index++) {
            $low = $result['q10'][$index] ?? null;
            $mid = $result['demand'][$index] ?? null;
            $high = $result['q90'][$index] ?? null;
            if (! is_numeric($low) || ! is_numeric($mid) || ! is_numeric($high)) {
                return false;
            }
            $lowVal = (float) $low;
            $midVal = (float) $mid;
            $highVal = (float) $high;
            if (! is_finite($lowVal) || ! is_finite($midVal) || ! is_finite($highVal)) {
                return false;
            }
            if ($lowVal < 0 || $midVal < 0 || $highVal < 0 || $lowVal > $midVal + 1e-6 || $midVal > $highVal + 1e-6) {
                return false;
            }
        }

        return true;
    }

    private function lastJsonLine(string $output): ?array
    {
        // Split only on ASCII newlines so PCRE cannot cut through UTF-8 Cyrillic bytes.
        $lines = array_reverse(preg_split('/\r\n|\r|\n/', trim($output)) ?: []);
        foreach ($lines as $line) {
            try {
                $decoded = json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    return $decoded;
                }
            } catch (JsonException) {
                continue;
            }
        }

        return null;
    }
}
