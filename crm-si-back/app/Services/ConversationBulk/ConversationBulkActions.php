<?php

namespace App\Services\ConversationBulk;

use App\Services\ConversationBulk\Actions\AiAutoreplyAction;
use App\Services\ConversationBulk\Actions\ArchiveAction;
use App\Services\ConversationBulk\Actions\AssignAction;
use App\Services\ConversationBulk\Actions\BroadcastAction;
use App\Services\ConversationBulk\Actions\DeleteAction;
use App\Services\ConversationBulk\Actions\MarkReadAction;
use App\Services\ConversationBulk\Actions\StageAction;
use App\Services\ConversationBulk\Actions\TagsAction;

/** Las acciones en lote por nombre: el de la ruta y el que guarda una operación encolada. */
class ConversationBulkActions
{
    private const ACTIONS = [
        'tags' => TagsAction::class,
        'assign' => AssignAction::class,
        'archive' => ArchiveAction::class,
        'ai-autoreply' => AiAutoreplyAction::class,
        'delete' => DeleteAction::class,
        'read' => MarkReadAction::class,
        'stage' => StageAction::class,
        'broadcast' => BroadcastAction::class,
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ACTIONS);
    }

    /** Una instancia nueva por ejecución: algunas acciones guardan datos de la corrida. */
    public function make(string $name): ConversationBulkAction
    {
        return app(self::ACTIONS[$name]);
    }
}
