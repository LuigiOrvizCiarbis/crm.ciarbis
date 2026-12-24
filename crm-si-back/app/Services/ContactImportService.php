<?php

namespace App\Services;

use App\Enums\ContactFieldType;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\ContactOrigin;
use App\Models\ProductImport;
use App\Support\ContactCustomDataNormalizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ContactImportService
{
    /**
     * Techo de filas con error que se guardan en `result` para la descarga.
     * El JSON vive en una columna de la tabla de importaciones, así que un
     * archivo enteramente inválido no puede crecer sin límite. Cada fila lleva
     * nombre, teléfono, email e identificador para que el reporte sirva, lo que
     * ronda los 220 bytes: con este tope el peor caso queda por debajo de 1 MB.
     * Al superarlo se marca `error_rows_truncated`.
     */
    private const MAX_STORED_ERROR_ROWS = 5000;

    /**
     * El preview tiene que anticipar lo que hará `processRows`: antes contaba
     * los identificadores repetidos pero descartaba en silencio las filas sin
     * identificador, que son las que después el import rechazaba en masa.
     *
     * El identificador puede ser un campo nativo (name, phone, email) o uno
     * personalizado marcado como único ("custom:<key>").
     *
     * @return array<string, mixed>
     */
    public function preview(UploadedFile $file, array $mapping, string $matchField = 'name', string $mode = 'create'): array
    {
        $rows = $this->readImportRows($file->getRealPath());
        $dataRows = array_slice($rows, 1);
        $identifierColumn = $this->identifierColumn($mapping, $matchField);
        if (! is_int($identifierColumn)) {
            throw ValidationException::withMessages(['mapping' => 'Debes mapear la columna usada como identificador.']);
        }
        $seen = [];
        $duplicates = [];
        $missing = [];
        foreach ($dataRows as $offset => $row) {
            $value = $this->normalizeIdentity((string) ($row[$identifierColumn] ?? ''), $matchField);
            if ($value === '') {
                $missing[] = $offset + 2;

                continue;
            }
            if (isset($seen[$value])) {
                $duplicates[] = $offset + 2;
            }
            $seen[$value] = true;
        }

        $label = $this->matchFieldLabel($matchField);
        $warnings = [];
        if ($missing !== []) {
            $warnings[] = $mode === 'create'
                ? count($missing)." fila(s) no tienen {$label} y se importarán como contactos nuevos, sin deduplicar."
                : count($missing)." fila(s) no tienen {$label} y se descartarán: en modo \"{$mode}\" no hay contra qué emparejarlas.";
        }
        if ($duplicates !== []) {
            $warnings[] = count($duplicates).' fila(s) repiten el identificador dentro del archivo y se descartarán.';
        }

        return [
            'total_rows' => count($dataRows),
            'sample_rows' => array_slice($dataRows, 0, 5),
            'duplicate_rows' => array_slice($duplicates, 0, 50),
            'duplicate_count' => count($duplicates),
            'missing_identifier_rows' => array_slice($missing, 0, 50),
            'missing_identifier_count' => count($missing),
            // Cuántas filas llegarán a procesarse, que es el número que el
            // usuario necesita ver antes de confirmar.
            'importable_rows' => count($dataRows) - count($duplicates) - ($mode === 'create' ? 0 : count($missing)),
            'proposed_fields' => count((array) ($mapping['proposed_fields'] ?? [])),
            'warnings' => $warnings,
        ];
    }

    private function matchFieldLabel(string $matchField): string
    {
        return match ($matchField) {
            'name' => 'nombre',
            'phone' => 'teléfono',
            'email' => 'email',
            default => 'identificador',
        };
    }

    private function identifierColumn(array $mapping, string $matchField): mixed
    {
        return str_starts_with($matchField, 'custom:')
            ? data_get($mapping, 'custom.'.Str::after($matchField, 'custom:'))
            : ($mapping[$matchField] ?? null);
    }

    /** El teléfono se compara sin separadores; el resto, en minúsculas. */
    private function normalizeIdentity(string $value, string $matchField): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return $matchField === 'phone' ? $this->normalizePhone($value) : mb_strtolower($value);
    }

    /** @return array<string, mixed> */
    public function runQueued(ProductImport $import): array
    {
        return DB::transaction(function () use ($import): array {
            $mapping = $this->resolveProposedFields($import);
            $result = $this->processRows(
                $this->readImportRows(Storage::disk('local')->path($import->file_path)),
                $mapping,
                $import->tenant_id,
                (string) ($import->mode ?: 'create'),
                (string) ($import->match_field ?: 'name'),
                (bool) $import->preserve_empty,
            );
            $import->update(['mapping' => $mapping]);

            return $result;
        });
    }

    /**
     * Recorre las filas aplicando el modo elegido. A diferencia del importador
     * legacy (`import()`), acá un contacto existente puede actualizarse en vez
     * de descartarse.
     *
     * @param  list<array<int, string|null>>  $rows
     * @param  array<string, mixed>  $mapping
     * @return array<string, mixed>
     */
    private function processRows(array $rows, array $mapping, int $tenantId, string $mode, string $matchField, bool $preserveEmpty): array
    {
        array_shift($rows);
        $fields = ContactField::query()->where('tenant_id', $tenantId)->whereNull('deleted_at')->get()->keyBy('key');
        $existing = $this->existingIndex($tenantId, $matchField);
        $taken = $this->takenNativeValues($tenantId);
        $takenUnique = $this->takenUniqueValues($tenantId, $fields);
        $seen = [];
        $importedOriginId = ContactOrigin::importedIdFor($tenantId);
        $created = 0;
        $updated = 0;
        $duplicates = 0;
        $errors = 0;
        $errorRows = [];
        $withoutIdentifier = 0;

        foreach ($rows as $offset => $row) {
            $rowNumber = $offset + 2;
            $values = $this->rowValues($row, $mapping, $fields);
            $identityRaw = str_starts_with($matchField, 'custom:')
                ? (string) ($values['raw'][Str::after($matchField, 'custom:')] ?? '')
                : (string) ($values['raw'][$matchField] ?? '');
            $identity = $this->normalizeIdentity($identityRaw, $matchField);

            if ($identity === '') {
                // Sin clave no hay con qué emparejar: `update` y `upsert` no
                // tienen a qué contacto aplicar la fila. En `create`, en cambio,
                // la ausencia de clave garantiza que no puede colisionar con
                // nada, así que la fila entra como contacto nuevo.
                if ($mode !== 'create') {
                    $errors++;
                    $errorRows[] = self::errorRow($rowNumber, self::missingIdentifierReason($identityRaw, $matchField), $values, $identityRaw);

                    continue;
                }
                $withoutIdentifier++;
            } elseif (isset($seen[$identity])) {
                $errors++;
                $errorRows[] = self::errorRow(
                    $rowNumber,
                    "Identificador repetido: ya aparece en la fila {$seen[$identity]}",
                    $values,
                    $identityRaw,
                    $seen[$identity],
                );

                continue;
            } else {
                // Se guarda el número de fila, no un booleano, para poder decir
                // contra cuál choca el duplicado: sin eso el reporte no permite
                // decidir cuál de las dos conservar.
                $seen[$identity] = $rowNumber;
            }

            $contact = $identity === '' ? null : ($existing[$identity] ?? null);
            if ($contact && $mode === 'create') {
                $duplicates++;

                continue;
            }
            if (! $contact && $mode === 'update') {
                $duplicates++;

                continue;
            }

            $error = $this->validateRow($values, $mapping, $fields, $contact, $preserveEmpty, $taken, $takenUnique);
            if ($error !== null) {
                $errors++;
                $errorRows[] = self::errorRow($rowNumber, $error, $values, $identityRaw);

                continue;
            }

            if ($contact) {
                $this->applyUpdate($contact, $values, $mapping, $preserveEmpty);
                $this->rememberNativeValues($taken, $values, $contact->id);
                $this->rememberUniqueValues($takenUnique, $values, $contact->id);
                $updated++;

                continue;
            }

            $contact = Contact::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'name' => $values['name'],
                'phone' => $values['phone'] ?: null,
                'email' => $values['email'] ?: null,
                'source' => 'manual',
                'contact_origin_id' => $importedOriginId,
                'custom_data' => array_filter($values['custom'], fn ($value): bool => $value !== null),
            ]);
            $existing[$identity] = $contact;
            $this->rememberNativeValues($taken, $values, $contact->id);
            $this->rememberUniqueValues($takenUnique, $values, $contact->id);
            $created++;
        }

        return [
            'imported' => $created,
            'created' => $created,
            'updated' => $updated,
            'duplicates' => $duplicates,
            'errors' => $errors,
            'without_identifier' => $withoutIdentifier,
            // `error_rows` alimenta la tabla del diálogo y se acota para no
            // inflar el JSON; la descarga CSV usa `error_rows_all`, que es la
            // lista completa y es lo único que sirve para corregir el archivo.
            'error_rows' => array_slice($errorRows, 0, 50),
            'error_rows_all' => array_slice($errorRows, 0, self::MAX_STORED_ERROR_ROWS),
            'error_rows_truncated' => count($errorRows) > self::MAX_STORED_ERROR_ROWS,
            'error_summary' => self::summarizeReasons($errorRows),
            'total' => $created + $updated + $duplicates + $errors,
        ];
    }

    /**
     * Fila del reporte de errores. Además del número lleva los datos que
     * identifican al contacto: con miles de filas, "fila 166" no alcanza para
     * encontrar el registro en el archivo original ni para decidir qué hacer
     * con él.
     *
     * @param  array<string, mixed>  $values
     * @return array{row: int, reason: string, name: string, phone: string, email: string, identifier: string, conflicts_with_row: int|null}
     */
    private static function errorRow(int $rowNumber, string $reason, array $values, string $identifierRaw, ?int $conflictsWith = null): array
    {
        return [
            'row' => $rowNumber,
            'reason' => $reason,
            'name' => (string) ($values['name'] ?? ''),
            'phone' => (string) ($values['phone'] ?? ''),
            'email' => (string) ($values['email'] ?? ''),
            'identifier' => $identifierRaw,
            'conflicts_with_row' => $conflictsWith,
        ];
    }

    /**
     * Distingue la celda vacía del valor que se vacía al normalizarse: un
     * "teléfono" como `juan@mail.com` es casi siempre una columna mal mapeada,
     * y el mensaje genérico no deja verlo.
     */
    private static function missingIdentifierReason(string $raw, string $matchField): string
    {
        if (trim($raw) === '') {
            return 'Falta el identificador seleccionado';
        }

        return $matchField === 'phone'
            ? 'El teléfono no tiene dígitos: revisá si la columna está bien mapeada'
            : 'El identificador quedó vacío al normalizarse';
    }

    /**
     * Cuántas filas cayó cada motivo, para que el resumen diga qué arreglar en
     * vez de un total sin desglose.
     *
     * @param  list<array{row: int, reason: string}>  $errorRows
     * @return list<array{reason: string, count: int}>
     */
    private static function summarizeReasons(array $errorRows): array
    {
        $counts = [];
        foreach ($errorRows as $row) {
            // El motivo de un duplicado nombra la fila con la que choca, así que
            // agrupar por el texto crudo daría un renglón por error. El resumen
            // necesita la causa, no el caso puntual.
            $reason = preg_replace('/^Identificador repetido: .*/', 'Identificador repetido dentro del archivo', (string) $row['reason']) ?? (string) $row['reason'];
            $counts[$reason] = ($counts[$reason] ?? 0) + 1;
        }
        arsort($counts);

        $summary = [];
        foreach ($counts as $reason => $count) {
            $summary[] = ['reason' => $reason, 'count' => $count];
        }

        return $summary;
    }

    /**
     * Valores nativos ya usados en el tenant, para detectar colisiones de
     * teléfono/email contra otro contacto distinto al que se actualiza.
     *
     * @return array{phone: array<string, int>, email: array<string, int>}
     */
    private function takenNativeValues(int $tenantId): array
    {
        $taken = ['phone' => [], 'email' => []];
        Contact::withoutGlobalScopes()->where('tenant_id', $tenantId)->select('id', 'phone', 'email')
            ->each(function (Contact $contact) use (&$taken): void {
                if ($contact->phone !== null && $contact->phone !== '') {
                    $taken['phone'][$this->normalizePhone($contact->phone)] = $contact->id;
                }
                if ($contact->email !== null && $contact->email !== '') {
                    $taken['email'][mb_strtolower(trim($contact->email))] = $contact->id;
                }
            });

        return $taken;
    }

    /** @param array{phone: array<string, int>, email: array<string, int>} $taken */
    private function rememberNativeValues(array &$taken, array $values, int $contactId): void
    {
        if ($values['phone'] !== '') {
            $taken['phone'][$this->normalizePhone($values['phone'])] = $contactId;
        }
        if ($values['email'] !== '') {
            $taken['email'][mb_strtolower($values['email'])] = $contactId;
        }
    }

    /** @param array<string, array<string, int>> $takenUnique */
    private function rememberUniqueValues(array &$takenUnique, array $values, int $contactId): void
    {
        foreach ($takenUnique as $key => $_) {
            $value = $values['custom'][$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $takenUnique[$key][$this->uniqueHash($value)] = $contactId;
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $mapping
     * @param  Collection<string, ContactField>  $fields
     * @param  array{phone: array<string, int>, email: array<string, int>}  $taken
     * @param  array<string, array<string, int>>  $takenUnique
     */
    private function validateRow(array $values, array $mapping, $fields, ?Contact $contact, bool $preserveEmpty, array $taken, array $takenUnique): ?string
    {
        $name = $values['name'];
        if ($name === '' && ! $contact) {
            return 'Nombre vacío';
        }
        if (mb_strlen($name) > 255) {
            return 'Nombre excede 255 caracteres';
        }
        if ($values['email'] !== '' && ! filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            return 'Email inválido';
        }
        if (mb_strlen($values['phone']) > 50) {
            return 'Teléfono excede 50 caracteres';
        }

        foreach (['phone' => $this->normalizePhone($values['phone']), 'email' => mb_strtolower($values['email'])] as $key => $normalized) {
            if ($normalized === '') {
                continue;
            }
            $owner = $taken[$key][$normalized] ?? null;
            if ($owner !== null && $owner !== $contact?->id) {
                return $key === 'phone' ? 'Teléfono ya usado por otro contacto' : 'Email ya usado por otro contacto';
            }
        }

        foreach ((array) ($mapping['custom'] ?? []) as $key => $column) {
            if (! is_int($column) || ! isset($fields[$key])) {
                continue;
            }
            $field = $fields[$key];
            $raw = (string) ($values['raw'][$key] ?? '');
            if ($raw === '') {
                if ($preserveEmpty && $contact !== null) {
                    continue;
                }
                if ($field->is_required) {
                    return "Campo requerido vacío: {$field->label}";
                }

                continue;
            }

            $value = $this->castRawValue($raw, $field);
            $rules = ['value' => $field->type->valueRules($field->options)];
            if (($itemRules = $field->type->itemRules($field->options)) !== null) {
                $rules['value.*'] = $itemRules;
            }
            if (Validator::make(['value' => $value], $rules)->fails()) {
                return "Valor inválido para {$field->label}";
            }

            if ($field->is_unique) {
                $owner = $takenUnique[$key][$this->uniqueHash($value)] ?? null;
                if ($owner !== null && $owner !== $contact?->id) {
                    return "Valor duplicado para campo único: {$field->label}";
                }
            }
        }

        return null;
    }

    /**
     * Índice en memoria de los valores ya usados en campos únicos. Se arma una
     * sola vez por corrida: consultar por celda haría una query por fila y por
     * campo, y el `custom_data -> key` de Postgres no corre en los tests.
     *
     * @param  Collection<string, ContactField>  $fields
     * @return array<string, array<string, int>>
     */
    private function takenUniqueValues(int $tenantId, $fields): array
    {
        $uniqueKeys = $fields->filter(fn (ContactField $field): bool => (bool) $field->is_unique)->keys()->all();
        if ($uniqueKeys === []) {
            return [];
        }

        $taken = array_fill_keys($uniqueKeys, []);
        Contact::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNotNull('custom_data')
            ->select('id', 'custom_data')
            ->each(function (Contact $contact) use (&$taken, $uniqueKeys): void {
                $data = $contact->custom_data ?? [];
                foreach ($uniqueKeys as $key) {
                    $value = $data[$key] ?? null;
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $taken[$key][$this->uniqueHash($value)] = $contact->id;
                }
            });

        return $taken;
    }

    /**
     * @param  array<int, string|null>  $row
     * @param  array<string, mixed>  $mapping
     * @param  Collection<string, ContactField>  $fields
     * @return array{name:string,phone:string,email:string,custom:array<string,mixed>,raw:array<string,string>}
     */
    private function rowValues(array $row, array $mapping, $fields): array
    {
        $raw = fn (string $key): string => isset($mapping[$key]) && is_int($mapping[$key]) ? trim((string) ($row[$mapping[$key]] ?? '')) : '';
        $custom = [];
        $customRaw = [];
        foreach ((array) ($mapping['custom'] ?? []) as $key => $column) {
            if (! is_int($column) || ! isset($fields[$key])) {
                continue;
            }
            $value = trim((string) ($row[$column] ?? ''));
            $customRaw[$key] = $value;
            $custom[$key] = $value === '' ? null : $this->castRawValue($value, $fields[$key]);
        }

        return [
            'name' => $raw('name'), 'phone' => $raw('phone'), 'email' => $raw('email'), 'custom' => $custom,
            'raw' => ['name' => $raw('name'), 'phone' => $raw('phone'), 'email' => $raw('email'), ...$customRaw],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $mapping
     */
    private function applyUpdate(Contact $contact, array $values, array $mapping, bool $preserveEmpty): void
    {
        $payload = [];
        foreach (['name', 'phone', 'email'] as $key) {
            if (! isset($mapping[$key])) {
                continue;
            }
            $raw = (string) ($values['raw'][$key] ?? '');
            if ($raw === '' && ($preserveEmpty || $key === 'name')) {
                continue;
            }
            $payload[$key] = $raw === '' ? null : $values[$key];
        }
        $custom = $contact->custom_data ?? [];
        foreach ($values['custom'] as $key => $value) {
            if ($preserveEmpty && ($values['raw'][$key] ?? '') === '') {
                continue;
            }
            $custom[$key] = $value;
        }
        if ($values['custom'] !== []) {
            $payload['custom_data'] = $custom;
        }
        if ($payload !== []) {
            $contact->update($payload);
        }
    }

    /** @return array<string, Contact> */
    private function existingIndex(int $tenantId, string $matchField): array
    {
        $index = [];
        foreach (Contact::withoutGlobalScopes()->where('tenant_id', $tenantId)->get() as $contact) {
            $value = str_starts_with($matchField, 'custom:')
                ? data_get($contact->custom_data, Str::after($matchField, 'custom:'))
                : $contact->{$matchField};
            if (is_scalar($value) && (string) $value !== '') {
                $index[$this->normalizeIdentity((string) $value, $matchField)] = $contact;
            }
        }

        return $index;
    }

    /** @return array<string, mixed> */
    private function resolveProposedFields(ProductImport $import): array
    {
        $mapping = $import->mapping;
        foreach ((array) $import->proposed_fields as $proposal) {
            if (! is_array($proposal)) {
                continue;
            }
            $label = trim((string) ($proposal['label'] ?? ''));
            $type = ContactFieldType::tryFrom((string) ($proposal['type'] ?? 'text'));
            $id = (string) ($proposal['id'] ?? '');
            if ($label === '' || $id === '' || ! $type) {
                throw ValidationException::withMessages(['mapping' => 'Hay un campo nuevo inválido.']);
            }
            $field = $this->findOrCreateField($import->tenant_id, $label, $type, (array) ($proposal['options'] ?? []));
            foreach ((array) ($mapping['custom'] ?? []) as $key => $column) {
                if ($key === "proposed:{$id}") {
                    unset($mapping['custom'][$key]);
                    $mapping['custom'][$field->key] = $column;
                }
            }
        }

        return $mapping;
    }

    private function findOrCreateField(int $tenantId, string $label, ContactFieldType $type, array $options): ContactField
    {
        $existing = ContactField::withTrashed()->where('tenant_id', $tenantId)->get()->first(fn (ContactField $field): bool => mb_strtolower(trim($field->label)) === mb_strtolower(trim($label)));
        if ($existing && ! $existing->trashed()) {
            if ($existing->type !== $type) {
                throw ValidationException::withMessages(['mapping' => "El campo '{$label}' ya existe con otro tipo."]);
            }

            return $existing;
        }

        if (in_array($type, [ContactFieldType::Select, ContactFieldType::MultiSelect], true) && empty($options['choices'])) {
            throw ValidationException::withMessages(['mapping' => "El campo '{$label}' requiere opciones."]);
        }

        // El campo borrado sigue ocupando su (tenant_id, key) en el índice
        // único, así que se restaura en vez de rechazar el import: el label
        // "ya existe" solo para la base, no para quien lo eliminó y está
        // reimportando la misma planilla.
        if ($existing) {
            $existing->restore();
            if ($existing->type !== $type) {
                $existing->type = $type;
                $existing->options = $type->requiresOptions() ? $options : null;
                $existing->save();
            }

            return $existing;
        }
        $base = substr(Str::slug($label, '_') ?: 'field', 0, 50);
        $key = $base;
        $suffix = 1;
        while (ContactField::withTrashed()->where('tenant_id', $tenantId)->where('key', $key)->exists()) {
            $key = $base.'_'.++$suffix;
        }

        return ContactField::create(['tenant_id' => $tenantId, 'key' => $key, 'label' => $label, 'type' => $type, 'options' => $type->requiresOptions() ? $options : null, 'is_required' => false, 'is_unique' => false, 'display_order' => (int) ContactField::where('tenant_id', $tenantId)->max('display_order') + 1]);
    }

    /** @return list<array<int, string|null>> */
    private function readImportRows(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new \RuntimeException('No se pudo abrir el archivo.');
        }
        $first = fgets($handle);
        rewind($handle);
        $delimiter = $first !== false && substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $rows = [];
        // El `escape` explícito evita el deprecation de PHP 8.4, que se emite
        // una vez por fila y ahoga la salida en archivos grandes.
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            if (array_filter($row, fn ($v) => trim((string) $v) !== '') !== []) {
                $rows[] = $row;
            }
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Import contacts from a CSV file.
     *
     * @param  array<string, mixed>  $mapping  Column mapping. Keys: name, phone, email.
     *                                         Optionally `custom` => [fieldKey => columnIndex].
     * @return array{imported: int, duplicates: int, errors: int, error_rows: list<array{row: int, reason: string}>, total: int}
     */
    public function import(UploadedFile $file, array $mapping, int $tenantId): array
    {
        $handle = fopen($file->getRealPath(), 'r');

        if ($handle === false) {
            return ['imported' => 0, 'duplicates' => 0, 'errors' => 0, 'error_rows' => [], 'total' => 0];
        }

        $importedOriginId = ContactOrigin::importedIdFor($tenantId);

        $delimiter = $this->detectDelimiter($handle);

        if (($mapping['has_headers'] ?? true) !== false) {
            fgetcsv($handle, 0, $delimiter);
        }

        $existingPhones = [];
        $existingEmails = [];

        Contact::where('tenant_id', $tenantId)
            ->select('phone', 'email')
            ->each(function (Contact $c) use (&$existingPhones, &$existingEmails) {
                if ($c->phone !== null && $c->phone !== '') {
                    $existingPhones[$this->normalizePhone($c->phone)] = true;
                }
                if ($c->email !== null && $c->email !== '') {
                    $existingEmails[strtolower(trim($c->email))] = true;
                }
            });

        $customMapping = is_array($mapping['custom'] ?? null) ? $mapping['custom'] : [];
        $contactFields = ContactField::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('key');

        $uniqueFieldKeys = $contactFields
            ->filter(fn (ContactField $f): bool => (bool) $f->is_unique)
            ->keys()
            ->all();

        $existingUniqueValues = [];
        if ($uniqueFieldKeys !== []) {
            foreach ($uniqueFieldKeys as $key) {
                $existingUniqueValues[$key] = [];
            }
            Contact::query()
                ->where('tenant_id', $tenantId)
                ->whereNotNull('custom_data')
                ->select('custom_data')
                ->each(function (Contact $c) use (&$existingUniqueValues, $uniqueFieldKeys): void {
                    $data = $c->custom_data ?? [];
                    foreach ($uniqueFieldKeys as $key) {
                        if (! array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
                            continue;
                        }
                        $existingUniqueValues[$key][$this->uniqueHash($data[$key])] = true;
                    }
                });
        }

        $imported = 0;
        $duplicates = 0;
        $errors = 0;
        $errorRows = [];
        $batch = [];
        $rowNumber = 1;

        $now = now();
        $nameCol = $mapping['name'];
        $phoneCol = $mapping['phone'] ?? null;
        $emailCol = $mapping['email'] ?? null;

        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $rowNumber++;

            $name = trim($row[$nameCol] ?? '');
            $phone = $phoneCol !== null ? trim($row[$phoneCol] ?? '') : '';
            $email = $emailCol !== null ? trim($row[$emailCol] ?? '') : '';

            if ($name === '') {
                $errors++;
                $errorRows[] = ['row' => $rowNumber, 'reason' => 'Nombre vacío'];

                continue;
            }

            if (mb_strlen($name) > 255) {
                $errors++;
                $errorRows[] = ['row' => $rowNumber, 'reason' => 'Nombre excede 255 caracteres'];

                continue;
            }

            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors++;
                $errorRows[] = ['row' => $rowNumber, 'reason' => 'Email inválido'];

                continue;
            }

            if (mb_strlen($phone) > 50) {
                $errors++;
                $errorRows[] = ['row' => $rowNumber, 'reason' => 'Teléfono excede 50 caracteres'];

                continue;
            }

            $normalizedPhone = $this->normalizePhone($phone);
            $normalizedEmail = strtolower($email);

            if (($normalizedPhone !== '' && isset($existingPhones[$normalizedPhone]))
                || ($normalizedEmail !== '' && isset($existingEmails[$normalizedEmail]))) {
                $duplicates++;

                continue;
            }

            $customResult = $this->extractCustomData($row, $customMapping, $contactFields);
            if ($customResult['error'] !== null) {
                $errors++;
                $errorRows[] = ['row' => $rowNumber, 'reason' => $customResult['error']];

                continue;
            }

            $uniqueError = $this->checkUniqueCollisions($customResult['data'], $uniqueFieldKeys, $existingUniqueValues, $contactFields);
            if ($uniqueError !== null) {
                $errors++;
                $errorRows[] = ['row' => $rowNumber, 'reason' => $uniqueError];

                continue;
            }

            foreach ($uniqueFieldKeys as $key) {
                if (array_key_exists($key, $customResult['data']) && $customResult['data'][$key] !== null && $customResult['data'][$key] !== '') {
                    $existingUniqueValues[$key][$this->uniqueHash($customResult['data'][$key])] = true;
                }
            }

            if ($normalizedPhone !== '') {
                $existingPhones[$normalizedPhone] = true;
            }
            if ($normalizedEmail !== '') {
                $existingEmails[$normalizedEmail] = true;
            }

            $batch[] = [
                'tenant_id' => $tenantId,
                'name' => $name,
                'phone' => $phone ?: null,
                'email' => $email ?: null,
                'source' => 'manual',
                'contact_origin_id' => $importedOriginId,
                'custom_data' => json_encode($customResult['data'], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($batch) >= 100) {
                Contact::insert($batch);
                $imported += count($batch);
                $batch = [];
            }
        }

        if (count($batch) > 0) {
            Contact::insert($batch);
            $imported += count($batch);
        }

        fclose($handle);

        return [
            'imported' => $imported,
            'duplicates' => $duplicates,
            'errors' => $errors,
            'error_rows' => array_slice($errorRows, 0, 50),
            'total' => $imported + $duplicates + $errors,
        ];
    }

    /**
     * @param  array<int, string>  $row
     * @param  array<string, int>  $customMapping
     * @param  Collection<string, ContactField>  $fields
     * @return array{data: array<string, mixed>, error: ?string}
     */
    private function extractCustomData(array $row, array $customMapping, $fields): array
    {
        $data = [];

        foreach ($fields as $key => $field) {
            $columnIndex = $customMapping[$key] ?? null;
            $raw = $columnIndex !== null && isset($row[$columnIndex]) ? trim((string) $row[$columnIndex]) : '';

            if ($raw === '') {
                if ($field->is_required) {
                    return ['data' => $data, 'error' => "Campo requerido vacío: {$field->label}"];
                }

                continue;
            }

            $value = $this->castRawValue($raw, $field);

            $rules = ['value' => $field->type->valueRules($field->options)];
            $itemRules = $field->type->itemRules($field->options);
            if ($itemRules !== null) {
                $rules['value.*'] = $itemRules;
            }

            $validator = Validator::make(['value' => $value], $rules);
            if ($validator->fails()) {
                return ['data' => $data, 'error' => "Valor inválido para {$field->label}"];
            }

            $data[$key] = $value;
        }

        return ['data' => $data, 'error' => null];
    }

    /**
     * @param  array<string, mixed>  $customData
     * @param  list<string>  $uniqueFieldKeys
     * @param  array<string, array<string, bool>>  $existingUniqueValues
     * @param  Collection<string, ContactField>  $fields
     */
    private function checkUniqueCollisions(array $customData, array $uniqueFieldKeys, array $existingUniqueValues, $fields): ?string
    {
        foreach ($uniqueFieldKeys as $key) {
            if (! array_key_exists($key, $customData)) {
                continue;
            }
            $value = $customData[$key];
            if ($value === null || $value === '') {
                continue;
            }
            $hash = $this->uniqueHash($value);
            if (isset($existingUniqueValues[$key][$hash])) {
                $label = $fields->get($key)?->label ?? $key;

                return "Valor duplicado para campo único: {$label}";
            }
        }

        return null;
    }

    private function uniqueHash(mixed $value): string
    {
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }

    private function castRawValue(string $raw, ContactField $field): mixed
    {
        return match ($field->type->value) {
            'repeater' => $this->castRepeater($raw),
            'multi_select' => array_values(array_filter(array_map('trim', preg_split('/[;|]/', $raw)))),
            'boolean' => in_array(strtolower($raw), ['1', 'true', 'yes', 'si', 'sí'], true),
            'number' => is_numeric($raw) ? $raw + 0 : $raw,
            'currency' => $this->castCurrency($raw),
            'date' => ContactCustomDataNormalizer::normalizeDate($raw) ?? $raw,
            default => $raw,
        };
    }

    /**
     * Un CSV real trae importes como se los ve en pantalla: "$ 1.250.000,50",
     * "USD 1,250,000.50". Se limpia el símbolo y los separadores de miles antes
     * de convertir; si aun así no es un número, se devuelve el crudo para que
     * la validación lo rechace con el mensaje del campo.
     */
    private function castCurrency(string $raw): mixed
    {
        $cleaned = preg_replace('/[^\d,.\-]/', '', $raw) ?? '';
        if ($cleaned === '') {
            return $raw;
        }

        $lastComma = strrpos($cleaned, ',');
        $lastDot = strrpos($cleaned, '.');
        if ($lastComma !== false && $lastDot !== false) {
            // Gana el separador más a la derecha: es el decimal.
            $cleaned = $lastComma > $lastDot
                ? str_replace(',', '.', str_replace('.', '', $cleaned))
                : str_replace(',', '', $cleaned);
        } elseif ($lastComma !== false) {
            // Una sola coma: decimal si deja 1-2 dígitos ("1250,5"), separador
            // de miles si deja exactamente 3 ("1,250").
            $decimals = strlen($cleaned) - $lastComma - 1;
            $cleaned = $decimals === 3
                ? str_replace(',', '', $cleaned)
                : str_replace(',', '.', $cleaned);
        } elseif ($lastDot !== false) {
            // Mismo criterio que la coma, por simetría: "1.250" son mil
            // doscientos cincuenta, no uno con veinticinco. Un importe con
            // decimales reales se escribe "1250.50", que deja 2 dígitos.
            $decimals = strlen($cleaned) - $lastDot - 1;
            if (substr_count($cleaned, '.') > 1 || $decimals === 3) {
                $cleaned = str_replace('.', '', $cleaned);
            }
        }

        return is_numeric($cleaned) ? $cleaned + 0 : $raw;
    }

    private function castRepeater(string $raw): mixed
    {
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : $raw;
    }

    /**
     * @param  resource  $handle
     */
    private function detectDelimiter($handle): string
    {
        $firstLine = fgets($handle);
        rewind($handle);

        if ($firstLine === false) {
            return ',';
        }

        $semicolons = substr_count($firstLine, ';');
        $commas = substr_count($firstLine, ',');

        return $semicolons > $commas ? ';' : ',';
    }

    private function normalizePhone(string $phone): string
    {
        return preg_replace('/[^0-9+]/', '', $phone) ?: '';
    }
}
