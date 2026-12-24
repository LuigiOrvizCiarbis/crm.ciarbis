<?php

namespace App\Support;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Opportunity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Filtros del encabezado del Panel ya resueltos (null = sin filtro), con cómo
 * se aplican a cada entidad. Así cada métrica filtra igual que las demás.
 */
final class DashboardScope
{
    public function __construct(
        public readonly ?int $canalId = null,
        public readonly ?int $ownerId = null,
        public readonly ?int $pipelineId = null,
        public readonly ?int $branchId = null,
        public readonly ?int $tagId = null,
        public readonly ?int $broadcastId = null,
    ) {}

    /** Para desgloses por canal: filtrar por canal dejaría una sola fila. */
    public function withoutCanal(): self
    {
        return new self(
            ownerId: $this->ownerId,
            pipelineId: $this->pipelineId,
            branchId: $this->branchId,
            tagId: $this->tagId,
            broadcastId: $this->broadcastId,
        );
    }

    /** Para la IA y las automatizaciones: trabajan sin vendedor asignado. */
    public function withoutOwner(): self
    {
        return new self(
            canalId: $this->canalId,
            pipelineId: $this->pipelineId,
            branchId: $this->branchId,
            tagId: $this->tagId,
            broadcastId: $this->broadcastId,
        );
    }

    /** Para la comparativa: cada fila ya es una sucursal. */
    public function withoutBranch(): self
    {
        return new self(
            canalId: $this->canalId,
            ownerId: $this->ownerId,
            pipelineId: $this->pipelineId,
            tagId: $this->tagId,
            broadcastId: $this->broadcastId,
        );
    }

    /** Para el desglose por etiqueta: filtrar por una dejaría una sola fila. */
    public function withoutTag(): self
    {
        return new self(
            canalId: $this->canalId,
            ownerId: $this->ownerId,
            pipelineId: $this->pipelineId,
            branchId: $this->branchId,
            broadcastId: $this->broadcastId,
        );
    }

    /** Sólo etiqueta y difusión: para acotar por contenido lo que se cruza por id. */
    private function contentOnly(): self
    {
        return new self(tagId: $this->tagId, broadcastId: $this->broadcastId);
    }

    private function hasContentFilter(): bool
    {
        return $this->tagId !== null || $this->broadcastId !== null;
    }

    /** Fila de `taggables` con la etiqueta elegida para el modelo y la columna dados. */
    private function tagged(QueryBuilder $query, string $morphClass, string $idColumn): void
    {
        $query->selectRaw('1')
            ->from('taggables')
            ->where('taggables.tag_id', $this->tagId)
            ->where('taggables.taggable_type', $morphClass)
            ->whereColumn('taggables.taggable_id', $idColumn);
    }

    /** Destinatario de la difusión elegida, cruzado por la columna dada. */
    private function broadcastRecipient(QueryBuilder $query, string $recipientColumn, string $idColumn): void
    {
        $query->selectRaw('1')
            ->from('broadcast_recipients')
            ->where('broadcast_recipients.broadcast_campaign_id', $this->broadcastId)
            ->whereColumn("broadcast_recipients.{$recipientColumn}", $idColumn);
    }

