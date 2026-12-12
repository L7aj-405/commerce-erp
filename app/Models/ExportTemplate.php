<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A member's saved export configuration. Every query names organization_id and user_id. */
class ExportTemplate extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['config' => 'array'];
    }
}
