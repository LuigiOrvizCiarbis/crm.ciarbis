<?php

namespace App\Console\Commands;

use App\Services\Ai\LeadQualification\Golden\LangfuseDatasetClient;
use App\Services\Ai\LeadQualification\QualificationInput;
use Illuminate\Console\Command;

/**
 * Sube a Langfuse los casos etiquetados: el input del JSONL y, como salida
 * esperada, la etapa que anotó la persona en la planilla.
 */
class ImportLeadQualifierGolden extends Command
{
    public const DEFAULT_DATASET = 'lead-qualifier/golden';

    protected $signature = 'lead-qualifier:import-golden
        {csv : Planilla etiquetada (columna etapa_correcta)}
        {jsonl : Inputs exportados junto con la planilla}
        {--dataset='.self::DEFAULT_DATASET.' : Dataset de Langfuse}';

    protected $description = 'Sube a Langfuse los casos etiquetados del examen del calificador de leads';

    public function handle(LangfuseDatasetClient $langfuse): int
    {
        $langfuse->ensureConfigured();
        $inputs = $this->inputsByCase((string) $this->argument('jsonl'));
        $dataset = (string) $this->option('dataset');
        $langfuse->ensureDataset($dataset, 'Casos etiquetados a mano para medir el calificador de leads');

        $csv = fopen((string) $this->argument('csv'), 'r');
        $header = fgetcsv($csv);
        $imported = 0;
        $skipped = 0;

        while (($row = fgetcsv($csv)) !== false) {
            $data = array_combine($header, $row);
            $label = trim((string) ($data['etapa_correcta'] ?? ''));
            $input = $inputs[$data['case_id']] ?? null;

            if ($label === '' || $input === null) {
                $skipped++;

                continue;
            }

            $expected = $this->expectedStage($label, $input);
            if ($expected === false) {
                $this->warn("{$data['case_id']}: \"{$label}\" no es un id de etapa del embudo ni \"stay\"; se saltea.");
                $skipped++;

                continue;
            }

            $langfuse->upsertItem($dataset, $data['case_id'], $input->toArray(), ['stage_id' => $expected], [
                'pipeline' => $input->pipelineName,
                'current_stage_id' => $input->currentStageId,
            ]);
            $imported++;
        }

        fclose($csv);
        $this->info("Casos subidos: {$imported}. Salteados (sin etiqueta o inválidos): {$skipped}.");

        return self::SUCCESS;
    }

    /** @return array<string, QualificationInput> */
    private function inputsByCase(string $path): array
    {
        $inputs = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $case = json_decode($line, true);
            $inputs[$case['case_id']] = QualificationInput::fromArray($case['input']);
        }

        return $inputs;
    }

    /** null = no mover; false = etiqueta inválida. */
    private function expectedStage(string $label, QualificationInput $input): int|false|null
    {
        if (strtolower($label) === 'stay') {
            return null;
        }

        $id = filter_var($label, FILTER_VALIDATE_INT);
        if ($id === false || $input->stage($id) === null) {
            return false;
        }

        return $id === $input->currentStageId ? null : $id;
    }
}
