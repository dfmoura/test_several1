<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfeSyncEstado extends Model
{
    public const STATUS_IDLE = 'IDLE';

    public const STATUS_QUEUED = 'QUEUED';

    public const STATUS_RUNNING = 'RUNNING';

    public const STATUS_ERRO = 'ERRO';

    protected $table = 'dfe_sync_estados';

    protected $fillable = [
        'ult_nsu',
        'max_nsu',
        'sync_status',
        'modo',
        'last_sync_at',
        'last_enqueue_at',
        'last_error',
        'docs_importados',
    ];

    protected function casts(): array
    {
        return [
            'ult_nsu' => 'integer',
            'max_nsu' => 'integer',
            'docs_importados' => 'integer',
            'last_sync_at' => 'datetime',
            'last_enqueue_at' => 'datetime',
        ];
    }
}
