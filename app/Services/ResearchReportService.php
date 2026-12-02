<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

class ResearchReportService
{
    public function __construct(private readonly BranchContext $branches) {}

    public function latest(): ?array
    {
        $path = $this->directory().'/summary.json';
        if (File::isFile($path)) {
            return json_decode((string) File::get($path), true, 512, JSON_THROW_ON_ERROR);
        }

        $published = $this->publishedDirectory().'/summary.json';
        if (! File::isFile($published)) {
            return null;
        }

        $raw = json_decode((string) File::get($published), true, 512, JSON_THROW_ON_ERROR);

        return is_array($raw) ? $this->normalizePublishedSummary($raw) : null;
    }

    public function chart(string $model): ?string
    {
        if (! in_array($model, ['lstm', 'gru', 'transformer'], true)) {
            return null;
        }
        $path = $this->directory().'/forecast-'.$model.'.svg';
        if (File::isFile($path)) {
            return (string) File::get($path);
        }
        $published = $this->publishedDirectory().'/forecast-'.$model.'.svg';

        return File::isFile($published) ? (string) File::get($published) : null;
    }

    private function directory(): string
    {
        return $this->branches->scopedPath((string) config('rayventory.research_report_path', storage_path('app/research-report/latest')));
    }

    private function publishedDirectory(): string
    {
        return base_path('docs/research/full-study');
    }

    private function normalizePublishedSummary(array $raw): array
    {
        if (isset($raw['best_neural'], $raw['conclusion'])) {
            return $raw;
        }

        $final = is_array($raw['final'] ?? null) ? $raw['final'] : [];
        usort($final, fn (array $a, array $b): int => ((float) ($a['metrics']['wape_pct']['mean'] ?? INF)) <=> ((float) ($b['metrics']['wape_pct']['mean'] ?? INF)));
        $bestNeural = $final[0]['model'] ?? null;
        $bestWape = isset($final[0]['metrics']['wape_pct']['mean'])
            ? number_format((float) $final[0]['metrics']['wape_pct']['mean'], 2, '.', '')
            : null;

        $fastest = $final;
        usort($fastest, fn (array $a, array $b): int => ((float) ($a['training_seconds']['mean'] ?? INF)) <=> ((float) ($b['training_seconds']['mean'] ?? INF)));
        $compact = $final;
        usort($compact, fn (array $a, array $b): int => ((int) ($a['parameter_count'] ?? PHP_INT_MAX)) <=> ((int) ($b['parameter_count'] ?? PHP_INT_MAX)));

        $recommendations = [];
        if ($bestNeural !== null && $bestWape !== null) {
            $recommendations[] = "Среди нейросетей минимальный средний test WAPE показала модель {$bestNeural} ({$bestWape}%).";
        }
        if (isset($fastest[0]['model'], $fastest[0]['training_seconds']['mean'])) {
            $sec = number_format((float) $fastest[0]['training_seconds']['mean'], 2, '.', '');
            $recommendations[] = "По скорости обучения в CPU-режиме лидирует {$fastest[0]['model']} ({$sec} с).";
        }
        if (isset($compact[0]['model'], $compact[0]['parameter_count'])) {
            $recommendations[] = "По числу параметров наиболее компактна модель {$compact[0]['model']} ({$compact[0]['parameter_count']} параметров).";
        }
        $recommendations[] = 'Выбор рабочей модели следует выполнять по хронологической валидации конкретного склада с учётом Bias, покрытия q10–q90 и ресурсного бюджета.';

        $scalingBySize = [];
        foreach (($raw['scaling'] ?? []) as $entry) {
            $size = (int) ($entry['series'] ?? 0);
            if ($size <= 0) {
                continue;
            }
            if (! isset($scalingBySize[$size])) {
                $scalingBySize[$size] = [
                    'series' => $size,
                    'rows' => $size * 739,
                    'wall_seconds' => 0.0,
                    'process_peak_memory_mb' => 0.0,
                ];
            }
            $scalingBySize[$size]['wall_seconds'] = round(
                $scalingBySize[$size]['wall_seconds'] + (float) ($entry['training_seconds']['mean'] ?? 0.0),
                2,
            );
            $scalingBySize[$size]['process_peak_memory_mb'] = round(
                max($scalingBySize[$size]['process_peak_memory_mb'], (float) ($entry['peak_memory_mb']['mean'] ?? 0.0)),
                2,
            );
        }
        ksort($scalingBySize);

        return [
            'dataset' => 'UCI Online Retail II (основное исследование, 100 SKU)',
            'rolling_folds' => 1,
            'best_neural' => $bestNeural,
            'conclusion' => $bestNeural !== null && $bestWape !== null
                ? "На основном тесте UCI Online Retail II лучший средний WAPE среди нейросетей показала архитектура {$bestNeural} ({$bestWape}%), при этом базовый метод moving_median_28 достиг 86.17%. Итоговый выбор модели должен опираться на валидацию, смещение и вычислительные ограничения."
                : 'Опубликованные результаты исследования загружены.',
            'recommendations' => $recommendations,
            'scalability' => array_values($scalingBySize),
        ];
    }
}
