<?php

namespace App\Services\Templates;

use App\Models\MediaAsset;
use App\Models\WhatsAppTemplate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Archivo que una plantilla de encabezado de media manda por defecto. Meta
 * guarda el archivo solo como ejemplo para revisar la plantilla y lo exige en
 * cada envío: el CRM guarda una copia para no pedirlo en cada difusión.
 */
class TemplateHeaderAssets
{
    /** Tipos que Meta acepta en el encabezado de una plantilla, con su extensión. */
    public const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'video/mp4' => 'mp4',
        'application/pdf' => 'pdf',
    ];

    private const MAX_BYTES = 16 * 1024 * 1024;

    public function store(int $tenantId, ?int $uploadedBy, string $contents, string $mimeType, string $fileName): MediaAsset
    {
        $path = 'media-assets/'.$tenantId.'/'.Str::random(40).'.'.self::EXTENSIONS[$mimeType];
        Storage::disk('public')->put($path, $contents);

        return MediaAsset::create([
            'tenant_id' => $tenantId,
            'uploaded_by' => $uploadedBy,
            'name' => $fileName,
            'path' => $path,
            'mime_type' => $mimeType,
            'size' => strlen($contents),
            'purpose' => MediaAsset::PURPOSE_TEMPLATE_HEADER,
        ]);
    }

    /**
     * Las plantillas creadas en WhatsApp Manager o antes de que el CRM
     * guardara el archivo no tienen copia: se descarga el ejemplo que Meta
     * devuelve al sincronizar. Esa URL vence a las semanas, por eso se copia
     * al sincronizar, cuando está recién firmada.
     */
    public function importMetaExample(WhatsAppTemplate $template): void
    {
        $url = $template->headerExampleUrl();
        if ($url === null || $template->defaultHeaderAsset() !== null) {
            return;
        }

        $download = $this->download($url);
        if ($download === null || ! $template->acceptsHeaderMime($download['mime_type'])) {
            Log::warning('No se pudo copiar el encabezado de ejemplo de la plantilla', [
                'template_id' => $template->id,
                'mime_type' => $download['mime_type'] ?? null,
            ]);

            return;
        }

        $fileName = $template->name.'.'.self::EXTENSIONS[$download['mime_type']];
        $asset = $this->store($template->tenant_id, null, $download['contents'], $download['mime_type'], $fileName);
        $template->forceFill(['header_media_asset_id' => $asset->id])->save();
        $template->setRelation('headerMediaAsset', $asset);
    }

    /**
     * @return array{contents: string, mime_type: string}|null
     */
    private function download(string $url): ?array
    {
        try {
            $response = Http::timeout(20)->get($url);
        } catch (ConnectionException) {
            return null;
        }

        $mimeType = strtolower(trim((string) strtok((string) $response->header('Content-Type'), ';')));
        if (! $response->successful() || strlen($response->body()) > self::MAX_BYTES || ! isset(self::EXTENSIONS[$mimeType])) {
            return null;
        }

        return ['contents' => $response->body(), 'mime_type' => $mimeType];
    }
}
