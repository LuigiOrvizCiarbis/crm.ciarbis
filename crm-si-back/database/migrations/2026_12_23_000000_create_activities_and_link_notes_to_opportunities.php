<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Actividades (llamadas, reuniones y videollamadas) separadas de las notas, y
 * notas y actividades atadas a una oportunidad.
 *
 * Las llamadas que hasta ahora eran notas con kind = call pasan a actividades:
 * el resultado se saca del principio del texto ("No atendió — comentario") cuando
 * coincide con uno conocido; si no, el texto entero queda como comentario.
 */
return new class extends Migration
{
    /** Etiqueta que el front ponía al principio del texto → código del resultado. */
    private const CALL_OUTCOMES = [
        'atendió' => 'answered',
        'atendio' => 'answered',
        'no atendió' => 'no_answer',
        'no atendio' => 'no_answer',
        'ocupado' => 'busy',
        'volver a llamar' => 'call_back',
        'número equivocado' => 'wrong_number',
        'numero equivocado' => 'wrong_number',
    ];

    public function up(): void
    {
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignId('opportunity_id')->nullable()->constrained('opportunities')->nullOnDelete();
            // Quién la registró: el vendedor para Métricas.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // call | meeting | videocall
            $table->string('type', 20);
            $table->timestamp('occurred_at');
            $table->unsignedInteger('duration_minutes')->nullable();
            // Código por tipo (answered, no_answer, held, no_show...); null = sin resultado.
            $table->string('outcome', 30)->nullable();
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'contact_id']);
            $table->index(['tenant_id', 'opportunity_id']);
            // Métricas: cantidad por tipo y resultado, por vendedor y período.
            $table->index(['tenant_id', 'type', 'outcome', 'occurred_at']);
            $table->index(['tenant_id', 'created_by', 'occurred_at']);
        });

        Schema::table('notes', function (Blueprint $table) {
            $table->foreignId('opportunity_id')->nullable()->after('conversation_id')->constrained('opportunities')->nullOnDelete();
            $table->index(['tenant_id', 'opportunity_id']);
        });

        if (! Schema::hasColumn('notes', 'kind')) {
            return;
        }

        DB::table('notes')->where('kind', 'call')->orderBy('id')->chunkById(500, function ($calls) {
            $rows = [];
            foreach ($calls as $call) {
                [$outcome, $comment] = $this->splitOutcome((string) $call->body);
                $rows[] = [
                    'tenant_id' => $call->tenant_id,
                    'contact_id' => $call->contact_id,
                    'conversation_id' => $call->conversation_id,
                    'opportunity_id' => null,
                    'created_by' => $call->created_by,
                    'type' => 'call',
                    'occurred_at' => $call->created_at ?? now(),
                    'duration_minutes' => null,
                    'outcome' => $outcome,
                    'comment' => $comment,
                    'created_at' => $call->created_at,
                    'updated_at' => $call->updated_at,
                ];
            }
            DB::table('activities')->insert($rows);
            DB::table('notes')->whereIn('id', $calls->pluck('id'))->delete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('notes', 'kind')) {
            $labels = ['answered' => 'Atendió', 'no_answer' => 'No atendió', 'busy' => 'Ocupado', 'call_back' => 'Volver a llamar', 'wrong_number' => 'Número equivocado'];
            DB::table('activities')->where('type', 'call')->orderBy('id')->chunkById(500, function ($calls) use ($labels) {
                $rows = [];
                foreach ($calls as $call) {
                    $label = $labels[$call->outcome] ?? null;
                    $comment = trim((string) $call->comment);
                    $body = $label && $comment !== '' ? "{$label} — {$comment}" : ($label ?? $comment);
                    $rows[] = [
                        'tenant_id' => $call->tenant_id,
                        'contact_id' => $call->contact_id,
                        'conversation_id' => $call->conversation_id,
                        'created_by' => $call->created_by,
                        'body' => $body !== '' ? $body : 'Llamada',
                        'kind' => 'call',
                        'created_at' => $call->created_at,
                        'updated_at' => $call->updated_at,
                    ];
                }
                DB::table('notes')->insert($rows);
            });
        }

        Schema::table('notes', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'opportunity_id']);
            $table->dropConstrainedForeignId('opportunity_id');
        });

        Schema::dropIfExists('activities');
    }

    /**
     * "No atendió — Le dejé mensaje" → ['no_answer', 'Le dejé mensaje'].
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function splitOutcome(string $body): array
    {
        $body = trim($body);
        $parts = preg_split('/\s+[—–-]\s+|\s*:\s+/u', $body, 2) ?: [$body];
        $head = mb_strtolower(trim($parts[0]));

        if (isset(self::CALL_OUTCOMES[$head])) {
            $rest = isset($parts[1]) ? trim($parts[1]) : '';

            return [self::CALL_OUTCOMES[$head], $rest !== '' ? $rest : null];
        }

        return [null, $body !== '' ? $body : null];
    }
};
