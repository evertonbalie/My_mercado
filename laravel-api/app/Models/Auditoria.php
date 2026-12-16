<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Auditoria extends Model
{
    protected $table = 'auditoria';

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'acao', 'detalhe', 'ip'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Registra uma ação feita no painel. Nunca grave tokens ou senhas no detalhe. */
    public static function registrar(string $acao, ?string $detalhe = null): void
    {
        self::create([
            'user_id' => auth()->id(),
            'acao' => $acao,
            'detalhe' => $detalhe === null ? null : mb_substr($detalhe, 0, 500),
            'ip' => request()->ip(),
        ]);
    }
}
