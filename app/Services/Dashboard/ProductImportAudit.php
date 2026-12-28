<?php

namespace App\Services\Dashboard;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final class ProductImportAudit
{
    private array $counted = [];

    public function __construct(
        private readonly int $id,
        private readonly string $countColumn,
    ) {
    }

    public static function start(string $type, UploadedFile $file, array $actor, ?int $country = null): self
    {
        $countColumn = $type === 'FOTOS' ? 'cantidad_fotos' : 'cantidad_productos';

        $id = DB::table('stj_productos_bitacora')->insertGetId([
            'tipo' => $type,
            'usuario_id' => $actor['id'],
            'usuario_nombre' => $actor['name'] ?? null,
            'pais_id' => $country,
            'archivo_nombre' => mb_substr($file->getClientOriginalName(), 0, 255),
            'cantidad_productos' => $type === 'FOTOS' ? null : 0,
            'cantidad_fotos' => $type === 'FOTOS' ? 0 : null,
            'creado_en' => now(),
        ]);

        return new self($id, $countColumn);
    }

    public function apply(array $keys, callable $change): mixed
    {
        $newKeys = array_diff_key(array_fill_keys($keys, true), $this->counted);

        $result = DB::transaction(function () use ($change, $newKeys) {
            $result = $change();

            if ($newKeys !== []) {
                DB::table('stj_productos_bitacora')
                    ->where('id', $this->id)
                    ->increment($this->countColumn, count($newKeys));
            }

            return $result;
        });

        $this->counted += $newKeys;

        return $result;
    }
}
