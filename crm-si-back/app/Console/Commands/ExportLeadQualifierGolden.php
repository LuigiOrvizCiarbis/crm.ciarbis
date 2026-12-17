<?php

namespace App\Console\Commands;

use App\Models\Contact;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Services\Ai\LeadQualification\Golden\TranscriptAnonymizer;
use App\Services\Ai\LeadQualification\QualificationInputFactory;
use App\Services\Ai\LeadQualification\QualificationStage;
use App\Services\Ai\LeadQualification\TranscriptLine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Exporta casos para el examen de referencia: una planilla para etiquetar a
 * mano (etapa correcta o "stay") y el input completo de cada caso, ya sin
 * datos personales. Solo lee la base.
 */
class ExportLeadQualifierGolden extends Command
{
    protected $signature = 'lead-qualifier:export-golden
        {tenant : Id del tenant}
        {--pipeline= : Id del embudo (por defecto, el predeterminado)}
        {--count=40 : Cantidad de casos}
        {--min-messages=4 : Mensajes mínimos del cliente para que el caso sirva}
        {--out= : Carpeta de salida (por defecto storage/app/lead-qualifier)}';

    protected $description = 'Exporta conversaciones anonimizadas para etiquetar el examen del calificador de leads';

    public function handle(QualificationInputFactory $inputs, TranscriptAnonymizer $anonymizer): int
    {
        $tenantId = (int) $this->argument('tenant');
        $pipeline = $this->option('pipeline')
            ? Pipeline::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail((int) $this->option('pipeline'))
            : Pipeline::defaultFor($tenantId);
        $stages = $inputs->stages($pipeline);
        $minMessages = (int) $this->option('min-messages');

        $opportunities = Opportunity::withoutGlobalScopes()
            ->with(['pipeline', 'contact'])
            ->where('tenant_id', $tenantId)
            ->where('pipeline_id', $pipeline->id)
            ->whereNotNull('pipeline_stage_id')
            ->where('last_activity_at', '>=', now()->subDays((int) config('services.ai.qualifier.max_days', 30)))
            ->inRandomOrder()
            ->get()
            ->unique('contact_id');

        $dir = $this->option('out') ?: storage_path('app/lead-qualifier');
        File::ensureDirectoryExists($dir);
        $stamp = now()->format('Ymd-His');
        $csvPath = "{$dir}/golden-{$tenantId}-{$stamp}.csv";
        $jsonlPath = "{$dir}/golden-{$tenantId}-{$stamp}.jsonl";
        $csv = fopen($csvPath, 'w');
        $jsonl = fopen($jsonlPath, 'w');
        fputcsv($csv, ['case_id', 'link', 'etapa_actual', 'etapas_validas', 'conversacion', 'etapa_correcta']);

        $validStages = implode(' | ', array_map(fn (QualificationStage $stage) => "{$stage->id} = {$stage->name}", $stages)).' | stay = no mover';
        $exported = 0;

        foreach ($opportunities as $opportunity) {
            if ($exported >= (int) $this->option('count') || ! $opportunity->contact instanceof Contact) {
                continue;
            }

            $lines = $inputs->transcript($opportunity->contact);
            $fromContact = count(array_filter($lines, fn (TranscriptLine $line) => $line->author === TranscriptLine::AUTHOR_CONTACT));
            if ($fromContact < $minMessages) {
                continue;
            }

            $input = $anonymizer->anonymize($inputs->make($opportunity->contact, $opportunity, $lines, $stages), $opportunity->contact->name);
            $caseId = "t{$tenantId}-o{$opportunity->id}-{$stamp}";
            $current = $input->currentStage();

            fputcsv($csv, [
                $caseId,
                $opportunity->conversation_id ? rtrim((string) config('app.frontend_url'), '/').'/chats?chat='.$opportunity->conversation_id : '',
                $current ? "{$current->id} = {$current->name}" : '',
                $validStages,
                implode("\n", array_map(fn (TranscriptLine $line) => $line->render(), $input->lines)),
                '',
            ]);
            fwrite($jsonl, json_encode(['case_id' => $caseId, 'input' => $input->toArray()], JSON_UNESCAPED_UNICODE)."\n");
            $exported++;
        }

        fclose($csv);
        fclose($jsonl);

        $this->info("Casos exportados: {$exported}");
        $this->line("Planilla para etiquetar: {$csvPath}");
        $this->line("Inputs: {$jsonlPath}");
        $this->line('Completá la columna etapa_correcta con un id de etapa o "stay" y corré lead-qualifier:import-golden.');

        return self::SUCCESS;
    }
}