    public function opportunities(Builder $query): Builder
    {
        return $query
            ->when($this->tagId !== null, fn (Builder $q) => $q->where(fn (Builder $tagged) => $tagged
                ->whereExists(fn (QueryBuilder $sub) => $this->tagged($sub, (new Opportunity)->getMorphClass(), $q->qualifyColumn('id')))
                ->orWhereExists(fn (QueryBuilder $sub) => $this->tagged($sub, (new Conversation)->getMorphClass(), $q->qualifyColumn('conversation_id')))))
            ->when($this->broadcastId !== null, fn (Builder $q) => $q->whereExists(
                fn (QueryBuilder $sub) => $this->broadcastRecipient($sub, 'contact_id', $q->qualifyColumn('contact_id')),
            ))
            ->when($this->pipelineId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('pipeline_id'), $this->pipelineId))
            ->when($this->ownerId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('assigned_to'), $this->ownerId))
            ->when($this->branchId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('branch_id'), $this->branchId))
            ->when($this->canalId !== null, fn (Builder $q) => $q->whereHas(
                'conversation',
                fn (Builder $conversation) => $conversation->where('channel_id', $this->canalId),
            ));
    }

    public function conversations(Builder $query): Builder
    {
        return $query
            ->when($this->ownerId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('assigned_to'), $this->ownerId))
            ->when($this->canalId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('channel_id'), $this->canalId))
            ->when($this->branchId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('branch_id'), $this->branchId))
            ->when($this->tagId !== null, fn (Builder $q) => $q->whereExists(
                fn (QueryBuilder $sub) => $this->tagged($sub, (new Conversation)->getMorphClass(), $q->qualifyColumn('id')),
            ))
            ->when($this->broadcastId !== null, fn (Builder $q) => $q->whereExists(
                fn (QueryBuilder $sub) => $this->broadcastRecipient($sub, 'conversation_id', $q->qualifyColumn('id')),
            ));
    }

    /** Los contactos no tienen vendedor ni canal propios: los acotan la sucursal, la etiqueta y la difusión. */
    public function contacts(Builder $query): Builder
    {
        return $query
            ->when($this->branchId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('branch_id'), $this->branchId))
            ->when($this->tagId !== null, fn (Builder $q) => $q->whereExists(
                fn (QueryBuilder $sub) => $this->tagged($sub, (new Contact)->getMorphClass(), $q->qualifyColumn('id')),
            ))
            ->when($this->broadcastId !== null, fn (Builder $q) => $q->whereExists(
                fn (QueryBuilder $sub) => $this->broadcastRecipient($sub, 'contact_id', $q->qualifyColumn('id')),
            ));
    }

    /**
     * Las tareas no tienen sucursal: cuentan para la de quien las tiene asignadas,
     * según su membresía al workspace (users.branch_id es la columna heredada).
     */
    public function tasks(Builder $query): Builder
    {
        return $query
            ->when($this->ownerId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('assigned_to'), $this->ownerId))
            ->when($this->branchId !== null, fn (Builder $q) => $q->whereExists(
                fn ($membership) => $membership->selectRaw('1')
                    ->from('tenant_memberships')
                    ->whereColumn('tenant_memberships.user_id', $q->qualifyColumn('assigned_to'))
                    ->whereColumn('tenant_memberships.tenant_id', $q->qualifyColumn('tenant_id'))
                    ->where('tenant_memberships.branch_id', $this->branchId),
            ))
            ->when($this->hasContentFilter(), fn (Builder $q) => $q->whereIn(
                $q->qualifyColumn('contact_id'),
                $this->contentOnly()->contacts(Contact::query()->select('contacts.id'))->toBase(),
            ));
    }

    /** Las derivaciones heredan la sucursal de su conversación. */
    public function handoffs(Builder $query): Builder
    {
        return $query
            ->when($this->ownerId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('assigned_to'), $this->ownerId))
            ->when($this->canalId !== null, fn (Builder $q) => $q->where($q->qualifyColumn('channel_id'), $this->canalId))
            ->when($this->branchId !== null, fn (Builder $q) => $q->whereIn(
                $q->qualifyColumn('conversation_id'),
                Conversation::query()->select('conversations.id')->where('conversations.branch_id', $this->branchId)->toBase(),
            ))
            ->when($this->hasContentFilter(), fn (Builder $q) => $q->whereIn(
                $q->qualifyColumn('conversation_id'),
                $this->contentOnly()->conversations(Conversation::query()->select('conversations.id'))->toBase(),
            ));
    }

    /**
     * Una ejecución hereda canal y sucursal de lo que la disparó. Con canal sólo
     * cuentan las de conversaciones; los comentarios de Instagram no tienen sucursal.
     */
    public function automationRuns(Builder $query): Builder
    {
        if ($this->canalId === null && $this->branchId === null && ! $this->hasContentFilter()) {
            return $query;
        }

        return $query->where(function (Builder $q): void {
            $q->where(fn (Builder $subject) => $subject
                ->where($q->qualifyColumn('subject_type'), 'conversation')
                ->whereIn($q->qualifyColumn('subject_id'), $this->conversations(Conversation::query()->select('conversations.id'))->toBase()));

            if ($this->canalId === null) {
                $q->orWhere(fn (Builder $subject) => $subject
                    ->where($q->qualifyColumn('subject_type'), 'contact')
                    ->whereIn($q->qualifyColumn('subject_id'), $this->contacts(Contact::query()->select('contacts.id'))->toBase()));
            }
        });
    }
}
