<?php

namespace JeffersonGoncalves\HelpDesk\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use JeffersonGoncalves\HelpDesk\Concerns\UsesHelpDeskConnection;

/**
 * A stored file, or a folder, that still has to be erased. The row goes once
 * it is gone, so what is listed here is exactly what is left.
 *
 * @property int $id
 * @property string $batch
 * @property string $disk
 * @property string $path
 * @property bool $is_directory
 * @property string|null $context
 * @property int $attempts
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PendingFileDeletion extends Model
{
    use UsesHelpDeskConnection;

    protected $table = 'help_desk_pending_file_deletions';

    protected $fillable = [
        'batch',
        'disk',
        'path',
        'is_directory',
        'context',
        'attempts',
        'last_error',
    ];

    protected $casts = [
        'is_directory' => 'boolean',
        'attempts' => 'integer',
    ];
}
